"""Fixtures compartidas por los tests unitarios.

No requieren MySQL ni Redis: los dobles de ``tests/fakes.py`` implementan los
contratos del repositorio y del proveedor en memoria.
"""
from __future__ import annotations

import pytest

from app.config import Settings


@pytest.fixture
def settings_factory(tmp_path):
    def _make(**overrides) -> Settings:
        values = dict(
            database_host="127.0.0.1",
            provider_backoff_base_seconds=0.0,
            loser_wait_seconds=1.0,
            loser_poll_interval_seconds=0.01,
            admission_wait_seconds=0.5,
            admission_max_in_flight=64,
            gate_wait_seconds=1.0,
            circuit_failure_threshold=10,
            circuit_open_seconds=30.0,
            lock_seconds=15,
            release_stale_locks_on_startup=False,
            contingency_jsonl_path=str(tmp_path / "contingency.jsonl"),
            contingency_retry_delay_seconds=0.0,
            worker_poll_interval_seconds=0.01,
            worker_batch_size=10,
            worker_concurrency=2,
            worker_max_attempts=10,
            worker_retry_base_seconds=0.0,
            worker_retry_max_seconds=300.0,
            worker_stale_processing_seconds=300.0,
            worker_recovery_interval_seconds=60.0,
            worker_heartbeat_path=str(tmp_path / "worker.heartbeat"),
            retry_after_seconds=1,
        )
        values.update(overrides)
        return Settings(**values)

    return _make
