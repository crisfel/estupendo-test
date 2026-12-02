"""Worker de contingencia.

Fuente de verdad: MySQL ``contingency_invoices``. El Redis Stream es solo un
aviso de baja latencia; si Redis cae o el ``XADD`` falla, el polling de MySQL
sigue recuperando los pendientes. El worker nunca escribe ``invoices``: Laravel
reconcilia el estado final.

Reintenta vía FastAPI con backoff; al éxito marca la contingencia ``done`` y
``signature_requests`` ``signed``; tras 10 intentos marca ``failed``.
"""
from __future__ import annotations

import asyncio
import json
import logging
import os
import random
import signal
import socket
import time
from datetime import datetime, timezone

import httpx
import redis.asyncio as redis
from redis.exceptions import ResponseError

from app.config import Settings
from app.logging_utils import configure_logging
from app.metrics import Metrics
from app.repository import ContingencyRow, MySqlRepository, SignatureRepository
from app.schemas import InvoicePayload

logger = logging.getLogger(__name__)


class WorkerApiUnavailable(Exception):
    """FastAPI no responde (timeout, conexión rechazada, etc.)."""


class HttpWorkerApiClient:
    def __init__(self, base_url: str, timeout_seconds: float) -> None:
        self._client = httpx.AsyncClient(
            base_url=base_url, timeout=httpx.Timeout(timeout_seconds)
        )

    async def sign(
        self,
        *,
        batch_id: str,
        invoice: InvoicePayload,
        correlation_id: str | None = None,
    ) -> tuple[int, dict | None]:
        headers = {"Accept": "application/json"}
        if correlation_id:
            headers["X-Correlation-Id"] = correlation_id
        try:
            response = await self._client.post(
                "/api/v1/sign-invoice",
                json={
                    "batch_id": batch_id,
                    "invoices": [invoice.model_dump(mode="json")],
                },
                headers=headers,
            )
        except httpx.HTTPError as exc:
            raise WorkerApiUnavailable(type(exc).__name__) from exc
        try:
            body = response.json()
        except ValueError:
            body = None
        return response.status_code, body

    async def close(self) -> None:
        await self._client.aclose()


