"""Endpoints de salud y métricas del servicio."""
from __future__ import annotations

from httpx import ASGITransport, AsyncClient

from tests.fakes import build_app, sign_request


def _client(app) -> AsyncClient:
    return AsyncClient(transport=ASGITransport(app=app), base_url="http://test")


async def test_health_reports_database_and_circuit(settings_factory):
    app = build_app(settings_factory())
    async with _client(app) as client:
        response = await client.get("/health")

    assert response.status_code == 200
    body = response.json()
    assert body["status"] == "ok"
    assert body["database"] == "ok"
    assert body["circuit_state"] == "closed"
    assert body["version"] == "1.0.0"


async def test_metrics_expose_real_counters(settings_factory):
    app = build_app(settings_factory())
    async with _client(app) as client:
        await client.post("/api/v1/sign-invoice", json=sign_request((1,)))
        response = await client.get("/metrics")

    assert response.status_code == 200
    body = response.json()
    counters = body["counters"]
    assert counters["sign_requests_total"] == 1
    assert counters["invoices_received_total"] == 1
    assert counters["provider_calls_total"] == 1
    assert counters["signed_total"] == 1
    assert counters.get("contingency_total", 0) == 0
    assert counters["response_200_total"] >= 1
    assert body["circuit_state"] == "closed"
    assert body["circuit_consecutive_failures"] == 0
    assert body["uptime_seconds"] >= 0
