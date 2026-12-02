"""Cliente HTTP del proveedor y política de reintentos.

- 5 intentos, backoff ``0.2 * 2^n`` con jitter, timeout total 2 s por intento.
- 503 / timeout / JSON corrupto cuentan para el circuit breaker.
- 429 no cuenta para el circuito, solo aplica backoff.
- 4xx distintos de 429 son fallos permanentes (no se reintentan).
"""
from __future__ import annotations

import asyncio
import random
from dataclasses import dataclass
from typing import Any, Awaitable, Callable, Protocol, Sequence

import httpx

from app.circuit_breaker import CircuitBreaker
from app.config import Settings
from app.metrics import Metrics
from app.rate_limiter import ProviderGate
from app.schemas import InvoicePayload


class ProviderHTTPError(Exception):
    def __init__(self, status_code: int, body: str) -> None:
        super().__init__(f"provider_http_{status_code}")
        self.status_code = status_code
        self.body = body[:300]


class CorruptProviderResponse(Exception):
    """Respuesta 200 con cuerpo inválido o incompleto."""


class ProviderRetriesExhausted(Exception):
    def __init__(
        self, *, kind: str, attempts: int, provider_calls: int, detail: str
    ) -> None:
        super().__init__(f"provider_retries_exhausted:{kind}")
        self.kind = kind
        self.attempts = attempts
        self.provider_calls = provider_calls
        self.detail = detail


class ProviderPermanentFailure(Exception):
    def __init__(
        self, *, kind: str, attempts: int, provider_calls: int, detail: str
    ) -> None:
        super().__init__(f"provider_permanent_failure:{kind}")
        self.kind = kind
        self.attempts = attempts
        self.provider_calls = provider_calls
        self.detail = detail


class LeaseLostError(Exception):
    """Otro proceso reclamó la factura mientras se llamaba al proveedor."""


@dataclass(frozen=True)
class ProviderResult:
    invoice_id: int
    signature: str
    provider_reference: str


@dataclass(frozen=True)
class ProviderOutcome:
    results: list[ProviderResult]
    attempts: int
    provider_calls: int


class ProviderClient(Protocol):
    async def post_sign(
        self,
        *,
        idempotency_key: str,
        batch_id: str,
        invoices: Sequence[InvoicePayload],
        correlation_id: str | None = None,
    ) -> dict[str, Any]: ...


class HttpProviderClient:
    def __init__(self, settings: Settings) -> None:
        self._client = httpx.AsyncClient(
            base_url=settings.mock_provider_url,
            timeout=httpx.Timeout(settings.provider_timeout_seconds),
            limits=httpx.Limits(
                max_connections=settings.provider_max_concurrency + 4,
                max_keepalive_connections=settings.provider_max_concurrency,
            ),
        )

    async def post_sign(
        self,
        *,
        idempotency_key: str,
        batch_id: str,
        invoices: Sequence[InvoicePayload],
        correlation_id: str | None = None,
    ) -> dict[str, Any]:
        headers = {
            "Idempotency-Key": idempotency_key,
            "Accept": "application/json",
        }
        if correlation_id:
            headers["X-Correlation-Id"] = correlation_id
        response = await self._client.post(
            "/mock-dian/sign",
            json={
                "batch_id": batch_id,
                "invoices": [item.model_dump(mode="json") for item in invoices],
            },
            headers=headers,
        )
        if response.status_code != 200:
            raise ProviderHTTPError(response.status_code, response.text)
        try:
            body = response.json()
        except ValueError as exc:
            raise CorruptProviderResponse("invalid_json") from exc
        if not isinstance(body, dict):
            raise CorruptProviderResponse("payload_not_object")
        return body

    async def aclose(self) -> None:
        await self._client.aclose()


def parse_provider_payload(
    payload: Any, expected_ids: Sequence[int]
) -> list[ProviderResult]:
    if not isinstance(payload, dict):
        raise CorruptProviderResponse("payload_not_object")
    raw_results = payload.get("results")
    if not isinstance(raw_results, list) or not raw_results:
        raise CorruptProviderResponse("missing_results")
    by_id: dict[int, ProviderResult] = {}
    for item in raw_results:
        if not isinstance(item, dict):
            raise CorruptProviderResponse("result_not_object")
        try:
            invoice_id = int(item["invoice_id"])
        except (KeyError, TypeError, ValueError) as exc:
            raise CorruptProviderResponse("invalid_invoice_id") from exc
        if item.get("status") != "signed":
            raise CorruptProviderResponse("unexpected_invoice_status")
        signature = item.get("signature")
        reference = item.get("provider_reference")
        if not isinstance(signature, str) or not signature:
            raise CorruptProviderResponse("missing_signature")
        if not isinstance(reference, str) or not reference:
            raise CorruptProviderResponse("missing_provider_reference")
        by_id[invoice_id] = ProviderResult(
            invoice_id=invoice_id,
            signature=signature,
            provider_reference=reference,
        )
    if set(by_id) != set(expected_ids):
        raise CorruptProviderResponse("invoice_set_mismatch")
    return [by_id[invoice_id] for invoice_id in expected_ids]


