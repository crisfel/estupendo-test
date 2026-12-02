"""Sumidero de contingencia: Redis Stream (best-effort) + JSONL append-only.

El upsert en MySQL y el estado ``contingency`` los escribe el repositorio. Este
módulo solo publica el aviso: si Redis no está disponible se registra el fallo y
se continúa; el worker consulta MySQL y reintenta igualmente.
"""
from __future__ import annotations

import asyncio
import json
import logging
import os
import threading
import time
from datetime import datetime, timezone
from typing import Any

import redis.asyncio as redis

from app.config import Settings
from app.metrics import Metrics

logger = logging.getLogger(__name__)


class ContingencySink:
    def __init__(
        self,
        settings: Settings,
        metrics: Metrics,
        redis_client: Any | None = None,
        redis_enabled: bool = True,
    ) -> None:
        self._settings = settings
        self._metrics = metrics
        self._redis = redis_client
        self._owns_redis = redis_client is None
        self._redis_enabled = redis_enabled or redis_client is not None
        self._next_connect_attempt = 0.0
        self._file_lock = threading.Lock()

    async def start(self) -> None:
        if self._redis is None and self._redis_enabled:
            await self._get_client()

    async def close(self) -> None:
        client, self._redis = self._redis, None
        if client is not None and self._owns_redis:
            try:
                await client.aclose()
            except Exception:  # noqa: BLE001 - el cierre no debe romper el shutdown
                pass

    async def ping(self) -> bool:
        client = await self._get_client()
        if client is None:
            return False
        try:
            await asyncio.wait_for(client.ping(), timeout=1.0)
            return True
        except Exception:  # noqa: BLE001
            await self._drop_client()
            return False

    async def _get_client(self) -> Any | None:
        if not self._redis_enabled:
            return None
        if self._redis is not None:
            return self._redis
        now = time.monotonic()
        if now < self._next_connect_attempt:
            return None
        self._next_connect_attempt = now + 30.0
        client = None
        try:
            client = redis.from_url(
                self._settings.redis_url,
                decode_responses=True,
                socket_connect_timeout=1.0,
                socket_timeout=2.0,
            )
            await asyncio.wait_for(client.ping(), timeout=1.0)
            self._redis = client
            return client
        except Exception:  # noqa: BLE001 - Redis es opcional
            self._metrics.incr("contingency_stream_errors_total")
            if client is not None:
                try:
                    await client.aclose()
                except Exception:  # noqa: BLE001
                    pass
            return None

    async def _drop_client(self) -> None:
        if not self._owns_redis:
            # Un cliente inyectado (tests) no se recrea ni se cierra aquí.
            return
        client, self._redis = self._redis, None
        if client is not None:
            try:
                await client.aclose()
            except Exception:  # noqa: BLE001
                pass

    async def publish(
        self,
        *,
        invoice_id: int,
        batch_id: str,
        payload: dict[str, Any],
        error: str,
        attempts: int,
    ) -> None:
        client = await self._get_client()
        if client is not None:
            try:
                await asyncio.wait_for(
                    client.xadd(
                        self._settings.contingency_stream,
                        {
                            "invoice_id": str(invoice_id),
                            "batch_id": batch_id,
                            "attempts": str(attempts),
                            "error": str(error)[:200],
                        },
                        maxlen=self._settings.contingency_stream_maxlen,
                        approximate=True,
                    ),
                    timeout=1.0,
                )
                self._metrics.incr("contingency_stream_publish_total")
            except Exception:  # noqa: BLE001
                self._metrics.incr("contingency_stream_errors_total")
                await self._drop_client()

        # El payload completo vive en contingency_invoices (MySQL). El JSONL de
        # evidencia no lo duplica: solo identificadores y el error (minimización).
        record = {
            "ts": datetime.now(timezone.utc)
            .isoformat(timespec="milliseconds")
            .replace("+00:00", "Z"),
            "invoice_id": invoice_id,
            "batch_id": batch_id,
            "attempts": attempts,
            "error": str(error),
        }
        try:
            await asyncio.to_thread(self._append_jsonl, record)
            self._metrics.incr("contingency_jsonl_total")
        except Exception:  # noqa: BLE001 - la evidencia no bloquea la petición
            self._metrics.incr("contingency_jsonl_errors_total")
            logger.warning(
                "contingency_jsonl_append_failed",
                extra={"invoice_id": invoice_id, "batch_id": batch_id},
            )

    def _append_jsonl(self, record: dict[str, Any]) -> None:
        path = self._settings.contingency_jsonl_path
        directory = os.path.dirname(path)
        if directory:
            os.makedirs(directory, exist_ok=True)
        line = json.dumps(record, ensure_ascii=False, separators=(",", ":")) + "\n"
        with self._file_lock:
            with open(path, "a", encoding="utf-8") as handle:
                handle.write(line)
                handle.flush()
