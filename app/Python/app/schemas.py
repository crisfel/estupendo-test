"""Modelos del contrato HTTP (Pydantic v2).

Contrato fuente: ``docs/contratos/prueba-tecnica-contratos.md`` sección 4.
"""
from __future__ import annotations

from datetime import datetime
from typing import Literal
from uuid import UUID

from pydantic import BaseModel, ConfigDict, Field, field_validator

# DECIMAL(15,2): hasta 13 dígitos enteros y exactamente 2 decimales.
AMOUNT_PATTERN = r"^\d{1,13}\.\d{2}$"
CURRENCY_PATTERN = r"^[A-Z]{3}$"

InvoiceStatus = Literal["signed", "contingency", "failed"]


class InvoicePayload(BaseModel):
    """Factura tal como viaja entre Laravel, FastAPI y el proveedor."""

    model_config = ConfigDict(extra="forbid")

    invoice_id: int = Field(ge=1, le=18_446_744_073_709_551_615)
    invoice_number: str = Field(min_length=1, max_length=64)
    customer_tax_id: str = Field(min_length=1, max_length=32)
    amount: str = Field(pattern=AMOUNT_PATTERN)
    currency: str = Field(pattern=CURRENCY_PATTERN)
    issued_at: datetime


class SignInvoiceRequest(BaseModel):
    """Petición de firma por lotes (máximo 100 facturas)."""

    model_config = ConfigDict(extra="forbid")

    batch_id: UUID
    invoices: list[InvoicePayload] = Field(min_length=1, max_length=100)

    @field_validator("invoices")
    @classmethod
    def _unique_invoice_ids(cls, invoices: list[InvoicePayload]) -> list[InvoicePayload]:
        seen: set[int] = set()
        for item in invoices:
            if item.invoice_id in seen:
                raise ValueError("duplicate invoice_id in batch")
            seen.add(item.invoice_id)
        return invoices


class MockSignRequest(BaseModel):
    """Petición al proveedor simulado. El lote es ≤100, igual que en FastAPI."""

    model_config = ConfigDict(extra="ignore")

    batch_id: str = Field(min_length=1, max_length=64)
    invoices: list[InvoicePayload] = Field(min_length=1, max_length=100)


class InvoiceResult(BaseModel):
    model_config = ConfigDict(extra="forbid")

    invoice_id: int
    status: InvoiceStatus
    signature: str | None = None
    provider_reference: str | None = None
    attempts: int = 0
