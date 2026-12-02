"""Validación del contrato HTTP: 200/400/422 y campos exactos."""
from __future__ import annotations

from httpx import ASGITransport, AsyncClient

from tests.fakes import BATCH_ID, build_app, invoice_payload, sign_request


def _client(app) -> AsyncClient:
    return AsyncClient(transport=ASGITransport(app=app), base_url="http://test")


async def test_accepts_contract_payload(settings_factory):
    app = build_app(settings_factory())
    async with _client(app) as client:
        response = await client.post(
            "/api/v1/sign-invoice",
            json=sign_request((1,)),
            headers={"X-Correlation-Id": "corr-1", "Accept": "application/json"},
        )

    assert response.status_code == 200
    body = response.json()
    assert body["batch_id"] == BATCH_ID
    assert body["provider_calls"] == 1
    assert body["circuit_state"] == "closed"
    assert body["results"] == [
        {
            "invoice_id": 1,
            "status": "signed",
            "signature": "sig-1",
            "provider_reference": "DIAN-1",
            "attempts": 1,
        }
    ]
    assert response.headers["x-correlation-id"] == "corr-1"


async def test_rejects_more_than_100_invoices(settings_factory):
    app = build_app(settings_factory())
    payload = {
        "batch_id": BATCH_ID,
        "invoices": [invoice_payload(invoice_id) for invoice_id in range(1, 102)],
    }
    async with _client(app) as client:
        response = await client.post("/api/v1/sign-invoice", json=payload)
    assert response.status_code == 422


async def test_rejects_empty_invoice_list(settings_factory):
    app = build_app(settings_factory())
    async with _client(app) as client:
        response = await client.post(
            "/api/v1/sign-invoice", json={"batch_id": BATCH_ID, "invoices": []}
        )
    assert response.status_code == 422


async def test_rejects_duplicate_invoice_ids(settings_factory):
    app = build_app(settings_factory())
    payload = {
        "batch_id": BATCH_ID,
        "invoices": [invoice_payload(1), invoice_payload(1)],
    }
    async with _client(app) as client:
        response = await client.post("/api/v1/sign-invoice", json=payload)
    assert response.status_code == 422


async def test_rejects_missing_field(settings_factory):
    app = build_app(settings_factory())
    invoice = invoice_payload(1)
    invoice.pop("amount")
    async with _client(app) as client:
        response = await client.post(
            "/api/v1/sign-invoice",
            json={"batch_id": BATCH_ID, "invoices": [invoice]},
        )
    assert response.status_code == 422


async def test_rejects_invalid_amount(settings_factory):
    app = build_app(settings_factory())
    async with _client(app) as client:
        response = await client.post(
            "/api/v1/sign-invoice",
            json={
                "batch_id": BATCH_ID,
                "invoices": [invoice_payload(1, amount="15.0")],
            },
        )
    assert response.status_code == 422


async def test_rejects_invalid_batch_id(settings_factory):
    app = build_app(settings_factory())
    async with _client(app) as client:
        response = await client.post(
            "/api/v1/sign-invoice",
            json={"batch_id": "not-a-uuid", "invoices": [invoice_payload(1)]},
        )
    assert response.status_code == 422


async def test_rejects_unknown_invoice_fields(settings_factory):
    app = build_app(settings_factory())
    async with _client(app) as client:
        response = await client.post(
            "/api/v1/sign-invoice",
            json={
                "batch_id": BATCH_ID,
                "invoices": [invoice_payload(1, unexpected="x")],
            },
        )
    assert response.status_code == 422


async def test_malformed_json_returns_400(settings_factory):
    app = build_app(settings_factory())
    async with _client(app) as client:
        response = await client.post(
            "/api/v1/sign-invoice",
            content=b'{"batch_id":',
            headers={"Content-Type": "application/json"},
        )
    assert response.status_code == 400
