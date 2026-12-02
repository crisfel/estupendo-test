"""Repositorio MySQL del estado de firma y de la contingencia.

``signature_requests`` y ``contingency_invoices`` son propiedad lógica de este
servicio; ``invoices`` pertenece a Laravel y este módulo nunca la escribe.
"""
from __future__ import annotations

import json
from dataclasses import dataclass
from typing import Protocol, Sequence

import aiomysql

from app.config import Settings
from app.db import Database, RepositoryError, safe_error_code
from app.schemas import InvoiceResult

_TERMINAL_STATUSES = frozenset({"signed", "failed", "contingency"})


def _clip(value: str, size: int = 500) -> str:
    return value if len(value) <= size else value[:size]


class RepositoryLeaseLostError(Exception):
    """El lease de una factura se perdió: la transacción debe revertirse.

    Se usa en ``mark_signed_batch`` para forzar el rollback total del lote y
    evitar firmas parciales que cambiarían el subconjunto reclamado y, con él,
    la ``Idempotency-Key`` del proveedor.
    """

    def __init__(self, invoice_id: int) -> None:
        super().__init__(f"lease_lost:{invoice_id}")
        self.invoice_id = invoice_id


@dataclass(frozen=True)
class SignedInvoice:
    invoice_id: int
    signature: str
    provider_reference: str


@dataclass(frozen=True)
class StoredResult:
    invoice_id: int
    status: str
    attempts: int
    signature: str | None
    provider_reference: str | None
    last_error: str | None

    @property
    def is_terminal(self) -> bool:
        return self.status in _TERMINAL_STATUSES

    def to_result(self) -> InvoiceResult:
        if self.status not in _TERMINAL_STATUSES:
            raise ValueError(f"non terminal status {self.status!r}")
        return InvoiceResult(
            invoice_id=self.invoice_id,
            status=self.status,  # type: ignore[arg-type]
            signature=self.signature,
            provider_reference=self.provider_reference,
            attempts=self.attempts,
        )


@dataclass(frozen=True)
class ContingencyRow:
    id: int
    invoice_id: int
    batch_id: str
    payload_json: str
    attempts: int


class SignatureRepository(Protocol):
    async def open(self) -> None: ...

    async def close(self) -> None: ...

    async def ping(self) -> bool: ...

    async def release_stale_locks(self) -> int: ...

    async def try_claim(
        self, invoice_id: int, batch_id: str, lock_token: str, lock_seconds: int
    ) -> bool: ...

    async def renew_claim(self, invoice_id: int, lock_token: str, lock_seconds: int) -> bool: ...

    async def release_claim(self, invoice_id: int, lock_token: str) -> None: ...

    async def read_result(self, invoice_id: int) -> StoredResult | None: ...

    async def read_results(self, invoice_ids: Sequence[int]) -> dict[int, StoredResult]: ...

    async def mark_signed(
        self,
        invoice_id: int,
        lock_token: str,
        signature: str,
        provider_reference: str,
        attempts: int,
    ) -> bool: ...

    async def mark_signed_batch(
        self,
        results: Sequence[SignedInvoice],
        tokens: dict[int, str],
        attempts: int,
    ) -> None: ...

    async def mark_failed(
        self, invoice_id: int, lock_token: str, error: str, attempts: int
    ) -> None: ...

    async def mark_contingency(
        self,
        invoice_id: int,
        lock_token: str,
        batch_id: str,
        payload_json: str,
        error: str,
        attempts: int,
        retry_delay_seconds: float,
    ) -> None: ...

    async def reset_stale_contingency(self, older_than_seconds: float) -> int: ...

    async def claim_due_contingency(self, limit: int) -> list[ContingencyRow]: ...

    async def mark_contingency_done(
        self,
        row_id: int,
        invoice_id: int,
        signature: str | None,
        provider_reference: str | None,
        attempts: int,
    ) -> None: ...

    async def reschedule_contingency(
        self, row_id: int, attempts: int, delay_seconds: float, error: str
    ) -> None: ...

    async def mark_contingency_failed(
        self, row_id: int, invoice_id: int, error: str, attempts: int
    ) -> None: ...


_SELECT_ROW = (
    "SELECT invoice_id, status, attempts, signature, provider_reference, last_error "
    "FROM signature_requests WHERE invoice_id = %s"
)

_SELECT_ROWS = (
    "SELECT invoice_id, status, attempts, signature, provider_reference, last_error "
    "FROM signature_requests WHERE invoice_id IN ({placeholders})"
)


