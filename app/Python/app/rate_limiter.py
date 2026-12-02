"""Control de flujo hacia el proveedor: token bucket + semáforo.

- 18 peticiones/segundo (capacidad de ráfaga 18).
- Máximo 18 llamadas concurrentes.
- Si no se consigue un hueco dentro de ``wait_seconds``, se señala saturación
  (el endpoint responde 429 con ``Retry-After``).
"""
from __future__ import annotations

import asyncio
import time
from typing import Callable


class SaturationError(Exception):
    """La cola interna está saturada."""

    def __init__(self, reason: str) -> None:
        super().__init__(reason)
        self.reason = reason


class TokenBucket:
    def __init__(
        self,
        rate: float,
        capacity: float,
        clock: Callable[[], float] = time.monotonic,
    ) -> None:
        if rate <= 0:
            raise ValueError("rate must be positive")
        self._rate = rate
        self._capacity = capacity
        self._tokens = capacity
        self._updated = clock()
        self._clock = clock

    async def acquire(self) -> None:
        while True:
            now = self._clock()
            elapsed = now - self._updated
            if elapsed > 0:
                self._tokens = min(self._capacity, self._tokens + elapsed * self._rate)
                self._updated = now
            if self._tokens >= 1.0:
                self._tokens -= 1.0
                return
            wait = (1.0 - self._tokens) / self._rate
            await asyncio.sleep(min(max(wait, 0.001), 0.5))


class ProviderGate:
    """Puerta única de acceso al proveedor."""

    def __init__(
        self,
        rate: float,
        capacity: float,
        max_concurrency: int,
        wait_seconds: float,
        clock: Callable[[], float] = time.monotonic,
    ) -> None:
        self._bucket = TokenBucket(rate=rate, capacity=capacity, clock=clock)
        self._semaphore = asyncio.Semaphore(max_concurrency)
        self._wait_seconds = wait_seconds
        self._clock = clock

    async def acquire(self) -> None:
        deadline = self._clock() + self._wait_seconds
        try:
            await asyncio.wait_for(
                self._semaphore.acquire(),
                timeout=max(deadline - self._clock(), 0.001),
            )
        except (asyncio.TimeoutError, TimeoutError) as exc:
            raise SaturationError("provider_concurrency_full") from exc
        try:
            await asyncio.wait_for(
                self._bucket.acquire(),
                timeout=max(deadline - self._clock(), 0.001),
            )
        except (asyncio.TimeoutError, TimeoutError) as exc:
            self._semaphore.release()
            raise SaturationError("provider_rate_exceeded") from exc
        except BaseException:
            self._semaphore.release()
            raise

    def release(self) -> None:
        self._semaphore.release()
