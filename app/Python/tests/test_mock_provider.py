"""Comportamiento del proveedor simulado."""
from __future__ import annotations

import time

import pytest
from httpx import ASGITransport, AsyncClient

from app.config import MockSettings
from app.mock_provider import create_mock_app
from tests.fakes import BATCH_ID, invoice_payload, sign_request


def _mock_app(**overrides):
    values = dict(
        latency_min_seconds=0.0,
        latency_max_seconds=0.0,
        failure_503_probability=0.0,
        corrupt_probability=0.0,
        timeout_probability=0.0,
        timeout_sleep_seconds=0.01,
        rate_limit_requests=20,
        rate_limit_window_seconds=1.0,
        seed=7,
    )
    values.update(overrides)
    return create_mock_app(MockSettings(**values))


def _client(app) -> AsyncClient:
    return AsyncClient(transport=ASGITransport(app=app), base_url="http://test")


async def test_requires_idempotency_key():
    app = _mock_app()
    async with _client(app) as client:
        response = await client.post(
            "/mock-dian/sign", json=sign_request((1,))
        )
    assert response.status_code == 400


async def test_caches_response_by_idempotency_key():
    app = _mock_app()
    headers = {"Idempotency-Key": "k-1"}
    async with _client(app) as client:
        first = await client.post(
            "/mock-dian/sign", json=sign_request((1,)), headers=headers
        )
        second = await client.post(
            "/mock-dian/sign", json=sign_request((1,)), headers=headers
        )
        metrics = (await client.get("/metrics")).json()

    assert first.status_code == 200
    assert second.status_code == 200
    assert (
        first.json()["results"][0]["signature"]
        == second.json()["results"][0]["signature"]
    )
    assert (
        first.json()["results"][0]["provider_reference"]
        == second.json()["results"][0]["provider_reference"]
    )
    assert metrics["requests"] == 2
    assert metrics["unique_keys"] == 1
    assert metrics["idempotent_hits"] == 1
    assert metrics["signed_invoices"] == 1


async def test_rate_limit_after_twenty_requests_in_one_second():
    app = _mock_app()
    async with _client(app) as client:
        responses = [
            await client.post(
                "/mock-dian/sign",
                json=sign_request((1,)),
                headers={"Idempotency-Key": f"k-{index}"},
            )
            for index in range(21)
        ]
        metrics = (await client.get("/metrics")).json()

    assert all(response.status_code == 200 for response in responses[:20])
    assert responses[20].status_code == 429
    assert responses[20].headers["retry-after"] == "1"
    assert metrics["status_429"] == 1


async def test_forced_503():
    app = _mock_app(failure_503_probability=1.0)
    async with _client(app) as client:
        response = await client.post(
            "/mock-dian/sign",
            json=sign_request((1,)),
            headers={"Idempotency-Key": "k-503"},
        )
        metrics = (await client.get("/metrics")).json()
    assert response.status_code == 503
    assert metrics["status_503"] == 1


async def test_corrupt_json_response():
    app = _mock_app(corrupt_probability=1.0)
    async with _client(app) as client:
        response = await client.post(
            "/mock-dian/sign",
            json=sign_request((1,)),
            headers={"Idempotency-Key": "k-corrupt"},
        )
        metrics = (await client.get("/metrics")).json()
    assert response.status_code == 200
    with pytest.raises(ValueError):
        response.json()
    assert metrics["corrupt"] == 1


async def test_timeout_sleeps_and_then_caches():
    app = _mock_app(
        timeout_probability=1.0, timeout_sleep_seconds=0.05
    )
    headers = {"Idempotency-Key": "k-timeout"}
    async with _client(app) as client:
        started = time.monotonic()
        first = await client.post(
            "/mock-dian/sign", json=sign_request((1,)), headers=headers
        )
        first_elapsed = time.monotonic() - started
        second = await client.post(
            "/mock-dian/sign", json=sign_request((1,)), headers=headers
        )
        metrics = (await client.get("/metrics")).json()

    assert first.status_code == 200
    assert second.status_code == 200
    assert first_elapsed >= 0.05
    assert (
        first.json()["results"][0]["signature"]
        == second.json()["results"][0]["signature"]
    )
    assert metrics["timeouts"] == 1


async def test_rejects_more_than_100_invoices():
    app = _mock_app()
    payload = {
        "batch_id": BATCH_ID,
        "invoices": [invoice_payload(i) for i in range(1, 102)],
    }
    async with _client(app) as client:
        response = await client.post(
            "/mock-dian/sign",
            json=payload,
            headers={"Idempotency-Key": "k-101"},
        )
    assert response.status_code == 422


async def test_health_endpoint():
    app = _mock_app()
    async with _client(app) as client:
        response = await client.get("/health")
    assert response.status_code == 200
    assert response.json() == {"status": "ok"}
