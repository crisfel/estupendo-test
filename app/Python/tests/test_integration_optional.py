"""Integración opcional contra MySQL 8.0 y Redis 7 reales.

NO se ejecuta por defecto. Requiere ``RUN_INTEGRATION=1`` y los servicios del
compose arriba. Los IDs son sintéticos (``uuid4``) y cada test limpia en
``finally`` sus propias filas de ``signature_requests`` y
``contingency_invoices`` con parámetros y solo esos IDs; nunca toca ``invoices``
ni otras filas. Es limpieza del entorno demo de Docker, no de una base
protegida. El stream de Redis de prueba usa un nombre único y se elimina al
final (además de tener TTL de 60 s).
"""
from __future__ import annotations

import os
import uuid

import aiomysql
import pytest
import redis.asyncio as redis

from app.config import Settings
from app.repository import (
    MySqlRepository,
    RepositoryLeaseLostError,
    SignedInvoice,
)

pytestmark = pytest.mark.skipif(
    os.getenv("RUN_INTEGRATION") != "1",
    reason="requiere RUN_INTEGRATION=1 y los servicios Docker (MySQL/Redis)",
)


def _synthetic_id() -> int:
    """ID fuera del rango real (>= 10^15) y distinto en cada ejecución."""
    return 10**15 + (uuid.uuid4().int % 10**12)


async def _delete_synthetic_rows(
    settings: Settings, invoice_ids: list[int]
) -> None:
    placeholders = ", ".join(["%s"] * len(invoice_ids))
    connection = await aiomysql.connect(
        host=settings.database_host,
        port=settings.database_port,
        user=settings.database_user,
        password=settings.database_password,
        db=settings.database_name,
        charset="utf8mb4",
        autocommit=True,
    )
    try:
        async with connection.cursor() as cursor:
            await cursor.execute(
                f"DELETE FROM contingency_invoices WHERE invoice_id IN ({placeholders})",
                tuple(invoice_ids),
            )
            await cursor.execute(
                f"DELETE FROM signature_requests WHERE invoice_id IN ({placeholders})",
                tuple(invoice_ids),
            )
    finally:
        connection.close()


async def test_mysql_claim_renew_sign_roundtrip():
    settings = Settings.from_env()
    repository = MySqlRepository(settings)
    invoice_id = _synthetic_id()
    await repository.open()
    try:
        try:
            assert await repository.ping() is True
            token = str(uuid.uuid4())
            batch_id = str(uuid.uuid4())

            assert (
                await repository.try_claim(invoice_id, batch_id, token, 15) is True
            )
            assert await repository.renew_claim(invoice_id, token, 15) is True
            assert (
                await repository.mark_signed(
                    invoice_id, token, "sig-integration", "DIAN-INTEGRATION", 1
                )
                is True
            )

            stored = await repository.read_result(invoice_id)
            assert stored is not None
            assert stored.status == "signed"
            assert stored.signature == "sig-integration"
            assert stored.provider_reference == "DIAN-INTEGRATION"
        finally:
            await _delete_synthetic_rows(settings, [invoice_id])
    finally:
        await repository.close()


async def test_mark_signed_batch_rolls_back_on_lease_mismatch():
    settings = Settings.from_env()
    repository = MySqlRepository(settings)
    first_id = _synthetic_id()
    second_id = first_id + 1
    await repository.open()
    try:
        try:
            batch_id = str(uuid.uuid4())
            first_token = str(uuid.uuid4())
            second_token = str(uuid.uuid4())

            assert (
                await repository.try_claim(first_id, batch_id, first_token, 15)
                is True
            )
            assert (
                await repository.try_claim(second_id, batch_id, second_token, 15)
                is True
            )

            with pytest.raises(RepositoryLeaseLostError):
                await repository.mark_signed_batch(
                    [
                        SignedInvoice(first_id, "sig-integration-a", "DIAN-A"),
                        SignedInvoice(second_id, "sig-integration-b", "DIAN-B"),
                    ],
                    {first_id: first_token, second_id: second_token + "-wrong"},
                    1,
                )

            first = await repository.read_result(first_id)
            second = await repository.read_result(second_id)
            assert first is not None and first.status == "processing"
            assert first.signature is None
            assert second is not None and second.status == "processing"
            assert second.signature is None
        finally:
            await _delete_synthetic_rows(settings, [first_id, second_id])
    finally:
        await repository.close()


async def test_redis_stream_roundtrip():
    settings = Settings.from_env()
    client = redis.from_url(settings.redis_url, decode_responses=True)
    stream = f"invoices:contingency:test:{uuid.uuid4().hex}"
    try:
        assert await client.ping() is True
        entry_id = await client.xadd(
            stream, {"invoice_id": "1"}, maxlen=10, approximate=True
        )
        assert entry_id
        entries = await client.xrange(stream)
        assert len(entries) == 1
        await client.expire(stream, 60)
    finally:
        try:
            await client.delete(stream)
        except Exception:  # noqa: BLE001 - limpieza best-effort
            pass
        await client.aclose()
