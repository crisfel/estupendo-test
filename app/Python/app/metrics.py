"""Contadores en memoria del proceso.

El event loop de asyncio es monohilo, por lo que incrementar un ``dict`` no
requiere bloqueo. Cada contador es un entero acumulado desde el arranque.
"""
from __future__ import annotations

import time


class Metrics:
    def __init__(self, started_at: float | None = None) -> None:
        self._counters: dict[str, int] = {}
        self._started_at = started_at if started_at is not None else time.monotonic()

    def incr(self, name: str, amount: int = 1) -> None:
        if amount == 0:
            return
        self._counters[name] = self._counters.get(name, 0) + int(amount)

    def get(self, name: str) -> int:
        return self._counters.get(name, 0)

    def flat(self) -> dict[str, int]:
        return dict(sorted(self._counters.items()))

    def snapshot(self, **gauges: object) -> dict[str, object]:
        data: dict[str, object] = {
            "counters": self.flat(),
            "uptime_seconds": round(time.monotonic() - self._started_at, 3),
        }
        data.update(gauges)
        return data
