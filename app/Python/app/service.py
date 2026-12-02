"""Orquestación de la firma idempotente por lotes.

Flujo por petición:
1. Admisión (429 si la cola interna está saturada).
2. Reclamo atómico por ``invoice_id`` en ``signature_requests``.
3. Solo los ganadores llaman al proveedor, con un único ``Idempotency-Key``
   derivado de los IDs ordenados (el mismo conjunto ⇒ misma respuesta cacheada).
4. Los perdedores esperan hasta 10 s (poll 100 ms) y devuelven el resultado
   original; si no está listo, 202.
"""
from __future__ import annotations

import asyncio
import hashlib
import logging
import time
import uuid
from typing import Iterable

from app.circuit_breaker import CircuitBreaker, CircuitOpenError
from app.contingency import ContingencySink
from app.metrics import Metrics
from app.provider_client import (
    LeaseLostError,
    ProviderPermanentFailure,
    ProviderRetriesExhausted,
    ProviderSigner,
)
from app.rate_limiter import SaturationError
from app.repository import (
    RepositoryLeaseLostError,
    SignatureRepository,
    SignedInvoice,
    dump_payload,
)
from app.schemas import InvoicePayload, InvoiceResult, SignInvoiceRequest

logger = logging.getLogger(__name__)

# El lock es de 15 s; se renueva solo si han pasado 8 s desde la última renovación.
# Así una llamada de 2 s + backoff siempre cabe dentro del lease vigente.
LOCK_REFRESH_SECONDS = 8.0


def make_idempotency_key(invoice_ids: Iterable[int]) -> str:
    joined = ",".join(str(invoice_id) for invoice_id in sorted(invoice_ids))
    return "dian-" + hashlib.sha256(joined.encode("utf-8")).hexdigest()