def _row_to_stored(row: dict) -> StoredResult:
    return StoredResult(
        invoice_id=int(row["invoice_id"]),
        status=str(row["status"]),
        attempts=int(row["attempts"]),
        signature=row["signature"],
        provider_reference=row["provider_reference"],
        last_error=row["last_error"],
    )


class MySqlRepository:
    def __init__(self, settings: Settings) -> None:
        self._settings = settings
        self._db = Database(settings)

    async def open(self) -> None:
        await self._db.connect()

    async def close(self) -> None:
        await self._db.close()

    async def ping(self) -> bool:
        return await self._db.ping()

    # ------------------------------------------------------------------ locks

    async def release_stale_locks(self) -> int:
        """Libera locks vencidos al arrancar (una sola instancia por contrato)."""
        return await self._db.execute(
            "UPDATE signature_requests SET lock_token = NULL, locked_until = NULL "
            "WHERE status = 'processing' AND lock_token IS NOT NULL "
            "AND (locked_until IS NULL OR locked_until <= NOW(3))"
        )

    async def try_claim(
        self, invoice_id: int, batch_id: str, lock_token: str, lock_seconds: int
    ) -> bool:
        """Reclama una factura de forma atómica.

        Estados reclamables: ``processing`` con lock libre/vencido y
        ``contingency`` (resultado no definitivo, se reintenta). ``signed`` y
        ``failed`` son terminales para la idempotencia.
        """
        inserted = await self._db.execute(
            "INSERT IGNORE INTO signature_requests "
            "(invoice_id, batch_id, status, attempts, lock_token, locked_until) "
            "VALUES (%s, %s, 'processing', 0, %s, TIMESTAMPADD(SECOND, %s, NOW(3)))",
            (invoice_id, batch_id, lock_token, lock_seconds),
        )
        if inserted == 1:
            return True
        updated = await self._db.execute(
            "UPDATE signature_requests SET status = 'processing', batch_id = %s, "
            "lock_token = %s, locked_until = TIMESTAMPADD(SECOND, %s, NOW(3)), "
            "attempts = attempts + 1 "
            "WHERE invoice_id = %s AND status IN ('processing', 'contingency') "
            "AND (lock_token IS NULL OR locked_until IS NULL OR locked_until <= NOW(3))",
            (batch_id, lock_token, lock_seconds, invoice_id),
        )
        return updated == 1

    async def renew_claim(self, invoice_id: int, lock_token: str, lock_seconds: int) -> bool:
        updated = await self._db.execute(
            "UPDATE signature_requests "
            "SET locked_until = TIMESTAMPADD(SECOND, %s, NOW(3)) "
            "WHERE invoice_id = %s AND lock_token = %s AND status = 'processing'",
            (lock_seconds, invoice_id, lock_token),
        )
        return updated == 1

    async def release_claim(self, invoice_id: int, lock_token: str) -> None:
        await self._db.execute(
            "UPDATE signature_requests SET lock_token = NULL, locked_until = NULL "
            "WHERE invoice_id = %s AND lock_token = %s AND status = 'processing'",
            (invoice_id, lock_token),
        )

    # ----------------------------------------------------------------- reads

    async def read_result(self, invoice_id: int) -> StoredResult | None:
        row = await self._db.fetch_one(_SELECT_ROW, (invoice_id,))
        return _row_to_stored(row) if row else None

    async def read_results(self, invoice_ids: Sequence[int]) -> dict[int, StoredResult]:
        ids = list(invoice_ids)
        if not ids:
            return {}
        placeholders = ", ".join(["%s"] * len(ids))
        rows = await self._db.fetch_all(
            _SELECT_ROWS.format(placeholders=placeholders), tuple(ids)
        )
        return {int(row["invoice_id"]): _row_to_stored(row) for row in rows}

    # ---------------------------------------------------------------- writes

    async def mark_signed(
        self,
        invoice_id: int,
        lock_token: str,
        signature: str,
        provider_reference: str,
        attempts: int,
    ) -> bool:
        updated = await self._db.execute(
            "UPDATE signature_requests SET status = 'signed', signature = %s, "
            "provider_reference = %s, attempts = %s, last_error = NULL, "
            "signed_at = COALESCE(signed_at, NOW(3)), lock_token = NULL, locked_until = NULL "
            "WHERE invoice_id = %s AND lock_token = %s",
            (signature, provider_reference, attempts, invoice_id, lock_token),
        )
        return updated == 1

    async def mark_signed_batch(
        self,
        results: Sequence[SignedInvoice],
        tokens: dict[int, str],
        attempts: int,
    ) -> None:
        """Firma todas las facturas del lote en una única transacción.

        Cualquier lease perdido (0 filas afectadas o token ausente) lanza
        ``RepositoryLeaseLostError`` y revierte el lote completo. Es la garantía
        de que un fallo a mitad de escritura no deja filas firmadas y otras
        ``processing``: si eso ocurriera, el reintento reclamaría un subconjunto
        distinto, generaría otra ``Idempotency-Key`` y podría firmar dos veces.
        """
        if not results:
            return
        try:
            async with self._db.transaction() as conn:
                async with conn.cursor() as cursor:
                    for item in results:
                        token = tokens.get(item.invoice_id)
                        if token is None:
                            raise RepositoryLeaseLostError(item.invoice_id)
                        await cursor.execute(
                            "UPDATE signature_requests SET status = 'signed', "
                            "signature = %s, provider_reference = %s, attempts = %s, "
                            "last_error = NULL, signed_at = COALESCE(signed_at, NOW(3)), "
                            "lock_token = NULL, locked_until = NULL "
                            "WHERE invoice_id = %s AND lock_token = %s",
                            (
                                item.signature,
                                item.provider_reference,
                                attempts,
                                item.invoice_id,
                                token,
                            ),
                        )
                        if cursor.rowcount != 1:
                            raise RepositoryLeaseLostError(item.invoice_id)
        except RepositoryLeaseLostError:
            raise
        except (aiomysql.Error, OSError) as exc:
            raise RepositoryError(
                f"signed_batch_failed:{safe_error_code(exc)}"
            ) from exc

    async def mark_failed(
        self, invoice_id: int, lock_token: str, error: str, attempts: int
    ) -> None:
        updated = await self._db.execute(
            "UPDATE signature_requests SET status = 'failed', last_error = %s, "
            "attempts = %s, lock_token = NULL, locked_until = NULL "
            "WHERE invoice_id = %s AND lock_token = %s",
            (_clip(error), attempts, invoice_id, lock_token),
        )
        if updated != 1:
            raise RepositoryLeaseLostError(invoice_id)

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
        """Upsert de contingencia + estado ``contingency`` en una transacción.

        El estado y el payload se confirman juntos: un fallo posterior en Redis o
        en el JSONL no deja la petición sin resultado observable. Si el UPDATE
        de ``signature_requests`` afecta 0 filas, el lease ya no es nuestro y se
        revierte también el upsert (``RepositoryLeaseLostError``): nunca se
        confirma una contingencia sin su estado de firma.
        """
        delay = max(0, int(round(retry_delay_seconds)))
        try:
            async with self._db.transaction() as conn:
                async with conn.cursor() as cursor:
                    await cursor.execute(
                        "INSERT INTO contingency_invoices "
                        "(invoice_id, batch_id, payload_json, status, attempts, "
                        "next_attempt_at, last_error) "
                        "VALUES (%s, %s, %s, 'pending', 0, "
                        "TIMESTAMPADD(SECOND, %s, NOW(3)), %s) "
                        "ON DUPLICATE KEY UPDATE "
                        "attempts = IF(status = 'failed', 0, attempts), "
                        "next_attempt_at = IF(status = 'done', next_attempt_at, "
                        "VALUES(next_attempt_at)), "
                        "payload_json = VALUES(payload_json), "
                        "batch_id = VALUES(batch_id), "
                        "last_error = VALUES(last_error), "
                        "status = IF(status = 'done', 'done', 'pending')",
                        (invoice_id, batch_id, payload_json, delay, _clip(error)),
                    )
                    await cursor.execute(
                        "UPDATE signature_requests SET status = 'contingency', "
                        "last_error = %s, attempts = %s, lock_token = NULL, locked_until = NULL "
                        "WHERE invoice_id = %s AND lock_token = %s",
                        (_clip(error), attempts, invoice_id, lock_token),
                    )
                    if cursor.rowcount != 1:
                        raise RepositoryLeaseLostError(invoice_id)
        except RepositoryLeaseLostError:
            raise
        except (aiomysql.Error, OSError) as exc:
            raise RepositoryError(f"contingency_write_failed:{safe_error_code(exc)}") from exc

    # ------------------------------------------------------ contingency work

    async def reset_stale_contingency(self, older_than_seconds: float) -> int:
        seconds = max(1, int(round(older_than_seconds)))
        return await self._db.execute(
            "UPDATE contingency_invoices SET status = 'pending', next_attempt_at = NOW(3) "
            "WHERE status = 'processing' "
            "AND updated_at < TIMESTAMPADD(SECOND, %s, NOW(3))",
            (-seconds,),
        )

    async def claim_due_contingency(self, limit: int) -> list[ContingencyRow]:
        try:
            async with self._db.transaction() as conn:
                async with conn.cursor() as cursor:
                    await cursor.execute(
                        "SELECT id, invoice_id, batch_id, payload_json, attempts "
                        "FROM contingency_invoices "
                        "WHERE status = 'pending' AND next_attempt_at <= NOW(3) "
                        "ORDER BY next_attempt_at ASC, id ASC "
                        "LIMIT %s FOR UPDATE SKIP LOCKED",
                        (limit,),
                    )
                    rows = list(await cursor.fetchall())
                    if not rows:
                        return []
                    ids = [int(row["id"]) for row in rows]
                    placeholders = ", ".join(["%s"] * len(ids))
                    await cursor.execute(
                        f"UPDATE contingency_invoices SET status = 'processing' "
                        f"WHERE id IN ({placeholders})",
                        tuple(ids),
                    )
                    return [
                        ContingencyRow(
                            id=int(row["id"]),
                            invoice_id=int(row["invoice_id"]),
                            batch_id=str(row["batch_id"]),
                            payload_json=(
                                row["payload_json"]
                                if isinstance(row["payload_json"], str)
                                else str(row["payload_json"])
                            ),
                            attempts=int(row["attempts"]),
                        )
                        for row in rows
                    ]
        except (aiomysql.Error, OSError) as exc:
            raise RepositoryError(f"contingency_claim_failed:{safe_error_code(exc)}") from exc

    async def mark_contingency_done(
        self,
        row_id: int,
        invoice_id: int,
        signature: str | None,
        provider_reference: str | None,
        attempts: int,
    ) -> None:
        try:
            async with self._db.transaction() as conn:
                async with conn.cursor() as cursor:
                    await cursor.execute(
                        "UPDATE contingency_invoices SET status = 'done', attempts = %s, "
                        "last_error = NULL WHERE id = %s",
                        (attempts, row_id),
                    )
                    await cursor.execute(
                        "UPDATE signature_requests SET status = 'signed', signature = %s, "
                        "provider_reference = %s, attempts = %s, last_error = NULL, "
                        "signed_at = COALESCE(signed_at, NOW(3)), "
                        "lock_token = NULL, locked_until = NULL "
                        "WHERE invoice_id = %s",
                        (signature, provider_reference, attempts, invoice_id),
                    )
        except (aiomysql.Error, OSError) as exc:
            raise RepositoryError(f"contingency_done_failed:{safe_error_code(exc)}") from exc

    async def reschedule_contingency(
        self, row_id: int, attempts: int, delay_seconds: float, error: str
    ) -> None:
        delay = max(0, int(round(delay_seconds)))
        await self._db.execute(
            "UPDATE contingency_invoices SET status = 'pending', attempts = %s, "
            "next_attempt_at = TIMESTAMPADD(SECOND, %s, NOW(3)), last_error = %s "
            "WHERE id = %s",
            (attempts, delay, _clip(error), row_id),
        )

    async def mark_contingency_failed(
        self, row_id: int, invoice_id: int, error: str, attempts: int
    ) -> None:
        try:
            async with self._db.transaction() as conn:
                async with conn.cursor() as cursor:
                    await cursor.execute(
                        "UPDATE contingency_invoices SET status = 'failed', attempts = %s, "
                        "last_error = %s WHERE id = %s",
                        (attempts, _clip(error), row_id),
                    )
                    await cursor.execute(
                        "UPDATE signature_requests SET status = 'failed', last_error = %s, "
                        "lock_token = NULL, locked_until = NULL "
                        "WHERE invoice_id = %s AND status <> 'signed'",
                        (_clip(error), invoice_id),
                    )
        except (aiomysql.Error, OSError) as exc:
            raise RepositoryError(f"contingency_failed_failed:{safe_error_code(exc)}") from exc


def dump_payload(payload: dict) -> str:
    return json.dumps(payload, ensure_ascii=False, separators=(",", ":"))
