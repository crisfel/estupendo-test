"""Contingencia: upsert, JSONL, Redis best-effort y recuperación posterior."""
from __future__ import annotations

import json

from httpx import ASGITransport, AsyncClient

from app.contingency import ContingencySink
from app.metrics import Metrics
from tests.fakes import (
    BATCH_ID,
    FakeProviderClient,
    FakeRedis,
    FakeSignatureRepository,
    build_app,
    http_error,
    sign_request,
    signed_payload,
)


def _client(app) -> AsyncClient:
    return AsyncClient(transport=ASGITransport(app=app), base_url="http://test")


async def test_exhausted_retries_persist_contingency_and_jsonl(
    settings_factory, tmp_path
):
    jsonl_path = tmp_path / "contingency.jsonl"
    settings = settings_factory(contingency_jsonl_path=str(jsonl_path))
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

    async with _client(app) as client:
        response = await client.post(
            "/api/v1/sign-invoice", json=sign_request((11,))
        )

    assert response.status_code == 200
    result = response.json()["results"][0]
    assert result["status"] == "contingency"
    assert result["attempts"] == 5
    assert result["signature"] is None
    assert provider.calls == 5
    assert repository.rows[11]["status"] == "contingency"
    assert repository.contingencies[11]["status"] == "pending"
    assert (
        json.loads(repository.contingencies[11]["payload_json"])["invoice_id"] == 11
    )

    lines = jsonl_path.read_text(encoding="utf-8").strip().splitlines()
    assert len(lines) == 1
    record = json.loads(lines[0])
    assert record["invoice_id"] == 11
    assert record["batch_id"] == BATCH_ID
    assert record["attempts"] == 5

    assert metrics.get("contingency_total") == 1
    assert metrics.get("contingency_jsonl_total") == 1


async def test_redis_failure_is_tolerated(settings_factory):
    settings = settings_factory()
    metrics = Metrics()
    repository = FakeSignatureRepository()
    provider = FakeProviderClient(handler=lambda call, invoices: http_error(503))
    sink = ContingencySink(
        settings, metrics, redis_client=FakeRedis(fail=True)
    )
    app = build_app(
        settings,
        repository=repository,
        provider=provider,
        metrics=metrics,
        sink=sink,
    )

    async with _client(app) as client:
        response = await client.post(
            "/api/v1/sign-invoice", json=sign_request((12,))
        )

    assert response.status_code == 200
    assert response.json()["results"][0]["status"] == "contingency"
    assert metrics.get("contingency_stream_errors_total") >= 1
    assert metrics.get("contingency_jsonl_total") == 1


async def test_jsonl_failure_is_tolerated(settings_factory, tmp_path):
    directory = tmp_path / "jsonl_dir"
    directory.mkdir()
    settings = settings_factory(contingency_jsonl_path=str(directory))
    metrics = Metrics()
    provider = FakeProviderClient(handler=lambda call, invoices: http_error(503))
    sink = ContingencySink(settings, metrics, redis_enabled=False)
    app = build_app(
        settings,
        provider=provider,
        metrics=metrics,
        sink=sink,
    )

    async with _client(app) as client:
        response = await client.post(
            "/api/v1/sign-invoice", json=sign_request((13,))
        )

    assert response.status_code == 200
    assert response.json()["results"][0]["status"] == "contingency"
    assert metrics.get("contingency_jsonl_errors_total") == 1


async def test_contingency_invoice_can_be_retried_until_signed(settings_factory):
    def handler(call_index, invoices):
        if call_index <= 5:
            return http_error(503)
        return signed_payload(invoices)

    repository = FakeSignatureRepository()
    provider = FakeProviderClient(handler=handler)
    app = build_app(
        settings_factory(), repository=repository, provider=provider
    )

    async with _client(app) as client:
        first = await client.post(
            "/api/v1/sign-invoice", json=sign_request((9,))
        )
        second = await client.post(
            "/api/v1/sign-invoice", json=sign_request((9,))
        )

    assert first.json()["results"][0]["status"] == "contingency"
    assert second.json()["results"][0]["status"] == "signed"
    assert provider.calls == 6
    assert provider.keys[0] == provider.keys[5]
    assert repository.rows[9]["status"] == "signed"
    assert repository.contingencies[9]["status"] == "pending"
