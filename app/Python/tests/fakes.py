"""Dobles de prueba en memoria.

El repositorio falso replica la semántica observable del SQL: claim atómico,
locks con vencimiento, estados terminales, takeover de ``contingency`` y cola de
contingencia. La corrección del SQL real se cubre con el test de integración
opcional contra MySQL 8.0 (``test_integration_optional.py``).
"""
from __future__ import annotations

import asyncio
import collections
import json
import time
from typing import Any, Callable, Sequence

import httpx

from app.contingency import ContingencySink
from app.db import RepositoryError
from app.main import create_app
from app.metrics import Metrics
from app.provider_client import CorruptProviderResponse, ProviderHTTPError
from app.repository import (
    ContingencyRow,
    RepositoryLeaseLostError,
    SignedInvoice,
    StoredResult,
)
from app.schemas import InvoicePayload

BATCH_ID = "3f1c2b4a-9d2e-4c1a-8b7a-1c2d3e4f5a6b"
OTHER_BATCH_ID = "11111111-2222-4333-8444-555555555555"


def invoice_payload(invoice_id: int = 1, **overrides: Any) -> dict[str, Any]:
    data: dict[str, Any] = {
        "invoice_id": invoice_id,
        "invoice_number": f"INV-2026-{invoice_id:09d}",
        "customer_tax_id": "NIT-900123",
        "amount": "1500.00",
        "currency": "COP",
        "issued_at": "2026-12-01T00:00:00Z",
    }
    data.update(overrides)
    return data


def sign_request(
    invoice_ids: tuple[int, ...] = (1,), batch_id: str = BATCH_ID
) -> dict[str, Any]:
    return {
        "batch_id": batch_id,
        "invoices": [invoice_payload(invoice_id) for invoice_id in invoice_ids],
    }


def invoice_model(invoice_id: int = 1) -> InvoicePayload:
    """Instancia Pydantic para probar ProviderSigner sin pasar por HTTP."""
    return InvoicePayload.model_validate(invoice_payload(invoice_id))


def signed_payload(invoices) -> dict[str, Any]:
    return {
        "results": [
            {
                "invoice_id": invoice.invoice_id,
                "status": "signed",
                "signature": f"sig-{invoice.invoice_id}",
                "provider_reference": f"DIAN-{invoice.invoice_id}",
            }
            for invoice in invoices
        ]
    }


def http_error(status: int) -> ProviderHTTPError:
    return ProviderHTTPError(status, "fake provider error")


def timeout_error() -> httpx.TimeoutException:
    return httpx.TimeoutException("fake timeout")


def corrupt_error() -> CorruptProviderResponse:
    return CorruptProviderResponse("invalid_json")


class FakeProviderClient:
    def __init__(
        self,
        handler: Callable[[int, list[InvoicePayload]], Any] | None = None,
        delay: float = 0.0,
        idempotent_cache: bool = False,
    ) -> None:
        self.calls = 0
        self.keys: list[str] = []
        self.batch_sizes: list[int] = []
        self.idempotent_hits = 0
        self.signatures_created = 0
        self._handler = handler
        self._delay = delay
        self._idempotent_cache = idempotent_cache
        self._cache: dict[str, dict[str, Any]] = {}

    def set_handler(self, handler: Callable[[int, list[InvoicePayload]], Any]) -> None:
        self._handler = handler

    async def post_sign(
        self,
        *,
        idempotency_key: str,
        batch_id: str,
        invoices,
        correlation_id: str | None = None,
    ) -> dict[str, Any]:
        self.calls += 1
        self.keys.append(idempotency_key)
        self.batch_sizes.append(len(invoices))
        if self._idempotent_cache:
            cached = self._cache.get(idempotency_key)
            if cached is not None:
                self.idempotent_hits += 1
                return cached
        if self._delay:
            await asyncio.sleep(self._delay)
        if self._handler is None:
            outcome = signed_payload(list(invoices))
        else:
            outcome = self._handler(self.calls, list(invoices))
        if isinstance(outcome, BaseException):
            raise outcome
        self.signatures_created += 1
        if self._idempotent_cache:
            self._cache[idempotency_key] = outcome
        return outcome


