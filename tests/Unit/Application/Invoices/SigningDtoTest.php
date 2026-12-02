<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Invoices;

use App\Application\Invoices\DTO\SigningBatch;
use App\Application\Invoices\DTO\SigningInvoice;
use PHPUnit\Framework\TestCase;

final class SigningDtoTest extends TestCase
{
    private const BATCH_ID = '11111111-1111-4111-8111-111111111111';

    public function test_valid_signing_batch_is_accepted(): void
    {
        $batch = new SigningBatch(self::BATCH_ID, [$this->invoice()]);

        self::assertSame(self::BATCH_ID, $batch->batchId);
        self::assertCount(1, $batch->toPayload()['invoices']);
    }

    public function test_batch_id_must_be_uuid(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SigningBatch('batch-1', [$this->invoice()]);
    }

    public function test_invoice_number_and_tax_id_lengths_are_validated(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SigningInvoice(
            invoiceId: 1,
            invoiceNumber: str_repeat('X', 65),
            customerTaxId: 'NIT-900123456',
            amount: '1500.00',
            currency: 'COP',
            issuedAt: '2026-12-01T00:00:00Z',
        );
    }

    public function test_amount_must_be_positive_decimal_15_2(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SigningInvoice(
            invoiceId: 1,
            invoiceNumber: 'INV-2026-000000001',
            customerTaxId: 'NIT-900123456',
            amount: '0.00',
            currency: 'COP',
            issuedAt: '2026-12-01T00:00:00Z',
        );
    }

    public function test_currency_must_be_uppercase_iso_4217(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SigningInvoice(
            invoiceId: 1,
            invoiceNumber: 'INV-2026-000000001',
            customerTaxId: 'NIT-900123456',
            amount: '1500.00',
            currency: 'cop',
            issuedAt: '2026-12-01T00:00:00Z',
        );
    }

    public function test_issued_at_must_be_iso_8601_utc(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SigningInvoice(
            invoiceId: 1,
            invoiceNumber: 'INV-2026-000000001',
            customerTaxId: 'NIT-900123456',
            amount: '1500.00',
            currency: 'COP',
            issuedAt: '2026-12-01 00:00:00',
        );
    }

    private function invoice(): SigningInvoice
    {
        return new SigningInvoice(
            invoiceId: 1,
            invoiceNumber: 'INV-2026-000000001',
            customerTaxId: 'NIT-900123456',
            amount: '1500.00',
            currency: 'COP',
            issuedAt: '2026-12-01T00:00:00Z',
        );
    }
}
