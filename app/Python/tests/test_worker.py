"""Worker de contingencia: éxito, reintentos, 202 y estados finales."""
from __future__ import annotations

import time

from app.contingency_worker import ContingencyWorker, WorkerApiUnavailable
from tests.fakes import BATCH_ID, FakeSignatureRepository, FakeWorkerApi


def _signed(_call_index: int, invoice):
    return 200, {
        "batch_id": BATCH_ID,
        "results": [
            {
                "invoice_id": invoice.invoice_id,
                "status": "signed",
                "signature": "sig-worker",
                "provider_reference": "DIAN-W",
                "attempts": 1,
            }
        ],
        "provider_calls": 1,
        "circuit_state": "closed",
    }


async def test_success_marks_contingency_done_and_signature_signed(settings_factory):
    repository = FakeSignatureRepository()
    await repository.seed_contingency(10)
    api = FakeWorkerApi(_signed)
    worker = ContingencyWorker(settings_factory(), repository, api)

    processed = await worker.poll_once()

    assert processed == 1
    assert repository.contingencies[10]["status"] == "done"
    assert repository.rows[10]["status"] == "signed"
    assert repository.rows[10]["signature"] == "sig-worker"
    assert repository.rows[10]["provider_reference"] == "DIAN-W"
    assert api.calls == [(BATCH_ID, 10)]


async def test_fails_after_ten_attempts(settings_factory):
    repository = FakeSignatureRepository()
    await repository.seed_contingency(10)
    api = FakeWorkerApi(lambda call, invoice: (503, None))
    worker = ContingencyWorker(
        settings_factory(worker_retry_base_seconds=0.0), repository, api
    )

    for _ in range(9):
        assert await worker.poll_once() == 1
        assert repository.contingencies[10]["status"] == "pending"

    assert await worker.poll_once() == 1
    assert repository.contingencies[10]["status"] == "failed"
    assert repository.contingencies[10]["attempts"] == 10
    assert repository.rows[10]["status"] == "failed"
    assert len(api.calls) == 10


async def test_api_down_keeps_pending_with_backoff(settings_factory):
    repository = FakeSignatureRepository()
    await repository.seed_contingency(10)

    def unavailable(_call_index: int, _invoice):
        raise WorkerApiUnavailable("connection refused")

    api = FakeWorkerApi(unavailable)
    worker = ContingencyWorker(
        settings_factory(worker_retry_base_seconds=1.0), repository, api
    )

    assert await worker.poll_once() == 1

    contingency = repository.contingencies[10]
    assert contingency["status"] == "pending"
    assert contingency["attempts"] == 1
    assert contingency["next_attempt_at"] > time.monotonic()
    assert "fastapi_unavailable" in contingency["last_error"]


async def test_202_does_not_increment_attempts(settings_factory):
    repository = FakeSignatureRepository()
    await repository.seed_contingency(10)
    api = FakeWorkerApi(lambda call, invoice: (202, {"status": "pending"}))
    worker = ContingencyWorker(settings_factory(), repository, api)

    assert await worker.poll_once() == 1

    contingency = repository.contingencies[10]
    assert contingency["status"] == "pending"
    assert contingency["attempts"] == 0
    assert contingency["next_attempt_at"] > time.monotonic()


async def test_validation_error_marks_failed_immediately(settings_factory):
    repository = FakeSignatureRepository()
    await repository.seed_contingency(10)
    api = FakeWorkerApi(lambda call, invoice: (422, {"detail": "invalid"}))
    worker = ContingencyWorker(settings_factory(), repository, api)

    assert await worker.poll_once() == 1

    assert repository.contingencies[10]["status"] == "failed"
    assert len(api.calls) == 1


async def test_invalid_payload_marks_failed(settings_factory):
    repository = FakeSignatureRepository()
    await repository.seed_contingency(10)
    repository.contingencies[10]["payload_json"] = "{}"
    api = FakeWorkerApi(_signed)
    worker = ContingencyWorker(settings_factory(), repository, api)

    assert await worker.poll_once() == 1

    assert repository.contingencies[10]["status"] == "failed"
    assert api.calls == []


async def test_poll_once_returns_zero_without_work(settings_factory):
    repository = FakeSignatureRepository()
    api = FakeWorkerApi(_signed)
    worker = ContingencyWorker(settings_factory(), repository, api)
    assert await worker.poll_once() == 0


async def test_poll_once_returns_row_to_pending_when_processing_raises(
    settings_factory,
):
    repository = FakeSignatureRepository()
    await repository.seed_contingency(10)
    repository.fail_next_contingency_done = True
    api = FakeWorkerApi(_signed)
    worker = ContingencyWorker(settings_factory(), repository, api)

    assert await worker.poll_once() == 1

    contingency = repository.contingencies[10]
    assert contingency["status"] == "pending"
    assert contingency["next_attempt_at"] > time.monotonic()
    assert "worker_error" in contingency["last_error"]


async def test_poll_once_leaves_row_for_periodic_reset_when_release_fails(
    settings_factory,
):
    repository = FakeSignatureRepository()
    await repository.seed_contingency(10)
    repository.fail_next_contingency_done = True
    repository.fail_contingency_reschedule = True
    api = FakeWorkerApi(_signed)
    worker = ContingencyWorker(settings_factory(), repository, api)

    assert await worker.poll_once() == 1
    assert repository.contingencies[10]["status"] == "processing"

    repository.fail_contingency_reschedule = False
    assert await worker.recover_stale_once() == 1
    assert repository.contingencies[10]["status"] == "pending"
