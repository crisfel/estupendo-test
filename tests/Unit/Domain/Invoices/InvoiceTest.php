<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Invoices;

use App\Domain\Invoices\Invoice;
use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Invoices\ValueObjects\ClaimToken;
use App\Domain\Invoices\ValueObjects\InvoiceId;
use PHPUnit\Framework\TestCase;

final class InvoiceTest extends TestCase
{
    private const BATCH_ID = '11111111-1111-4111-8111-111111111111';

    private function pendingInvoice(): Invoice
    {
        return Invoice::pending(
            InvoiceId::fromInt(1),
            'INV-2026-000000001',
            'NIT-900123456',
            '1500.00',
            'COP',
            new \DateTimeImmutable('2026-12-01T00:00:00Z'),
        );
    }

    public function test_pending_invoice_starts_without_claim(): void
    {
        $invoice = $this->pendingInvoice();

        self::assertSame(InvoiceStatus::Pending, $invoice->status());
        self::assertSame(0, $invoice->dispatchCount());
        self::assertNull($invoice->claimToken());
        self::assertNull($invoice->batchId());
    }

    public function test_queue_increments_dispatch_count_and_sets_claim(): void
    {
        $invoice = $this->pendingInvoice();
        $token = ClaimToken::generate();
        $at = new \DateTimeImmutable('2026-12-01T10:00:00Z');

        $invoice->queue($token, self::BATCH_ID, $at);

        self::assertSame(InvoiceStatus::Queued, $invoice->status());
        self::assertSame(1, $invoice->dispatchCount());
        self::assertTrue($invoice->claimToken()->equals($token));
        self::assertSame(self::BATCH_ID, $invoice->batchId());
        self::assertEquals($at, $invoice->queuedAt());
    }

    public function test_processing_signed_and_failed_flow(): void
    {
        $invoice = $this->pendingInvoice();
        $invoice->queue(ClaimToken::generate(), self::BATCH_ID, new \DateTimeImmutable('2026-12-01T10:00:00Z'));

        $processingToken = ClaimToken::generate();
        $invoice->startProcessing($processingToken, self::BATCH_ID, new \DateTimeImmutable('2026-12-01T10:01:00Z'));

        self::assertSame(InvoiceStatus::Processing, $invoice->status());
        self::assertSame($processingToken->value(), $invoice->claimToken()->value());

        $invoice->markFailed('signing_failed');
        self::assertSame(InvoiceStatus::Failed, $invoice->status());
        self::assertSame('signing_failed', $invoice->lastError());

        $invoice->markSigned(new \DateTimeImmutable('2026-12-01T10:05:00Z'));
        self::assertSame(InvoiceStatus::Signed, $invoice->status());
        self::assertNull($invoice->lastError());
        self::assertNotNull($invoice->signedAt());
    }

    public function test_release_returns_processing_to_queued(): void
    {
        $invoice = $this->pendingInvoice();
        $invoice->queue(ClaimToken::generate(), self::BATCH_ID, new \DateTimeImmutable('2026-12-01T10:00:00Z'));
        $invoice->startProcessing(ClaimToken::generate(), self::BATCH_ID, new \DateTimeImmutable('2026-12-01T10:01:00Z'));

        $invoice->release();

        self::assertSame(InvoiceStatus::Queued, $invoice->status());
        self::assertNull($invoice->processingStartedAt());
        self::assertSame(1, $invoice->dispatchCount());
    }

    public function test_signed_cannot_transition_again(): void
    {
        $invoice = $this->pendingInvoice();
        $invoice->queue(ClaimToken::generate(), self::BATCH_ID, new \DateTimeImmutable());
        $invoice->startProcessing(ClaimToken::generate(), self::BATCH_ID, new \DateTimeImmutable());
        $invoice->markSigned(new \DateTimeImmutable());

        $this->expectException(\DomainException::class);

        $invoice->markSigned(new \DateTimeImmutable());
    }

    public function test_amount_must_be_positive_decimal(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Invoice::pending(
            InvoiceId::fromInt(2),
            'INV-2026-000000002',
            'NIT-900123456',
            '0.00',
            'COP',
            new \DateTimeImmutable(),
        );
    }

    public function test_currency_must_be_three_uppercase_letters(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Invoice::pending(
            InvoiceId::fromInt(3),
            'INV-2026-000000003',
            'NIT-900123456',
            '10.00',
            'cop',
            new \DateTimeImmutable(),
        );
    }

    public function test_dispatch_count_overflow_is_rejected(): void
    {
        $this->expectException(\DomainException::class);

        $invoice = Invoice::reconstitute(
            InvoiceId::fromInt(4),
            'INV-2026-000000004',
            'NIT-900123456',
            '10.00',
            'COP',
            new \DateTimeImmutable(),
            InvoiceStatus::Pending,
            255,
            null,
            null,
            null,
            null,
            null,
            null,
        );

        $invoice->queue(ClaimToken::generate(), self::BATCH_ID, new \DateTimeImmutable());
    }
}
