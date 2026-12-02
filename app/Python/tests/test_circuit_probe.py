"""REV-FAST-001: la sonda half-open nunca queda atascada.

Cubre las salidas posteriores a ``acquire()`` que no registran éxito, fallo ni
429: lease perdido, 4xx permanente, saturación y excepción inesperada.
"""
from __future__ import annotations

import pytest

from app.circuit_breaker import CircuitBreaker
from app.metrics import Metrics
from app.provider_client import (
    LeaseLostError,
    ProviderPermanentFailure,
    ProviderSigner,
)
from app.rate_limiter import ProviderGate, SaturationError
from tests.fakes import BATCH_ID, FakeProviderClient, http_error, invoice_model


async def _force_open(circuit: CircuitBreaker) -> None:
    for _ in range(10):
        await circuit.acquire()
        await circuit.record_failure()
    assert circuit.state == "open"


def _circuit(clock: list[float]) -> CircuitBreaker:
    return CircuitBreaker(
        failure_threshold=10, open_seconds=30.0, clock=lambda: clock[0]
    )


def _signer(settings, provider, circuit, *, max_concurrency: int = 10):
    gate = ProviderGate(
        rate=float(max_concurrency),
        capacity=float(max_concurrency),
        max_concurrency=max_concurrency,
        wait_seconds=1.0,
    )
    return ProviderSigner(settings, provider, gate, circuit, Metrics())


async def test_probe_released_after_lease_lost_and_success_closes(
    settings_factory,
):
    clock = [0.0]
    circuit = _circuit(clock)
    await _force_open(circuit)
    clock[0] = 31.0
    provider = FakeProviderClient()
    signer = _signer(settings_factory(), provider, circuit)

    async def lease_lost() -> bool:
        return False

    with pytest.raises(LeaseLostError):
        await signer.sign(
            batch_id=BATCH_ID,
            invoices=[invoice_model(1)],
            idempotency_key="k-lease",
            on_attempt=lease_lost,
        )

    assert circuit.snapshot()["probe_in_flight"] is False

    # Una firma posterior entra como nueva sonda y cierra el circuito.
    outcome = await signer.sign(
        batch_id=BATCH_ID,
        invoices=[invoice_model(2)],
        idempotency_key="k-lease-2",
    )
    assert outcome.attempts == 1
    assert outcome.provider_calls == 1
    assert circuit.state == "closed"


async def test_probe_released_after_permanent_failure(settings_factory):
    clock = [0.0]
    circuit = _circuit(clock)
    await _force_open(circuit)
    clock[0] = 31.0
    provider = FakeProviderClient(handler=lambda call, invoices: http_error(400))
    signer = _signer(settings_factory(), provider, circuit)

    with pytest.raises(ProviderPermanentFailure):
        await signer.sign(
            batch_id=BATCH_ID,
            invoices=[invoice_model(3)],
            idempotency_key="k-400",
        )

    assert circuit.snapshot()["probe_in_flight"] is False
    assert circuit.state == "half_open"
    # No queda bloqueado: se admite una nueva sonda.
    await circuit.acquire()
    assert circuit.snapshot()["probe_in_flight"] is True
    await circuit.release_probe()


async def test_probe_released_on_saturation(settings_factory):
    clock = [0.0]
    circuit = _circuit(clock)
    await _force_open(circuit)
    clock[0] = 31.0
    gate = ProviderGate(
        rate=1.0, capacity=1.0, max_concurrency=1, wait_seconds=0.01
    )
    await gate.acquire()
    signer = ProviderSigner(
        settings_factory(), FakeProviderClient(), gate, circuit, Metrics()
    )
    try:
        with pytest.raises(SaturationError):
            await signer.sign(
                batch_id=BATCH_ID,
                invoices=[invoice_model(4)],
                idempotency_key="k-sat",
            )
    finally:
        gate.release()

    assert circuit.snapshot()["probe_in_flight"] is False
    await circuit.acquire()
    await circuit.release_probe()


async def test_probe_released_after_unexpected_error(settings_factory):
    clock = [0.0]
    circuit = _circuit(clock)
    await _force_open(circuit)
    clock[0] = 31.0
    provider = FakeProviderClient(
        handler=lambda call, invoices: RuntimeError("boom")
    )
    signer = _signer(settings_factory(), provider, circuit)

    with pytest.raises(RuntimeError):
        await signer.sign(
            batch_id=BATCH_ID,
            invoices=[invoice_model(5)],
            idempotency_key="k-boom",
        )

    assert circuit.snapshot()["probe_in_flight"] is False
    await circuit.acquire()
    await circuit.release_probe()