class FakeSignatureRepository:
    def __init__(self) -> None:
        self.rows: dict[int, dict[str, Any]] = {}
        self.contingencies: dict[int, dict[str, Any]] = {}
        self.calls: collections.Counter[str] = collections.Counter()
        self.stale_locks_released = 0
        self.fail_next_batch_write = False
        self.batch_write_failures = 0
        self.fail_next_failed_write = False
        self.fail_next_contingency_write = False
        self.fail_next_contingency_done = False
        self.fail_contingency_reschedule = False
        self._next_contingency_id = 1
        self._lock = asyncio.Lock()

    # ------------------------------------------------------------------ setup

    def _new_row(
        self,
        invoice_id: int,
        batch_id: str,
        *,
        status: str = "processing",
        attempts: int = 0,
        lock_token: str | None = None,
        locked_until: float | None = None,
        signature: str | None = None,
        provider_reference: str | None = None,
        last_error: str | None = None,
    ) -> dict[str, Any]:
        return {
            "invoice_id": invoice_id,
            "batch_id": batch_id,
            "status": status,
            "attempts": attempts,
            "lock_token": lock_token,
            "locked_until": locked_until,
            "signature": signature,
            "provider_reference": provider_reference,
            "last_error": last_error,
            "signed_at": None,
        }

    async def seed_contingency(
        self, invoice_id: int = 10, attempts: int = 0
    ) -> None:
        payload_json = json.dumps(invoice_payload(invoice_id))
        async with self._lock:
            self.rows[invoice_id] = self._new_row(
                invoice_id,
                BATCH_ID,
                status="contingency",
                attempts=attempts,
                last_error="provider_retries_exhausted",
            )
            row_id = self._next_contingency_id
            self._next_contingency_id += 1
            self.contingencies[invoice_id] = {
                "id": row_id,
                "invoice_id": invoice_id,
                "batch_id": BATCH_ID,
                "payload_json": payload_json,
                "status": "pending",
                "attempts": attempts,
                "next_attempt_at": time.monotonic(),
                "last_error": "provider_retries_exhausted",
            }

    # ----------------------------------------------------------- repository

    async def open(self) -> None:
        self.calls["open"] += 1

    async def close(self) -> None:
        self.calls["close"] += 1

    async def ping(self) -> bool:
        return True

    async def release_stale_locks(self) -> int:
        now = time.monotonic()
        released = 0
        async with self._lock:
            for row in self.rows.values():
                if (
                    row["status"] == "processing"
                    and row["lock_token"] is not None
                    and (row["locked_until"] is None or row["locked_until"] <= now)
                ):
                    row["lock_token"] = None
                    row["locked_until"] = None
                    released += 1
        self.stale_locks_released += released
        return released

    async def try_claim(
        self, invoice_id: int, batch_id: str, lock_token: str, lock_seconds: int
    ) -> bool:
        now = time.monotonic()
        async with self._lock:
            row = self.rows.get(invoice_id)
            if row is None:
                self.rows[invoice_id] = self._new_row(
                    invoice_id,
                    batch_id,
                    lock_token=lock_token,
                    locked_until=now + lock_seconds,
                )
                return True
            if row["status"] not in ("processing", "contingency"):
                return False
            if (
                row["lock_token"] is not None
                and row["locked_until"] is not None
                and row["locked_until"] > now
            ):
                return False
            row.update(
                {
                    "status": "processing",
                    "batch_id": batch_id,
                    "lock_token": lock_token,
                    "locked_until": now + lock_seconds,
                }
            )
            row["attempts"] += 1
            return True

    async def renew_claim(
        self, invoice_id: int, lock_token: str, lock_seconds: int
    ) -> bool:
        async with self._lock:
            row = self.rows.get(invoice_id)
            if (
                row is None
                or row["status"] != "processing"
                or row["lock_token"] != lock_token
            ):
                return False
            row["locked_until"] = time.monotonic() + lock_seconds
            return True

    async def release_claim(self, invoice_id: int, lock_token: str) -> None:
        async with self._lock:
            row = self.rows.get(invoice_id)
            if (
                row is not None
                and row["status"] == "processing"
                and row["lock_token"] == lock_token
            ):
                row["lock_token"] = None
                row["locked_until"] = None

    def _stored(self, row: dict[str, Any]) -> StoredResult:
        return StoredResult(
            invoice_id=row["invoice_id"],
            status=row["status"],
            attempts=row["attempts"],
            signature=row["signature"],
            provider_reference=row["provider_reference"],
            last_error=row["last_error"],
        )

    async def read_result(self, invoice_id: int) -> StoredResult | None:
        async with self._lock:
            row = self.rows.get(invoice_id)
            return self._stored(row) if row is not None else None

    async def read_results(self, invoice_ids) -> dict[int, StoredResult]:
        async with self._lock:
            return {
                invoice_id: self._stored(self.rows[invoice_id])
                for invoice_id in invoice_ids
                if invoice_id in self.rows
            }

    async def mark_signed(
        self,
        invoice_id: int,
        lock_token: str,
        signature: str,
        provider_reference: str,
        attempts: int,
    ) -> bool:
        async with self._lock:
            row = self.rows.get(invoice_id)
            if row is None or row["lock_token"] != lock_token:
                return False
            row.update(
                {
                    "status": "signed",
                    "signature": signature,
                    "provider_reference": provider_reference,
                    "attempts": attempts,
                    "last_error": None,
                    "lock_token": None,
                    "locked_until": None,
                    "signed_at": time.monotonic(),
                }
            )
            return True

    async def mark_signed_batch(
        self,
        results: Sequence[SignedInvoice],
        tokens: dict[int, str],
        attempts: int,
    ) -> None:
        async with self._lock:
            if self.fail_next_batch_write:
                self.fail_next_batch_write = False
                self.batch_write_failures += 1
                raise RepositoryLeaseLostError(
                    results[0].invoice_id if results else -1
                )
            # Validación completa antes de mutar: replica el rollback total.
            for item in results:
                token = tokens.get(item.invoice_id)
                row = self.rows.get(item.invoice_id)
                if (
                    token is None
                    or row is None
                    or row["status"] != "processing"
                    or row["lock_token"] != token
                ):
                    raise RepositoryLeaseLostError(item.invoice_id)
            for item in results:
                row = self.rows[item.invoice_id]
                row.update(
                    {
                        "status": "signed",
                        "signature": item.signature,
                        "provider_reference": item.provider_reference,
                        "attempts": attempts,
                        "last_error": None,
                        "lock_token": None,
                        "locked_until": None,
                        "signed_at": time.monotonic(),
                    }
                )

    async def mark_failed(
        self, invoice_id: int, lock_token: str, error: str, attempts: int
    ) -> None:
        async with self._lock:
            if self.fail_next_failed_write:
                self.fail_next_failed_write = False
                raise RepositoryLeaseLostError(invoice_id)
            row = self.rows.get(invoice_id)
            if row is None or row["lock_token"] != lock_token:
                raise RepositoryLeaseLostError(invoice_id)
            row.update(
                {
                    "status": "failed",
                    "last_error": error,
                    "attempts": attempts,
                    "lock_token": None,
                    "locked_until": None,
                }
            )

    async def mark_contingency(
        self,
        invoice_id: int,
        lock_token: str,
        batch_id: str,
        payload_json: str,
        error: str,
        attempts: int,
        retry_delay_seconds: float,
    ) -> None:
        async with self._lock:
            if self.fail_next_contingency_write:
                self.fail_next_contingency_write = False
                raise RepositoryLeaseLostError(invoice_id)
            row = self.rows.get(invoice_id)
            if (
                row is None
                or row["status"] != "processing"
                or row["lock_token"] != lock_token
            ):
                # Equivale al rollback de la transacción: no se persiste el
                # upsert si el estado de firma no es nuestro.
                raise RepositoryLeaseLostError(invoice_id)
            existing = self.contingencies.get(invoice_id)
            if existing is None:
                row_id = self._next_contingency_id
                self._next_contingency_id += 1
                self.contingencies[invoice_id] = {
                    "id": row_id,
                    "invoice_id": invoice_id,
                    "batch_id": batch_id,
                    "payload_json": payload_json,
                    "status": "pending",
                    "attempts": 0,
                    "next_attempt_at": time.monotonic() + retry_delay_seconds,
                    "last_error": error,
                }
            elif existing["status"] != "done":
                if existing["status"] == "failed":
                    existing["attempts"] = 0
                existing.update(
                    {
                        "batch_id": batch_id,
                        "payload_json": payload_json,
                        "status": "pending",
                        "next_attempt_at": time.monotonic() + retry_delay_seconds,
                        "last_error": error,
                    }
                )
            row.update(
                {
                    "status": "contingency",
                    "last_error": error,
                    "attempts": attempts,
                    "lock_token": None,
                    "locked_until": None,
                }
            )

    async def reset_stale_contingency(self, older_than_seconds: float) -> int:
        async with self._lock:
            recovered = 0
            for contingency in self.contingencies.values():
                if contingency["status"] == "processing":
                    contingency["status"] = "pending"
                    contingency["next_attempt_at"] = time.monotonic()
                    recovered += 1
            return recovered

    async def claim_due_contingency(self, limit: int) -> list[ContingencyRow]:
        async with self._lock:
            now = time.monotonic()
            due = sorted(
                [
                    contingency
                    for contingency in self.contingencies.values()
                    if contingency["status"] == "pending"
                    and contingency["next_attempt_at"] <= now
                ],
                key=lambda item: (item["next_attempt_at"], item["id"]),
            )[:limit]
            for contingency in due:
                contingency["status"] = "processing"
            return [
                ContingencyRow(
                    id=contingency["id"],
                    invoice_id=contingency["invoice_id"],
                    batch_id=contingency["batch_id"],
                    payload_json=contingency["payload_json"],
                    attempts=contingency["attempts"],
                )
                for contingency in due
            ]

    async def mark_contingency_done(
        self,
        row_id: int,
        invoice_id: int,
        signature: str | None,
        provider_reference: str | None,
        attempts: int,
    ) -> None:
        async with self._lock:
            if self.fail_next_contingency_done:
                self.fail_next_contingency_done = False
                raise RepositoryError("forced_contingency_done_failure")
            for contingency in self.contingencies.values():
                if contingency["id"] == row_id:
                    contingency.update(
                        {"status": "done", "attempts": attempts, "last_error": None}
                    )
            row = self.rows.get(invoice_id)
            if row is None:
                self.rows[invoice_id] = self._new_row(
                    invoice_id,
                    BATCH_ID,
                    status="signed",
                    attempts=attempts,
                    signature=signature,
                    provider_reference=provider_reference,
                )
                self.rows[invoice_id]["signed_at"] = time.monotonic()
                return
            row.update(
                {
                    "status": "signed",
                    "signature": signature,
                    "provider_reference": provider_reference,
                    "attempts": attempts,
                    "last_error": None,
                    "lock_token": None,
                    "locked_until": None,
                }
            )

    async def reschedule_contingency(
        self, row_id: int, attempts: int, delay_seconds: float, error: str
    ) -> None:
        async with self._lock:
            if self.fail_contingency_reschedule:
                raise RepositoryError("forced_contingency_reschedule_failure")
            for contingency in self.contingencies.values():
                if contingency["id"] == row_id:
                    contingency.update(
                        {
                            "status": "pending",
                            "attempts": attempts,
                            "next_attempt_at": time.monotonic() + delay_seconds,
                            "last_error": error,
                        }
                    )

    async def mark_contingency_failed(
        self, row_id: int, invoice_id: int, error: str, attempts: int
    ) -> None:
        async with self._lock:
            for contingency in self.contingencies.values():
                if contingency["id"] == row_id:
                    contingency.update(
                        {
                            "status": "failed",
                            "attempts": attempts,
                            "last_error": error,
                        }
                    )
            row = self.rows.get(invoice_id)
            if row is not None and row["status"] != "signed":
                row.update(
                    {
                        "status": "failed",
                        "last_error": error,
                        "lock_token": None,
                        "locked_until": None,
                    }
                )


