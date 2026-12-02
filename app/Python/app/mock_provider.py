"""Proveedor DIAN simulado.

- Latencia asíncrona 300–800 ms (no bloquea el event loop).
- 25 % HTTP 503.
- 429 si se superan 20 peticiones en una ventana deslizante de 1 s.
- 5 % repartido entre JSON corrupto (200 con cuerpo inválido) y timeout (sleep 5 s).
- ``Idempotency-Key`` obligatorio; la respuesta correcta se cachea por clave y se
  devuelve sin repetir latencia ni fallo. Los fallos NO se cachean para permitir
  que los reintentos puedan tener éxito.
"""
from __future__ import annotations

import asyncio
import base64
import hashlib
import logging
import random
import time
import uuid
import weakref
from collections import deque
from dataclasses import dataclass
from typing import Any, Callable

from fastapi import FastAPI, HTTPException, Request
from fastapi.responses import JSONResponse, Response

from app.config import MockSettings
from app.logging_utils import configure_logging
from app.metrics import Metrics
from app.schemas import MockSignRequest

logger = logging.getLogger(__name__)

_EXPECTED_COUNTERS = (
    "requests",
    "unique_keys",
    "idempotent_hits",
    "status_503",
    "status_429",
    "corrupt",
    "timeouts",
    "signed_invoices",
)


@dataclass(frozen=True)
class MockOutcome:
    kind: str
    body: dict[str, Any] | None = None


class MockProvider:
    def __init__(
        self,
        settings: MockSettings,
        rng: random.Random | None = None,
        clock: Callable[[], float] = time.monotonic,
    ) -> None:
        self._settings = settings
        self._rng = rng or random.Random(settings.seed)
        self._clock = clock
        self._metrics = Metrics()
        self._cache: dict[str, tuple[float, dict[str, Any]]] = {}
        self._locks: weakref.WeakValueDictionary[str, asyncio.Lock] = (
            weakref.WeakValueDictionary()
        )
        self._window: deque[float] = deque()

    @property
    def metrics(self) -> Metrics:
        return self._metrics

    def _lock_for(self, key: str) -> asyncio.Lock:
        lock = self._locks.get(key)
        if lock is None:
            lock = asyncio.Lock()
            self._locks[key] = lock
        return lock

    def _cache_get(self, key: str) -> dict[str, Any] | None:
        entry = self._cache.get(key)
        if entry is None:
            return None
        expires_at, body = entry
        if self._clock() >= expires_at:
            self._cache.pop(key, None)
            return None
        return body

    def _cache_put(self, key: str, body: dict[str, Any]) -> None:
        now = self._clock()
        self._cache[key] = (now + self._settings.cache_ttl_seconds, body)
        self._metrics.incr("unique_keys")
        if len(self._cache) > self._settings.cache_max_entries:
            self._prune_cache(now)

    def _prune_cache(self, now: float) -> None:
        for key in [key for key, (expires, _) in self._cache.items() if expires <= now]:
            self._cache.pop(key, None)
        while len(self._cache) > self._settings.cache_max_entries:
            self._cache.pop(next(iter(self._cache)), None)

    def _allow(self, now: float) -> bool:
        window = self._settings.rate_limit_window_seconds
        while self._window and now - self._window[0] > window:
            self._window.popleft()
        if len(self._window) >= self._settings.rate_limit_requests:
            return False
        self._window.append(now)
        return True

    def _build(self, payload: MockSignRequest) -> dict[str, Any]:
        results = []
        for item in payload.invoices:
            digest = hashlib.sha256(
                f"{item.invoice_id}|{item.invoice_number}|{item.amount}".encode("utf-8")
            ).digest()
            results.append(
                {
                    "invoice_id": item.invoice_id,
                    "status": "signed",
                    "signature": base64.b64encode(digest).decode("ascii"),
                    "provider_reference": f"DIAN-{uuid.uuid4().hex[:20].upper()}",
                }
            )
        return {
            "provider_batch_id": f"PB-{uuid.uuid4().hex[:16].upper()}",
            "results": results,
            "signed_invoices": len(results),
        }

    async def sign(self, key: str, payload: MockSignRequest) -> MockOutcome:
        lock = self._lock_for(key)
        async with lock:
            cached = self._cache_get(key)
            if cached is not None:
                self._metrics.incr("idempotent_hits")
                return MockOutcome("cached", cached)

            if not self._allow(self._clock()):
                self._metrics.incr("status_429")
                return MockOutcome("rate_limited")

            low = self._settings.latency_min_seconds
            high = self._settings.latency_max_seconds
            if high > low:
                await asyncio.sleep(self._rng.uniform(low, high))
            elif low > 0:
                await asyncio.sleep(low)

            roll = self._rng.random()
            if roll < self._settings.failure_503_probability:
                self._metrics.incr("status_503")
                return MockOutcome("unavailable")
            roll -= self._settings.failure_503_probability
            if roll < self._settings.corrupt_probability:
                self._metrics.incr("corrupt")
                return MockOutcome("corrupt")
            roll -= self._settings.corrupt_probability
            if roll < self._settings.timeout_probability:
                self._metrics.incr("timeouts")
                # El proveedor completa la firma tras el sleep; el cliente ya
                # habrá agotado su timeout y reintentará con la misma clave.
                await asyncio.sleep(self._settings.timeout_sleep_seconds)

            body = self._build(payload)
            self._cache_put(key, body)
            self._metrics.incr("signed_invoices", len(payload.invoices))
            return MockOutcome("signed", body)


def create_mock_app(
    settings: MockSettings | None = None, rng: random.Random | None = None
) -> FastAPI:
    settings = settings or MockSettings.from_env()
    configure_logging("INFO")
    provider = MockProvider(settings, rng=rng)

    app = FastAPI(title="Mock DIAN", version="1.0.0")
    app.state.provider = provider

    @app.post("/mock-dian/sign")
    async def sign(request: Request, payload: MockSignRequest):
        provider.metrics.incr("requests")
        key = (request.headers.get("Idempotency-Key") or "").strip()
        if not key:
            raise HTTPException(
                status_code=400, detail="Idempotency-Key header is required"
            )
        if len(key) > 200:
            raise HTTPException(
                status_code=400, detail="Idempotency-Key header is too long"
            )
        outcome = await provider.sign(key, payload)
        if outcome.kind == "rate_limited":
            return JSONResponse(
                status_code=429,
                headers={"Retry-After": "1"},
                content={"detail": "rate_limited"},
            )
        if outcome.kind == "unavailable":
            return JSONResponse(
                status_code=503,
                headers={"Retry-After": "1"},
                content={"detail": "provider_unavailable"},
            )
        if outcome.kind == "corrupt":
            return Response(
                content='{"results": [',
                media_type="application/json",
                status_code=200,
            )
        return JSONResponse(status_code=200, content=outcome.body)

    @app.get("/metrics")
    async def metrics_endpoint() -> dict[str, int]:
        data = {
            name: provider.metrics.get(name) for name in _EXPECTED_COUNTERS
        }
        for name, value in provider.metrics.flat().items():
            data.setdefault(name, value)
        return data

    @app.get("/health")
    async def health() -> dict[str, str]:
        return {"status": "ok"}

    return app


app = create_mock_app()
