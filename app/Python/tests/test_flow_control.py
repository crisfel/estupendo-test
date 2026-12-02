"""Control de flujo: reintentos, timeouts, JSON corrupto, circuit breaker y 429."""
from __future__ import annotations

import pytest
from httpx import ASGITransport, AsyncClient

from app.circuit_breaker import CircuitBreaker
from app.rate_limiter import ProviderGate, SaturationError
from tests.fakes import (
    BATCH_ID,
    FakeProviderClient,
    FakeSignatureRepository,
    build_app,
    corrupt_error,
    http_error,
    invoice_payload,
    signed_payload,
    timeout_error,
)


def _client(app) -> AsyncClient:
    return AsyncClient(transport=ASGITransport(app=app), base_url="http://test")


def _payload(invoice_id: int) -> dict:
    return {
        "batch_id": BATCH_ID,
        "invoices": [invoice_payload(invoice_id)],
    }


async def test_timeout_and_corrupt_json_are_retried(settings_factory):
    def handler(call_index, invoices):
        if call_index == 1:
            return timeout_error()
        if call_index == 2:
            return corrupt_error()
        return signed_payload(invoices)

    provider = FakeProviderClient(handler=handler)
    app = build_app(settings_factory(), provider=provider)

    async with _client(app) as client:
        response = await client.post(
            "/api/v1/sign-invoice", json=_payload(1)
        )

    assert response.status_code == 200
    assert response.json()["results"][0]["status"] == "signed"
    assert response.json()["results"][0]["attempts"] == 3
    assert provider.calls == 3
    assert app.state.metrics.get("provider_timeout_total") == 1
    assert app.state.metrics.get("provider_corrupt_total") == 1


async def test_circuit_opens_and_half_open_probe_closes_it(settings_factory):
    now = [0.0]
    circuit = CircuitBreaker(
        failure_threshold=10, open_seconds=30.0, clock=lambda: now[0]
    )
    provider = FakeProviderClient(handler=lambda call, invoices: http_error(503))
    repository = FakeSignatureRepository()
    app = build_app(
        settings_factory(),
        repository=repository,
        provider=provider,
        circuit=circuit,
    )

    async with _client(app) as client:
        first = await client.post("/api/v1/sign-invoice", json=_payload(1))
        assert first.status_code == 200
        assert first.json()["results"][0]["status"] == "contingency"
        assert provider.calls == 5

        second = await client.post("/api/v1/sign-invoice", json=_payload(2))
        assert second.status_code == 200
        assert second.json()["results"][0]["status"] == "contingency"
        assert provider.calls == 10
        assert circuit.state == "open"

        third = await client.post("/api/v1/sign-invoice", json=_payload(3))
        assert third.status_code == 503
        assert third.headers["retry-after"] == "30"
        assert provider.calls == 10

        now[0] = 31.0
        provider.set_handler(lambda call, invoices: signed_payload(invoices))
        fourth = await client.post("/api/v1/sign-invoice", json=_payload(4))

    assert fourth.status_code == 200
    assert fourth.json()["results"][0]["status"] == "signed"
    assert fourth.json()["circuit_state"] == "closed"
    assert circuit.state == "closed"
    assert provider.calls == 11


async def test_provider_429_does_not_count_for_the_circuit(settings_factory):
    circuit = CircuitBreaker(
        failure_threshold=10, open_seconds=30.0, clock=lambda: 0.0
    )
    provider = FakeProviderClient(handler=lambda call, invoices: http_error(429))
    app = build_app(settings_factory(), provider=provider, circuit=circuit)

    async with _client(app) as client:
        for invoice_id in (1, 2, 3):
            response = await client.post(
                "/api/v1/sign-invoice", json=_payload(invoice_id)
            )
            assert response.status_code == 200
            assert response.json()["results"][0]["status"] == "contingency"

    assert provider.calls == 15
    assert circuit.state == "closed"
    assert circuit.snapshot()["consecutive_failures"] == 0
    assert app.state.metrics.get("provider_http_429_total") == 15


async def test_permanent_provider_error_marks_failed_without_contingency(
    settings_factory,
):
    provider = FakeProviderClient(handler=lambda call, invoices: http_error(400))
    repository = FakeSignatureRepository()
    app = build_app(
        settings_factory(), repository=repository, provider=provider
    )

    async with _client(app) as client:
        response = await client.post("/api/v1/sign-invoice", json=_payload(5))

    assert response.status_code == 200
    result = response.json()["results"][0]
    assert result["status"] == "failed"
    assert result["attempts"] == 1
    assert provider.calls == 1
    assert repository.rows[5]["status"] == "failed"
    assert repository.contingencies == {}
    assert app.state.metrics.get("failed_total") == 1


async def test_admission_saturation_returns_429_with_retry_after(settings_factory):
    settings = settings_factory(
        admission_max_in_flight=1, admission_wait_seconds=0.01
    )
    app = build_app(settings)
    service = app.state.service
    await service.admission.acquire()
    try:
        async with _client(app) as client:
            response = await client.post(
                "/api/v1/sign-invoice", json=_payload(1)
            )
    finally:
        service.admission.release()

    assert response.status_code == 429
    assert response.headers["retry-after"] == "1"
    assert response.json()["detail"] == "queue_saturated"


async def test_provider_gate_saturation():
    gate = ProviderGate(
        rate=1.0, capacity=1.0, max_concurrency=1, wait_seconds=0.02
    )
    await gate.acquire()
    try:
        with pytest.raises(SaturationError):
            await gate.acquire()
    finally:
        gate.release()
