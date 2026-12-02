"""Idempotencia por invoice_id: una sola llamada al proveedor por factura."""
from __future__ import annotations

import asyncio

import pytest
from httpx import ASGITransport, AsyncClient

from app.repository import RepositoryLeaseLostError, SignedInvoice
from app.service import make_idempotency_key
from tests.fakes import (
    BATCH_ID,
    OTHER_BATCH_ID,
    FakeProviderClient,
    FakeSignatureRepository,
    build_app,
    sign_request,
)


def _client(app) -> AsyncClient:
    return AsyncClient(transport=ASGITransport(app=app), base_url="http://test")


async def test_five_concurrent_requests_hit_provider_once(settings_factory):
    repository = FakeSignatureRepository()
    provider = FakeProviderClient(delay=0.2)
    settings = settings_factory(
        loser_wait_seconds=2.0, loser_poll_interval_seconds=0.005
    )
    app = build_app(settings, repository=repository, provider=provider)
    payload = sign_request((42,))

    async with _client(app) as client:
        responses = await asyncio.gather(
            *[
                client.post("/api/v1/sign-invoice", json=payload)
                for _ in range(5)
            ]
        )

    assert provider.calls == 1
    assert [response.status_code for response in responses] == [200] * 5
    signatures = {
        response.json()["results"][0]["signature"] for response in responses
    }
    assert signatures == {"sig-42"}
    assert repository.rows[42]["status"] == "signed"
    assert app.state.metrics.get("idempotent_replay_total") == 4


async def test_replay_returns_stored_result_without_provider_call(settings_factory):
    repository = FakeSignatureRepository()
    provider = FakeProviderClient()
    app = build_app(settings_factory(), repository=repository, provider=provider)

    async with _client(app) as client:
        first = await client.post("/api/v1/sign-invoice", json=sign_request((7,)))
        second = await client.post(
            "/api/v1/sign-invoice",
            json=sign_request((7,), batch_id=OTHER_BATCH_ID),
        )

    assert first.status_code == 200
    assert second.status_code == 200
    assert provider.calls == 1
    assert second.json()["provider_calls"] == 0
    assert (
        second.json()["results"][0]["signature"]
        == first.json()["results"][0]["signature"]
        == "sig-7"
    )
    assert second.json()["results"][0]["attempts"] == 1


async def test_second_request_returns_202_while_first_is_in_flight(settings_factory):
    repository = FakeSignatureRepository()
    provider = FakeProviderClient(delay=0.5)
    settings = settings_factory(
        loser_wait_seconds=0.05, loser_poll_interval_seconds=0.01
    )
    app = build_app(settings, repository=repository, provider=provider)
    payload = sign_request((7,))

    async with _client(app) as client:
        winner = asyncio.create_task(
            client.post("/api/v1/sign-invoice", json=payload)
        )
        await asyncio.sleep(0.05)
        loser = await client.post("/api/v1/sign-invoice", json=payload)
        first = await winner

    assert loser.status_code == 202
    assert loser.json()["status"] == "pending"
    assert loser.json()["pending_invoice_ids"] == [7]
    assert provider.calls == 1
    assert first.status_code == 200
    assert first.json()["results"][0]["status"] == "signed"


def test_idempotency_key_is_order_independent():
    assert make_idempotency_key([3, 1, 2]) == make_idempotency_key([1, 2, 3])
    assert make_idempotency_key([1]) != make_idempotency_key([2])
    assert make_idempotency_key([1]).startswith("dian-")


async def test_batch_write_is_atomic_and_retry_reuses_provider_key(settings_factory):
    repository = FakeSignatureRepository()
    provider = FakeProviderClient(idempotent_cache=True)
    settings = settings_factory(loser_wait_seconds=0.05)
    app = build_app(settings, repository=repository, provider=provider)
    payload = sign_request((31, 32))

    # Fuerza que la transacción del lote falle a mitad, después de que el
    # proveedor ya firmó.
    repository.fail_next_batch_write = True

    async with _client(app) as client:
        first = await client.post("/api/v1/sign-invoice", json=payload)

        # Ninguna fila puede quedar firmada parcialmente.
        assert repository.rows[31]["status"] == "processing"
        assert repository.rows[32]["status"] == "processing"
        assert repository.rows[31]["signature"] is None
        assert repository.rows[32]["signature"] is None
        assert repository.batch_write_failures == 1

        second = await client.post("/api/v1/sign-invoice", json=payload)

    assert first.status_code == 202
    assert set(first.json()["pending_invoice_ids"]) == {31, 32}
    assert second.status_code == 200

    # El reintento reutiliza la misma Idempotency-Key: una sola firma externa.
    assert provider.calls == 2
    assert len(set(provider.keys)) == 1
    assert provider.signatures_created == 1
    assert provider.idempotent_hits == 1

    assert repository.rows[31]["status"] == "signed"
    assert repository.rows[32]["status"] == "signed"
    assert repository.rows[31]["signature"] == "sig-31"
    assert repository.rows[32]["signature"] == "sig-32"


async def test_mark_signed_batch_rolls_back_when_a_lease_is_lost():
    repository = FakeSignatureRepository()
    tokens = {41: "token-41", 42: "token-42"}
    assert await repository.try_claim(41, BATCH_ID, tokens[41], 15) is True
    assert await repository.try_claim(42, BATCH_ID, tokens[42], 15) is True
    repository.rows[42]["lock_token"] = "stolen"

    with pytest.raises(RepositoryLeaseLostError):
        await repository.mark_signed_batch(
            [
                SignedInvoice(41, "sig-41", "DIAN-41"),
                SignedInvoice(42, "sig-42", "DIAN-42"),
            ],
            tokens,
            1,
        )

    assert repository.rows[41]["status"] == "processing"
    assert repository.rows[41]["signature"] is None
    assert repository.rows[42]["status"] == "processing"
