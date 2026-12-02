"""Configuración del microservicio, derivada de variables de entorno.

Los valores por defecto coinciden con el entorno Docker descrito en
``app/Docker/docker-compose.root.yml``. Los tests construyen ``Settings``
directamente para no depender del entorno del host.
"""
from __future__ import annotations

import os
from dataclasses import dataclass
from typing import Mapping


def _clean(environ: Mapping[str, str], name: str) -> str | None:
    raw = environ.get(name)
    if raw is None:
        return None
    value = raw.strip()
    return value or None


def _as_str(environ: Mapping[str, str], name: str, default: str) -> str:
    return _clean(environ, name) or default


def _as_int(environ: Mapping[str, str], name: str, default: int) -> int:
    raw = _clean(environ, name)
    if raw is None:
        return default
    try:
        return int(raw)
    except ValueError as exc:
        raise ValueError(f"invalid integer for {name}") from exc


def _as_float(environ: Mapping[str, str], name: str, default: float) -> float:
    raw = _clean(environ, name)
    if raw is None:
        return default
    try:
        return float(raw)
    except ValueError as exc:
        raise ValueError(f"invalid float for {name}") from exc


def _as_bool(environ: Mapping[str, str], name: str, default: bool) -> bool:
    raw = _clean(environ, name)
    if raw is None:
        return default
    value = raw.lower()
    if value in {"1", "true", "yes", "on"}:
        return True
    if value in {"0", "false", "no", "off"}:
        return False
    raise ValueError(f"invalid boolean for {name}")


