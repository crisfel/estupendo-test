"""Aplicación FastAPI del contrato de firma.

Endpoints:
- ``POST /api/v1/sign-invoice`` (200/202/400/422/429/503)
- ``GET /health``
- ``GET /metrics``
"""
from __future__ import annotations

import asyncio
import logging
import uuid
from contextlib import asynccontextmanager

from fastapi import FastAPI, Request
from fastapi.encoders import jsonable_encoder
from fastapi.exceptions import RequestValidationError
from fastapi.responses import JSONResponse

from app.circuit_breaker import (
    CircuitBreaker,
    CircuitOpenError,
    retry_after_header_seconds,
)
from app.config import Settings
from app.contingency import ContingencySink
from app.db import RepositoryError
from app.logging_utils import configure_logging
from app.metrics import Metrics
from app.provider_client import HttpProviderClient, ProviderSigner
from app.rate_limiter import ProviderGate, SaturationError
from app.repository import MySqlRepository
from app.schemas import SignInvoiceRequest
from app.service import SigningService

logger = logging.getLogger(__name__)


def create_app(
    *,
    settings: Settings | None = None,
    repository=None,
    provider_client=None,
    circuit: CircuitBreaker | None = None,
    metrics: Metrics | None = None,
    sink: ContingencySink | None = None,
    signer: ProviderSigner | None = None,
    gate: ProviderGate | None = None,
) -> FastAPI:
    settings = settings or Settings.from_env()
    configure_logging(settings.log_level)
    metrics = metrics or Metrics()
    owns_repository = repository is None
    repository = repository or MySqlRepository(settings)
    owns_client = provider_client is None
    provider_client = provider_client or HttpProviderClient(settings)
    circuit = circuit or CircuitBreaker(
        failure_threshold=settings.circuit_failure_threshold,
        open_seconds=settings.circuit_open_seconds,
        metrics=metrics,
    )
    gate = gate or ProviderGate(
        rate=settings.provider_rate_per_second,
        capacity=settings.provider_bucket_capacity,
        max_concurrency=settings.provider_max_concurrency,
        wait_seconds=settings.gate_wait_seconds,
    )
    signer = signer or ProviderSigner(settings, provider_client, gate, circuit, metrics)
    sink = sink or ContingencySink(settings, metrics)
    service = SigningService(settings, repository, signer, circuit, metrics, sink)

    @asynccontextmanager
    async def lifespan(_: FastAPI):
        await repository.open()
        if settings.release_stale_locks_on_startup:
            try:
                released = await repository.release_stale_locks()
                logger.info("stale_locks_released", extra={"count": released})
            except Exception:  # noqa: BLE001 - no impide arrancar
                logger.warning("stale_lock_release_failed")
        await sink.start()
        try:
            yield
        finally:
            await sink.close()
            if owns_client and hasattr(provider_client, "aclose"):
                await provider_client.aclose()
            if owns_repository:
                await repository.close()

    app = FastAPI(
        title="Invoice signing service",
        version=settings.version,
        lifespan=lifespan,
    )
    app.state.settings = settings
    app.state.repository = repository
    app.state.provider_client = provider_client
    app.state.circuit = circuit
    app.state.metrics = metrics
    app.state.sink = sink
    app.state.service = service
    app.state.gate = gate

    @app.middleware("http")
    async def correlation_middleware(request: Request, call_next):
        correlation_id = request.headers.get("X-Correlation-Id") or str(uuid.uuid4())
        request.state.correlation_id = correlation_id
        response = await call_next(request)
        response.headers["X-Correlation-Id"] = correlation_id
        metrics.incr(f"response_{response.status_code}_total")
        return response

    @app.exception_handler(SaturationError)
    async def _saturation_handler(_: Request, exc: SaturationError) -> JSONResponse:
        return JSONResponse(
            status_code=429,
            headers={"Retry-After": str(settings.retry_after_seconds)},
            content={"detail": "queue_saturated", "reason": exc.reason},
        )

    @app.exception_handler(CircuitOpenError)
    async def _circuit_handler(_: Request, exc: CircuitOpenError) -> JSONResponse:
        return JSONResponse(
            status_code=503,
            headers={"Retry-After": str(retry_after_header_seconds(exc.retry_after_seconds))},
            content={
                "detail": "circuit_open",
                "retry_after_seconds": round(exc.retry_after_seconds, 3),
            },
        )

    @app.exception_handler(RepositoryError)
    async def _repository_handler(request: Request, exc: RepositoryError) -> JSONResponse:
        logger.error(
            "repository_error",
            extra={
                "correlation_id": getattr(request.state, "correlation_id", None),
                "reason": str(exc),
            },
        )
        return JSONResponse(status_code=503, content={"detail": "database_unavailable"})

    @app.exception_handler(RequestValidationError)
    async def _validation_handler(
        _: Request, exc: RequestValidationError
    ) -> JSONResponse:
        errors = exc.errors()
        is_json_error = bool(errors) and all(
            error.get("type") == "json_invalid"
            or "JSON decode error" in str(error.get("msg", ""))
            for error in errors
        )
        metrics.incr("validation_errors_total")
        return JSONResponse(
            status_code=400 if is_json_error else 422,
            content={"detail": jsonable_encoder(errors)},
        )

    @app.post("/api/v1/sign-invoice")
    async def sign_invoice(payload: SignInvoiceRequest, request: Request):
        status_code, body = await service.sign_batch(
            payload, getattr(request.state, "correlation_id", "")
        )
        return JSONResponse(status_code=status_code, content=body)

    @app.get("/health")
    async def health() -> JSONResponse:
        try:
            database_ok = await asyncio.wait_for(repository.ping(), timeout=1.5)
        except Exception:  # noqa: BLE001
            database_ok = False
        redis_ok = await sink.ping()
        content = {
            "status": "ok" if database_ok else "degraded",
            "database": "ok" if database_ok else "unavailable",
            "redis": "ok" if redis_ok else "unavailable",
            "circuit_state": circuit.snapshot()["state"],
            "version": settings.version,
        }
        return JSONResponse(
            status_code=200 if database_ok else 503, content=content
        )

    @app.get("/metrics")
    async def metrics_endpoint() -> dict:
        circuit_info = circuit.snapshot()
        return metrics.snapshot(
            circuit_state=circuit_info["state"],
            circuit_consecutive_failures=circuit_info["consecutive_failures"],
            circuit_retry_after_seconds=circuit_info["retry_after_seconds"],
        )

    return app


app = create_app()