class ProviderSigner:
    def __init__(
        self,
        settings: Settings,
        client: ProviderClient,
        gate: ProviderGate,
        circuit: CircuitBreaker,
        metrics: Metrics,
        rng: random.Random | None = None,
        sleep: Callable[[float], Awaitable[None]] = asyncio.sleep,
    ) -> None:
        self._settings = settings
        self._client = client
        self._gate = gate
        self._circuit = circuit
        self._metrics = metrics
        self._rng = rng or random.Random()
        self._sleep = sleep

    def _backoff_delay(self, attempt_index: int) -> float:
        base = self._settings.provider_backoff_base_seconds * (2 ** (attempt_index - 1))
        if base <= 0:
            return 0.0
        jitter = self._rng.random() * base * self._settings.provider_backoff_jitter_ratio
        return base + jitter

    async def sign(
        self,
        *,
        batch_id: str,
        invoices: Sequence[InvoicePayload],
        idempotency_key: str,
        correlation_id: str | None = None,
        on_attempt: Callable[[], Awaitable[bool]] | None = None,
    ) -> ProviderOutcome:
        expected_ids = [item.invoice_id for item in invoices]
        attempts = 0
        calls = 0
        last_kind = "unknown"
        last_detail = ""

        for attempt in range(1, self._settings.provider_max_attempts + 1):
            await self._circuit.acquire()
            outcome_recorded = False
            try:
                if on_attempt is not None and not await on_attempt():
                    raise LeaseLostError("lease_lost")
                attempts = attempt
                self._metrics.incr("provider_calls_total")
                calls += 1
                try:
                    await self._gate.acquire()
                    try:
                        payload = await self._client.post_sign(
                            idempotency_key=idempotency_key,
                            batch_id=batch_id,
                            invoices=invoices,
                            correlation_id=correlation_id,
                        )
                    finally:
                        self._gate.release()
                    results = parse_provider_payload(payload, expected_ids)
                except ProviderHTTPError as exc:
                    status = exc.status_code
                    last_detail = f"http_{status}"
                    if status == 429:
                        last_kind = "http_429"
                        self._metrics.incr("provider_http_429_total")
                        await self._circuit.record_rate_limited()
                        outcome_recorded = True
                    elif status == 503:
                        last_kind = "http_503"
                        self._metrics.incr("provider_http_503_total")
                        await self._circuit.record_failure()
                        outcome_recorded = True
                    elif 500 <= status < 600:
                        last_kind = f"http_{status}"
                        self._metrics.incr("provider_http_5xx_total")
                        await self._circuit.record_failure()
                        outcome_recorded = True
                    elif 400 <= status < 500:
                        self._metrics.incr("provider_permanent_error_total")
                        raise ProviderPermanentFailure(
                            kind=f"http_{status}",
                            attempts=attempt,
                            provider_calls=calls,
                            detail=exc.body,
                        ) from exc
                    else:
                        last_kind = f"http_{status}"
                        self._metrics.incr("provider_unexpected_status_total")
                        await self._circuit.record_failure()
                        outcome_recorded = True
                except CorruptProviderResponse as exc:
                    last_kind = "corrupt"
                    last_detail = str(exc)
                    self._metrics.incr("provider_corrupt_total")
                    await self._circuit.record_failure()
                    outcome_recorded = True
                except httpx.TimeoutException as exc:
                    last_kind = "timeout"
                    last_detail = type(exc).__name__
                    self._metrics.incr("provider_timeout_total")
                    await self._circuit.record_failure()
                    outcome_recorded = True
                except httpx.HTTPError as exc:
                    last_kind = "transport"
                    last_detail = type(exc).__name__
                    self._metrics.incr("provider_transport_error_total")
                    await self._circuit.record_failure()
                    outcome_recorded = True
                else:
                    await self._circuit.record_success()
                    outcome_recorded = True
                    self._metrics.incr("provider_success_total")
                    return ProviderOutcome(
                        results=results, attempts=attempt, provider_calls=calls
                    )

                if attempt >= self._settings.provider_max_attempts:
                    break
                delay = self._backoff_delay(attempt)
                if delay > 0:
                    await self._sleep(delay)
            finally:
                # Toda salida posterior a acquire() que no registre éxito, fallo
                # o 429 debe liberar la sonda half-open (lease perdido,
                # saturación, 4xx permanente, cancelación, error inesperado).
                if not outcome_recorded:
                    await self._circuit.release_probe()

        raise ProviderRetriesExhausted(
            kind=last_kind,
            attempts=attempts,
            provider_calls=calls,
            detail=last_detail,
        )