@dataclass(frozen=True)
class Settings:
    """Parámetros del servicio de firma y del worker de contingencia."""

    version: str = "1.0.0"
    log_level: str = "INFO"

    # MySQL
    database_host: str = "mysql"
    database_port: int = 3306
    database_user: str = "invoices"
    database_password: str = "invoices"
    database_name: str = "invoices"
    database_pool_min_size: int = 1
    database_pool_max_size: int = 20
    database_connect_timeout_seconds: float = 3.0

    # Redis
    redis_url: str = "redis://redis:6379/0"

    # Contingencia
    contingency_stream: str = "invoices:contingency"
    contingency_stream_maxlen: int = 200_000
    contingency_group: str = "contingency-workers"
    contingency_jsonl_path: str = "/data/contingency.jsonl"
    contingency_retry_delay_seconds: float = 10.0

    # Proveedor simulado
    mock_provider_url: str = "http://mock-dian:8000"
    provider_timeout_seconds: float = 2.0
    provider_rate_per_second: float = 18.0
    provider_bucket_capacity: float = 18.0
    provider_max_concurrency: int = 18
    provider_max_attempts: int = 5
    provider_backoff_base_seconds: float = 0.2
    provider_backoff_jitter_ratio: float = 0.5

    # Circuit breaker
    circuit_failure_threshold: int = 10
    circuit_open_seconds: float = 30.0

    # Idempotencia
    lock_seconds: int = 15
    loser_wait_seconds: float = 10.0
    loser_poll_interval_seconds: float = 0.1
    release_stale_locks_on_startup: bool = True

    # Admisión / contrapresión
    admission_max_in_flight: int = 64
    admission_wait_seconds: float = 0.25
    gate_wait_seconds: float = 2.0
    retry_after_seconds: int = 1

    # Worker de contingencia
    fastapi_url: str = "http://fastapi:8000"
    worker_poll_interval_seconds: float = 2.0
    worker_batch_size: int = 10
    worker_concurrency: int = 4
    worker_max_attempts: int = 10
    worker_retry_base_seconds: float = 5.0
    worker_retry_max_seconds: float = 300.0
    worker_api_timeout_seconds: float = 30.0
    worker_stale_processing_seconds: float = 300.0
    worker_recovery_interval_seconds: float = 60.0
    worker_heartbeat_path: str = "/tmp/contingency-worker.heartbeat"

    @classmethod
    def from_env(cls, environ: Mapping[str, str] | None = None) -> "Settings":
        env = os.environ if environ is None else environ
        return cls(
            version=_as_str(env, "SERVICE_VERSION", cls.version),
            log_level=_as_str(env, "LOG_LEVEL", cls.log_level),
            database_host=_as_str(env, "DB_HOST", cls.database_host),
            database_port=_as_int(env, "DB_PORT", cls.database_port),
            database_user=_as_str(env, "DB_USER", cls.database_user),
            database_password=_as_str(env, "DB_PASSWORD", cls.database_password),
            database_name=_as_str(env, "DB_NAME", cls.database_name),
            database_pool_min_size=_as_int(env, "DB_POOL_MIN_SIZE", cls.database_pool_min_size),
            database_pool_max_size=_as_int(env, "DB_POOL_MAX_SIZE", cls.database_pool_max_size),
            database_connect_timeout_seconds=_as_float(
                env, "DB_CONNECT_TIMEOUT_SECONDS", cls.database_connect_timeout_seconds
            ),
            redis_url=_as_str(env, "REDIS_URL", cls.redis_url),
            contingency_stream=_as_str(env, "CONTINGENCY_STREAM", cls.contingency_stream),
            contingency_stream_maxlen=_as_int(
                env, "CONTINGENCY_STREAM_MAXLEN", cls.contingency_stream_maxlen
            ),
            contingency_group=_as_str(env, "CONTINGENCY_GROUP", cls.contingency_group),
            contingency_jsonl_path=_as_str(
                env, "CONTINGENCY_JSONL_PATH", cls.contingency_jsonl_path
            ),
            contingency_retry_delay_seconds=_as_float(
                env, "CONTINGENCY_RETRY_DELAY_SECONDS", cls.contingency_retry_delay_seconds
            ),
            mock_provider_url=_as_str(env, "MOCK_PROVIDER_URL", cls.mock_provider_url),
            provider_timeout_seconds=_as_float(
                env, "PROVIDER_TIMEOUT_SECONDS", cls.provider_timeout_seconds
            ),
            provider_rate_per_second=_as_float(
                env, "PROVIDER_RATE_PER_SECOND", cls.provider_rate_per_second
            ),
            provider_bucket_capacity=_as_float(
                env, "PROVIDER_BUCKET_CAPACITY", cls.provider_bucket_capacity
            ),
            provider_max_concurrency=_as_int(
                env, "PROVIDER_MAX_CONCURRENCY", cls.provider_max_concurrency
            ),
            provider_max_attempts=_as_int(env, "PROVIDER_MAX_ATTEMPTS", cls.provider_max_attempts),
            provider_backoff_base_seconds=_as_float(
                env, "PROVIDER_BACKOFF_BASE_SECONDS", cls.provider_backoff_base_seconds
            ),
            provider_backoff_jitter_ratio=_as_float(
                env, "PROVIDER_BACKOFF_JITTER_RATIO", cls.provider_backoff_jitter_ratio
            ),
            circuit_failure_threshold=_as_int(
                env, "CIRCUIT_FAILURE_THRESHOLD", cls.circuit_failure_threshold
            ),
            circuit_open_seconds=_as_float(env, "CIRCUIT_OPEN_SECONDS", cls.circuit_open_seconds),
            lock_seconds=_as_int(env, "SIGNATURE_LOCK_SECONDS", cls.lock_seconds),
            loser_wait_seconds=_as_float(env, "LOSER_WAIT_SECONDS", cls.loser_wait_seconds),
            loser_poll_interval_seconds=_as_float(
                env, "LOSER_POLL_INTERVAL_SECONDS", cls.loser_poll_interval_seconds
            ),
            release_stale_locks_on_startup=_as_bool(
                env, "RELEASE_STALE_LOCKS_ON_STARTUP", cls.release_stale_locks_on_startup
            ),
            admission_max_in_flight=_as_int(
                env, "ADMISSION_MAX_IN_FLIGHT", cls.admission_max_in_flight
            ),
            admission_wait_seconds=_as_float(
                env, "ADMISSION_WAIT_SECONDS", cls.admission_wait_seconds
            ),
            gate_wait_seconds=_as_float(env, "GATE_WAIT_SECONDS", cls.gate_wait_seconds),
            retry_after_seconds=_as_int(env, "RETRY_AFTER_SECONDS", cls.retry_after_seconds),
            fastapi_url=_as_str(env, "FASTAPI_URL", cls.fastapi_url),
            worker_poll_interval_seconds=_as_float(
                env, "WORKER_POLL_INTERVAL_SECONDS", cls.worker_poll_interval_seconds
            ),
            worker_batch_size=_as_int(env, "WORKER_BATCH_SIZE", cls.worker_batch_size),
            worker_concurrency=_as_int(env, "WORKER_CONCURRENCY", cls.worker_concurrency),
            worker_max_attempts=_as_int(env, "WORKER_MAX_ATTEMPTS", cls.worker_max_attempts),
            worker_retry_base_seconds=_as_float(
                env, "WORKER_RETRY_BASE_SECONDS", cls.worker_retry_base_seconds
            ),
            worker_retry_max_seconds=_as_float(
                env, "WORKER_RETRY_MAX_SECONDS", cls.worker_retry_max_seconds
            ),
            worker_api_timeout_seconds=_as_float(
                env, "WORKER_API_TIMEOUT_SECONDS", cls.worker_api_timeout_seconds
            ),
            worker_stale_processing_seconds=_as_float(
                env, "WORKER_STALE_PROCESSING_SECONDS", cls.worker_stale_processing_seconds
            ),
            worker_recovery_interval_seconds=_as_float(
                env,
                "WORKER_RECOVERY_INTERVAL_SECONDS",
                cls.worker_recovery_interval_seconds,
            ),
            worker_heartbeat_path=_as_str(
                env, "WORKER_HEARTBEAT_PATH", cls.worker_heartbeat_path
            ),
        )