class ContingencyWorker:
    def __init__(
        self,
        settings: Settings,
        repository: SignatureRepository,
        api_client,
        metrics: Metrics | None = None,
        rng: random.Random | None = None,
    ) -> None:
        self._settings = settings
        self._repo = repository
        self._api = api_client
        self._metrics = metrics or Metrics()
        self._rng = rng or random.Random()
        self._wakeup = asyncio.Event()
        self._last_recovery = time.monotonic()

    @property
    def wakeup_event(self) -> asyncio.Event:
        return self._wakeup

    async def run(self, stop: asyncio.Event) -> None:
        while not stop.is_set():
            try:
                await self._maybe_recover_stale()
            except Exception:  # noqa: BLE001 - el reset no debe tumbar el worker
                logger.exception("stale_contingency_recovery_failed")
            try:
                processed = await self.poll_once()
            except Exception:  # noqa: BLE001 - el worker debe sobrevivir
                logger.exception("contingency_poll_failed")
                processed = 0
            self._write_heartbeat()
            if processed == 0:
                await self._wait_for_work()

    async def _maybe_recover_stale(self) -> int:
        now = time.monotonic()
        if now - self._last_recovery < self._settings.worker_recovery_interval_seconds:
            return 0
        return await self.recover_stale_once()

    async def recover_stale_once(self) -> int:
        """Fuerza el reset de filas ``processing`` atascadas (también en run)."""
        self._last_recovery = time.monotonic()
        recovered = await self._repo.reset_stale_contingency(
            self._settings.worker_stale_processing_seconds
        )
        if recovered:
            logger.info("stale_contingency_recovered", extra={"count": recovered})
        return recovered

    def _recovery_delay(self) -> float:
        return max(1.0, min(self._settings.worker_retry_base_seconds, 30.0))

    async def poll_once(self) -> int:
        rows = await self._repo.claim_due_contingency(
            self._settings.worker_batch_size
        )
        if not rows:
            return 0
        semaphore = asyncio.Semaphore(self._settings.worker_concurrency)

        async def run(row: ContingencyRow) -> None:
            async with semaphore:
                await self._process(row)

        results = await asyncio.gather(
            *(run(row) for row in rows), return_exceptions=True
        )
        for row, result in zip(rows, results):
            if not isinstance(result, BaseException):
                continue
            logger.error(
                "contingency_row_failed",
                extra={"invoice_id": row.invoice_id, "error": repr(result)},
            )
            # La fila quedó reclamada en `processing`: devolverla a `pending` con
            # backoff mínimo. Si el repositorio también falla, el reset periódico
            # de `run` la recupera.
            try:
                await self._repo.reschedule_contingency(
                    row.id,
                    row.attempts,
                    self._recovery_delay(),
                    f"worker_error:{type(result).__name__}",
                )
            except Exception:  # noqa: BLE001
                logger.exception(
                    "contingency_release_failed",
                    extra={"invoice_id": row.invoice_id},
                )
        return len(rows)

    async def _process(self, row: ContingencyRow) -> None:
        try:
            payload = json.loads(row.payload_json)
            invoice = InvoicePayload.model_validate(payload)
        except Exception as exc:  # noqa: BLE001 - payload inválido es permanente
            await self._repo.mark_contingency_failed(
                row.id,
                row.invoice_id,
                f"invalid_payload:{type(exc).__name__}",
                row.attempts + 1,
            )
            self._metrics.incr("worker_failed_total")
            return

        attempts = row.attempts + 1
        correlation_id = f"contingency-{row.invoice_id}-{int(time.time())}"
        try:
            status, body = await self._api.sign(
                batch_id=row.batch_id,
                invoice=invoice,
                correlation_id=correlation_id,
            )
        except WorkerApiUnavailable as exc:
            await self._reschedule(row, attempts, f"fastapi_unavailable:{exc}")
            return

        result = self._extract_result(body, row.invoice_id)
        if status == 200 and result is not None and result.get("status") == "signed":
            await self._repo.mark_contingency_done(
                row.id,
                row.invoice_id,
                result.get("signature"),
                result.get("provider_reference"),
                attempts,
            )
            self._metrics.incr("worker_signed_total")
            logger.info(
                "contingency_signed", extra={"invoice_id": row.invoice_id}
            )
            return

        if status == 200 and result is not None and result.get("status") == "failed":
            await self._repo.mark_contingency_failed(
                row.id, row.invoice_id, "provider_permanent_failure", attempts
            )
            self._metrics.incr("worker_failed_total")
            return

        if status == 202:
            await self._repo.reschedule_contingency(
                row.id, row.attempts, 2.0, "in_progress_elsewhere"
            )
            return

        if status == 200:
            if result is not None and result.get("status") == "contingency":
                await self._reschedule(row, attempts, "provider_contingency")
            else:
                await self._reschedule(row, attempts, "unexpected_provider_result")
            return

        if status in (400, 422):
            await self._repo.mark_contingency_failed(
                row.id, row.invoice_id, f"validation_error_{status}", attempts
            )
            self._metrics.incr("worker_failed_total")
            return

        await self._reschedule(row, attempts, f"http_{status}")

    async def _reschedule(
        self, row: ContingencyRow, attempts: int, error: str
    ) -> None:
        if attempts >= self._settings.worker_max_attempts:
            await self._repo.mark_contingency_failed(
                row.id, row.invoice_id, error, attempts
            )
            self._metrics.incr("worker_failed_total")
            return
        delay = self._backoff_delay(attempts)
        await self._repo.reschedule_contingency(row.id, attempts, delay, error)
        self._metrics.incr("worker_retried_total")

    def _backoff_delay(self, attempts: int) -> float:
        base = self._settings.worker_retry_base_seconds * (2 ** max(0, attempts - 1))
        base = min(base, self._settings.worker_retry_max_seconds)
        if base <= 0:
            return 0.0
        return base + self._rng.random() * base * 0.25

    @staticmethod
    def _extract_result(body: dict | None, invoice_id: int) -> dict | None:
        if not isinstance(body, dict):
            return None
        results = body.get("results")
        if not isinstance(results, list):
            return None
        for item in results:
            if not isinstance(item, dict):
                continue
            try:
                item_id = int(item.get("invoice_id"))
            except (TypeError, ValueError):
                continue
            if item_id == invoice_id:
                return item
        return None

    async def _wait_for_work(self) -> None:
        try:
            await asyncio.wait_for(
                self._wakeup.wait(),
                timeout=self._settings.worker_poll_interval_seconds,
            )
        except (asyncio.TimeoutError, TimeoutError):
            pass
        finally:
            self._wakeup.clear()

    def _write_heartbeat(self) -> None:
        path = self._settings.worker_heartbeat_path
        try:
            directory = os.path.dirname(path)
            if directory:
                os.makedirs(directory, exist_ok=True)
            with open(path, "w", encoding="utf-8") as handle:
                handle.write(datetime.now(timezone.utc).isoformat())
        except OSError:
            logger.warning("heartbeat_write_failed")