class SigningService:
    def __init__(
        self,
        settings,
        repository: SignatureRepository,
        signer: ProviderSigner,
        circuit: CircuitBreaker,
        metrics: Metrics,
        sink: ContingencySink,
        admission: asyncio.Semaphore | None = None,
    ) -> None:
        self._settings = settings
        self._repo = repository
        self._signer = signer
        self._circuit = circuit
        self._metrics = metrics
        self._sink = sink
        self._admission = admission or asyncio.Semaphore(
            settings.admission_max_in_flight
        )

    @property
    def admission(self) -> asyncio.Semaphore:
        return self._admission

    async def sign_batch(
        self, request: SignInvoiceRequest, correlation_id: str
    ) -> tuple[int, dict]:
        invoices = list(request.invoices)
        batch_id = str(request.batch_id)
        self._metrics.incr("sign_requests_total")
        self._metrics.incr("invoices_received_total", len(invoices))

        acquired = False
        try:
            try:
                await asyncio.wait_for(
                    self._admission.acquire(),
                    timeout=max(self._settings.admission_wait_seconds, 0.001),
                )
                acquired = True
            except (asyncio.TimeoutError, TimeoutError) as exc:
                raise SaturationError("admission_queue_full") from exc
            return await self._sign_batch_inner(batch_id, invoices, correlation_id)
        finally:
            if acquired:
                self._admission.release()

    async def _release_claim_safe(self, invoice_id: int, token: str) -> None:
        try:
            await self._repo.release_claim(invoice_id, token)
        except Exception:  # noqa: BLE001 - limpieza best-effort
            logger.warning("release_claim_failed", extra={"invoice_id": invoice_id})

    async def _release_all(self, tokens: dict[int, str]) -> None:
        for invoice_id, token in tokens.items():
            await self._release_claim_safe(invoice_id, token)

    async def _sign_batch_inner(
        self, batch_id: str, invoices: list[InvoicePayload], correlation_id: str
    ) -> tuple[int, dict]:
        # No se pre-consulta el circuito aquí: la puerta autoritativa es
        # CircuitBreaker.acquire(), que también gestiona la transición a
        # half_open. Si está abierto, el signer lanza CircuitOpenError y se
        # liberan los claims reclamados antes de responder 503.
        started = time.monotonic()
        deadline = started + self._settings.loser_wait_seconds
        results: dict[int, InvoiceResult] = {}
        pending: list[int] = []
        claims: dict[int, InvoicePayload] = {}
        tokens: dict[int, str] = {}

        for invoice in invoices:
            token = str(uuid.uuid4())
            claimed = await self._repo.try_claim(
                invoice.invoice_id, batch_id, token, self._settings.lock_seconds
            )
            if claimed:
                claims[invoice.invoice_id] = invoice
                tokens[invoice.invoice_id] = token
                continue
            self._metrics.incr("claim_conflicts_total")
            stored = await self._repo.read_result(invoice.invoice_id)
            if stored is not None and stored.is_terminal:
                results[invoice.invoice_id] = stored.to_result()
                self._metrics.incr("idempotent_replay_total")
            else:
                pending.append(invoice.invoice_id)

        provider_calls = 0
        if claims:
            last_renewal = time.monotonic()

            async def renew() -> bool:
                nonlocal last_renewal
                if time.monotonic() - last_renewal < LOCK_REFRESH_SECONDS:
                    return True
                renewed = True
                for invoice_id, token in tokens.items():
                    if not await self._repo.renew_claim(
                        invoice_id, token, self._settings.lock_seconds
                    ):
                        renewed = False
                if renewed:
                    last_renewal = time.monotonic()
                return renewed

            try:
                outcome = await self._signer.sign(
                    batch_id=batch_id,
                    invoices=list(claims.values()),
                    idempotency_key=make_idempotency_key(claims.keys()),
                    correlation_id=correlation_id,
                    on_attempt=renew,
                )
            except CircuitOpenError:
                await self._release_all(tokens)
                raise
            except SaturationError:
                await self._release_all(tokens)
                raise
            except LeaseLostError:
                self._metrics.incr("lock_lost_total")
                await self._release_all(tokens)
                pending.extend(claims.keys())
            except ProviderPermanentFailure as exc:
                provider_calls = exc.provider_calls
                for invoice_id in claims:
                    try:
                        await self._repo.mark_failed(
                            invoice_id, tokens[invoice_id], str(exc), exc.attempts
                        )
                    except RepositoryLeaseLostError:
                        # El lease ya no es nuestro: ni resultado terminal ni
                        # publicación. Se libera y el resto del lote continúa.
                        self._metrics.incr("lease_lost_on_write_total")
                        await self._release_claim_safe(
                            invoice_id, tokens[invoice_id]
                        )
                        pending.append(invoice_id)
                        continue
                    results[invoice_id] = InvoiceResult(
                        invoice_id=invoice_id, status="failed", attempts=exc.attempts
                    )
                    self._metrics.incr("failed_total")
            except ProviderRetriesExhausted as exc:
                provider_calls = exc.provider_calls
                for invoice_id, invoice in claims.items():
                    payload = invoice.model_dump(mode="json")
                    try:
                        await self._repo.mark_contingency(
                            invoice_id,
                            tokens[invoice_id],
                            batch_id,
                            dump_payload(payload),
                            str(exc),
                            exc.attempts,
                            self._settings.contingency_retry_delay_seconds,
                        )
                    except RepositoryLeaseLostError:
                        # La transacción revirtió el upsert: no hay contingencia
                        # persistida. Sin sink, sin resultado; se libera y sigue.
                        self._metrics.incr("lease_lost_on_write_total")
                        await self._release_claim_safe(
                            invoice_id, tokens[invoice_id]
                        )
                        pending.append(invoice_id)
                        continue
                    await self._sink.publish(
                        invoice_id=invoice_id,
                        batch_id=batch_id,
                        payload=payload,
                        error=str(exc),
                        attempts=exc.attempts,
                    )
                    results[invoice_id] = InvoiceResult(
                        invoice_id=invoice_id,
                        status="contingency",
                        attempts=exc.attempts,
                    )
                    self._metrics.incr("contingency_total")
            else:
                provider_calls = outcome.provider_calls
                signed_batch = [
                    SignedInvoice(
                        invoice_id=item.invoice_id,
                        signature=item.signature,
                        provider_reference=item.provider_reference,
                    )
                    for item in outcome.results
                ]
                try:
                    await self._repo.mark_signed_batch(
                        signed_batch, tokens, outcome.attempts
                    )
                except RepositoryLeaseLostError:
                    # El rollback es total: no se marca ningún resultado como
                    # firmado. Se liberan los claims y el lote pasa a 202; el
                    # reintento reutiliza la misma clave del proveedor porque el
                    # conjunto de facturas no cambió.
                    self._metrics.incr("lease_lost_on_write_total")
                    await self._release_all(tokens)
                    pending.extend(claims.keys())
                else:
                    for item in outcome.results:
                        results[item.invoice_id] = InvoiceResult(
                            invoice_id=item.invoice_id,
                            status="signed",
                            signature=item.signature,
                            provider_reference=item.provider_reference,
                            attempts=outcome.attempts,
                        )
                        self._metrics.incr("signed_total")

        pending = list(dict.fromkeys(pending))
        while pending:
            stored_map = await self._repo.read_results(pending)
            still_pending: list[int] = []
            for invoice_id in pending:
                stored = stored_map.get(invoice_id)
                if stored is not None and stored.is_terminal:
                    results[invoice_id] = stored.to_result()
                    self._metrics.incr("idempotent_replay_total")
                else:
                    still_pending.append(invoice_id)
            pending = still_pending
            if not pending:
                break
            remaining = deadline - time.monotonic()
            if remaining <= 0:
                break
            await asyncio.sleep(
                min(self._settings.loser_poll_interval_seconds, remaining)
            )

        missing = [
            invoice.invoice_id
            for invoice in invoices
            if invoice.invoice_id not in results and invoice.invoice_id not in pending
        ]
        if missing:
            pending.extend(missing)

        ordered = [
            results[invoice.invoice_id].model_dump(mode="json")
            for invoice in invoices
            if invoice.invoice_id in results
        ]
        circuit_state = str(self._circuit.snapshot()["state"])
        duration_ms = round((time.monotonic() - started) * 1000, 1)

        if pending:
            self._metrics.incr("pending_batches_total")
            logger.info(
                "sign_batch_pending",
                extra={
                    "correlation_id": correlation_id,
                    "batch_id": batch_id,
                    "pending_invoices": len(pending),
                    "duration_ms": duration_ms,
                },
            )
            return 202, {
                "batch_id": batch_id,
                "status": "pending",
                "results": ordered,
                "pending_invoice_ids": pending,
                "provider_calls": provider_calls,
                "circuit_state": circuit_state,
                "retry_after_ms": 1000,
            }

        logger.info(
            "sign_batch_completed",
            extra={
                "correlation_id": correlation_id,
                "batch_id": batch_id,
                "invoices": len(ordered),
                "provider_calls": provider_calls,
                "duration_ms": duration_ms,
            },
        )
        return 200, {
            "batch_id": batch_id,
            "results": ordered,
            "provider_calls": provider_calls,
            "circuit_state": circuit_state,
        }