@dataclass(frozen=True)
class MockSettings:
    """Parámetros del proveedor simulado (DIAN mock)."""

    latency_min_seconds: float = 0.3
    latency_max_seconds: float = 0.8
    failure_503_probability: float = 0.25
    corrupt_probability: float = 0.025
    timeout_probability: float = 0.025
    timeout_sleep_seconds: float = 5.0
    rate_limit_requests: int = 20
    rate_limit_window_seconds: float = 1.0
    cache_ttl_seconds: float = 3600.0
    cache_max_entries: int = 200_000
    seed: int | None = None

    @classmethod
    def from_env(cls, environ: Mapping[str, str] | None = None) -> "MockSettings":
        env = os.environ if environ is None else environ
        seed_raw = _clean(env, "MOCK_SEED")
        seed = int(seed_raw) if seed_raw is not None else cls.seed
        return cls(
            latency_min_seconds=_as_float(
                env, "MOCK_LATENCY_MIN_SECONDS", cls.latency_min_seconds
            ),
            latency_max_seconds=_as_float(
                env, "MOCK_LATENCY_MAX_SECONDS", cls.latency_max_seconds
            ),
            failure_503_probability=_as_float(
                env, "MOCK_FAILURE_503_PROBABILITY", cls.failure_503_probability
            ),
            corrupt_probability=_as_float(
                env, "MOCK_CORRUPT_PROBABILITY", cls.corrupt_probability
            ),
            timeout_probability=_as_float(
                env, "MOCK_TIMEOUT_PROBABILITY", cls.timeout_probability
            ),
            timeout_sleep_seconds=_as_float(
                env, "MOCK_TIMEOUT_SLEEP_SECONDS", cls.timeout_sleep_seconds
            ),
            rate_limit_requests=_as_int(
                env, "MOCK_RATE_LIMIT_REQUESTS", cls.rate_limit_requests
            ),
            rate_limit_window_seconds=_as_float(
                env, "MOCK_RATE_LIMIT_WINDOW_SECONDS", cls.rate_limit_window_seconds
            ),
            cache_ttl_seconds=_as_float(env, "MOCK_CACHE_TTL_SECONDS", cls.cache_ttl_seconds),
            cache_max_entries=_as_int(env, "MOCK_CACHE_MAX_ENTRIES", cls.cache_max_entries),
            seed=seed,
        )