class RedisStreamConsumer:
    """Consume ``invoices:contingency`` como señal; el trabajo sale de MySQL."""

    def __init__(
        self,
        settings: Settings,
        wakeup: asyncio.Event,
        metrics: Metrics | None = None,
    ) -> None:
        self._settings = settings
        self._wakeup = wakeup
        self._metrics = metrics
        self._consumer = f"{socket.gethostname()}-{os.getpid()}"

    async def run(self, stop: asyncio.Event) -> None:
        client = None
        try:
            while not stop.is_set():
                try:
                    if client is None:
                        client = redis.from_url(
                            self._settings.redis_url,
                            decode_responses=True,
                            socket_connect_timeout=2.0,
                            socket_timeout=5.0,
                        )
                        try:
                            await client.xgroup_create(
                                self._settings.contingency_stream,
                                self._settings.contingency_group,
                                id="$",
                                mkstream=True,
                            )
                        except ResponseError as exc:
                            if "BUSYGROUP" not in str(exc):
                                raise
                    entries = await client.xreadgroup(
                        self._settings.contingency_group,
                        self._consumer,
                        {self._settings.contingency_stream: ">"},
                        count=32,
                        block=2000,
                    )
                    if entries:
                        ids = [
                            entry_id
                            for (_stream, items) in entries
                            for (entry_id, _fields) in items
                        ]
                        if ids:
                            await client.xack(
                                self._settings.contingency_stream,
                                self._settings.contingency_group,
                                *ids,
                            )
                        self._wakeup.set()
                except asyncio.CancelledError:
                    raise
                except Exception as exc:  # noqa: BLE001 - Redis es opcional
                    if self._metrics is not None:
                        self._metrics.incr("redis_stream_errors_total")
                    logger.warning(
                        "redis_stream_unavailable",
                        extra={"error": type(exc).__name__},
                    )
                    if client is not None:
                        try:
                            await client.aclose()
                        except Exception:  # noqa: BLE001
                            pass
                        client = None
                    try:
                        await asyncio.wait_for(stop.wait(), timeout=5.0)
                    except (asyncio.TimeoutError, TimeoutError):
                        pass
        finally:
            if client is not None:
                try:
                    await client.aclose()
                except Exception:  # noqa: BLE001
                    pass


async def main() -> None:
    settings = Settings.from_env()
    configure_logging(settings.log_level)
    metrics = Metrics()

    repository = MySqlRepository(settings)
    await repository.open()
    try:
        recovered = await repository.reset_stale_contingency(
            settings.worker_stale_processing_seconds
        )
        if recovered:
            logger.info(
                "stale_contingency_recovered", extra={"count": recovered}
            )
    except Exception:  # noqa: BLE001 - no impide arrancar
        logger.exception("stale_contingency_recovery_failed")

    api = HttpWorkerApiClient(
        settings.fastapi_url, settings.worker_api_timeout_seconds
    )
    worker = ContingencyWorker(settings, repository, api, metrics=metrics)
    stream = RedisStreamConsumer(settings, worker.wakeup_event, metrics=metrics)

    stop = asyncio.Event()
    tasks = [
        asyncio.create_task(worker.run(stop), name="contingency-worker"),
        asyncio.create_task(stream.run(stop), name="contingency-stream"),
    ]

    loop = asyncio.get_running_loop()
    for sig in (signal.SIGTERM, signal.SIGINT):
        try:
            loop.add_signal_handler(sig, stop.set)
        except (NotImplementedError, RuntimeError):
            try:
                signal.signal(sig, lambda *_: stop.set())
            except (ValueError, OSError):
                pass

    try:
        await stop.wait()
    finally:
        for task in tasks:
            task.cancel()
        await asyncio.gather(*tasks, return_exceptions=True)
        await api.close()
        await repository.close()


if __name__ == "__main__":
    asyncio.run(main())
