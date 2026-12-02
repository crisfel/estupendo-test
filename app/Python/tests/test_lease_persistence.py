"""REV-FAST-002: un lease perdido al persistir contingencia/failed no se finge.

Si el estado de firma ya no es nuestro, no se publica contingencia/JSONL ni se
devuelve un resultado terminal: la factura queda pendiente y se responde 202.
"""
from __future__ import annotations

import json

from httpx import ASGITransport, AsyncClient

from app.contingency import ContingencySink
from app.metrics import Metrics
from tests.fakes import (
    FakeProviderClient,
    FakeSignatureRepository,
    build_app,
    http_error,
    sign_request,
    signed_payload,
)


def _client(app) -> AsyncClient:
    return AsyncClient(transport=ASGITransport(app=app), base_url="http://test")


async def test_contingency_lease_lost_returns_202_without_sink(
    settings_factory, tmp_path
):
    jsonl_path = tmp_path / "contingency.jsonl"
    settings = settings_factory(
        contingency_jsonl_path=str(jsonl_path), loser_wait_seconds=0.05
    )
    metrics = Metrics()
    repository = FakeSignatureRepository()
    provider = FakeProviderClient(handler=lambda call, invoices: http_error(503))
    sink = ContingencySink(settings, metrics, redis_enabled=False)
    app = build_app(
        settings,
        repository=repository,
        provider=provider,
        metrics=metrics,
        sink=sink,
    )
    repository.fail_next_contingency_write = True

    async with _client(app) as client:
        first = await client.post(
            "/api/v1/sign-invoice", json=sign_request((61,))
        )

        # El upsert se revirtió: ni fila de contingencia ni JSONL.
        assert repository.rows[61]["status"] == "processing"
        assert repository.rows[61]["signature"] is None
        assert repository.contingencies == {}
        assert not jsonl_path.exists()

        provider.set_handler(lambda call, invoices: signed_payload(invoices))
        second = await client.post(
            "/api/v1/sign-invoice", json=sign_request((61,))
        )

    assert first.status_code == 202
    assert first.json()["pending_invoice_ids"] == [61]
    assert first.json()["results"] == []
    assert second.status_code == 200
    assert second.json()["results"][0]["status"] == "signed"
    assert repository.rows[61]["status"] == "signed"


async def test_failed_lease_lost_returns_202_without_terminal_result(
    settings_factory,
):
    settings = settings_factory(loser_wait_seconds=0.05)
    repository = FakeSignatureRepository()
    provider = FakeProviderClient(handler=lambda call, invoices: http_error(400))
    app = build_app(settings, repository=repository, provider=provider)
    repository.fail_next_failed_write = True

    async with _client(app) as client:
        first = await client.post(
            "/api/v1/sign-invoice", json=sign_request((62,))
        )
        assert repository.rows[62]["status"] == "processing"
        provider.set_handler(lambda call, invoices: signed_payload(invoices))
        second = await client.post(
            "/api/v1/sign-invoice", json=sign_request((62,))
        )

    assert first.status_code == 202
    assert first.json()["results"] == []
    assert first.json()["pending_invoice_ids"] == [62]
    assert second.status_code == 200
    assert second.json()["results"][0]["status"] == "signed"


async def test_batch_continues_after_one_contingency_lease_is_lost(
    settings_factory, tmp_path
):
    jsonl_path = tmp_path / "contingency.jsonl"
    settings = settings_factory(
        contingency_jsonl_path=str(jsonl_path), loser_wait_seconds=0.05
    )
    metrics = Metrics()
    repository = FakeSignatureRepository()
    provider = FakeProviderClient(handler=lambda call, invoices: http_error(503))
    sink = ContingencySink(settings, metrics, redis_enabled=False)
    app = build_app(
        settings,
        repository=repository,
        provider=provider,
        metrics=metrics,
        sink=sink,
    )
    repository.fail_next_contingency_write = True

    async with _client(app) as client:
        response = await client.post(
            "/api/v1/sign-invoice", json=sign_request((63, 64))
        )

    assert response.status_code == 202
    assert response.json()["pending_invoice_ids"] == [63]
    assert [item["invoice_id"] for item in response.json()["results"]] == [64]
    assert response.json()["results"][0]["status"] == "contingency"
    assert set(repository.contingencies) == {64}
    assert repository.rows[63]["status"] == "processing"
    assert repository.rows[64]["status"] == "contingency"

    lines = jsonl_path.read_text(encoding="utf-8").strip().splitlines()
    assert len(lines) == 1
    assert json.loads(lines[0])["invoice_id"] == 64