class FakeWorkerApi:
    def __init__(self, handler: Callable[[int, InvoicePayload], tuple[int, Any]]) -> None:
        self.calls: list[tuple[str, int]] = []
        self._handler = handler

    async def sign(
        self,
        *,
        batch_id: str,
        invoice: InvoicePayload,
        correlation_id: str | None = None,
    ) -> tuple[int, Any]:
        self.calls.append((batch_id, invoice.invoice_id))
        return self._handler(len(self.calls), invoice)


class FakeRedis:
    def __init__(self, fail: bool = False) -> None:
        self.fail = fail
        self.entries: list[tuple[str, dict[str, str]]] = []

    async def ping(self) -> bool:
        if self.fail:
            raise RuntimeError("redis down")
        return True

    async def xadd(self, name, fields, maxlen=None, approximate=True):
        if self.fail:
            raise RuntimeError("redis down")
        self.entries.append((name, dict(fields)))
        return f"{len(self.entries)}-0"

    async def aclose(self) -> None:
        return None


def build_app(
    settings,
    *,
    repository=None,
    provider=None,
    metrics: Metrics | None = None,
    circuit=None,
    sink: ContingencySink | None = None,
):
    metrics = metrics or Metrics()
    return create_app(
        settings=settings,
        repository=repository or FakeSignatureRepository(),
        provider_client=provider or FakeProviderClient(),
        metrics=metrics,
        circuit=circuit,
        sink=sink or ContingencySink(settings, metrics, redis_enabled=False),
    )
