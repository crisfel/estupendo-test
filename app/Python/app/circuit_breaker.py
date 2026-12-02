"""Circuit breaker: 10 fallos consecutivos → abierto 30 s; half-open con sonda.

Los 429 del proveedor no cuentan como fallo de circuito (solo backoff).
"""
from __future__ import annotations

import asyncio
import math
import time
from typing import Callable

from app.metrics import Metrics

STATE_CLOSED = "closed"
STATE_OPEN = "open"
STATE_HALF_OPEN = "half_open"


class CircuitOpenError(Exception):
    def __init__(self, retry_after_seconds: float) -> None:
        super().__init__("circuit_open")
        self.retry_after_seconds = max(0.0, retry_after_seconds)


class CircuitBreaker:
    def __init__(
        self,
        failure_threshold: int = 10,
        open_seconds: float = 30.0,
        clock: Callable[[], float] = time.monotonic,
        metrics: Metrics | None = None,
    ) -> None:
        self._threshold = failure_threshold
        self._open_seconds = open_seconds
        self._clock = clock
        self._metrics = metrics
        self._state = STATE_CLOSED
        self._failures = 0
        self._opened_at: float | None = None
        self._probe_in_flight = False
        self._lock = asyncio.Lock()

    @property
    def state(self) -> str:
        return self._state

    def retry_after(self) -> float:
        if self._state != STATE_OPEN or self._opened_at is None:
            return 0.0
        return max(0.0, self._open_seconds - (self._clock() - self._opened_at))

    def _open(self) -> None:
        if self._state != STATE_OPEN:
            if self._metrics is not None:
                self._metrics.incr("circuit_open_total")
        self._state = STATE_OPEN
        self._opened_at = self._clock()
        self._probe_in_flight = False

    async def acquire(self) -> None:
        async with self._lock:
            if self._state == STATE_CLOSED:
                return
            if self._state == STATE_OPEN:
                if self._opened_at is not None and (
                    self._clock() - self._opened_at >= self._open_seconds
                ):
                    self._state = STATE_HALF_OPEN
                    self._probe_in_flight = True
                    if self._metrics is not None:
                        self._metrics.incr("circuit_probe_total")
                    return
                raise CircuitOpenError(self.retry_after())
            # half-open: una única sonda simultánea
            if not self._probe_in_flight:
                self._probe_in_flight = True
                if self._metrics is not None:
                    self._metrics.incr("circuit_probe_total")
                return
            raise CircuitOpenError(1.0)

    async def record_success(self) -> None:
        async with self._lock:
            self._state = STATE_CLOSED
            self._failures = 0
            self._opened_at = None
            self._probe_in_flight = False

    async def record_failure(self) -> None:
        async with self._lock:
            if self._state == STATE_HALF_OPEN:
                self._open()
                return
            if self._state == STATE_OPEN:
                return
            self._failures += 1
            if self._failures >= self._threshold:
                self._open()

    async def record_rate_limited(self) -> None:
        """429 del proveedor: no cuenta como fallo; libera la sonda si la había."""
        async with self._lock:
            if self._state == STATE_HALF_OPEN:
                self._probe_in_flight = False

    async def release_probe(self) -> None:
        """Libera una sonda half-open sin cambiar el estado.

        Idempotente. Se invoca cuando una salida del firmante no registra
        éxito, fallo ni 429 (lease perdido, saturación, 4xx permanente,
        cancelación o excepción inesperada). Sin ello, ``_probe_in_flight``
        quedaría activo y el circuito devolvería 503 indefinidamente.
        """
        async with self._lock:
            if self._state == STATE_HALF_OPEN and self._probe_in_flight:
                self._probe_in_flight = False

    def snapshot(self) -> dict[str, object]:
        return {
            "state": self._state,
            "consecutive_failures": self._failures,
            "retry_after_seconds": round(self.retry_after(), 3),
            "opened_at_monotonic": self._opened_at,
            "probe_in_flight": self._probe_in_flight,
        }


def retry_after_header_seconds(retry_after: float) -> int:
    return max(1, math.ceil(retry_after))
