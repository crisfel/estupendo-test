<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Invoices;

use App\Domain\Invoices\Exceptions\InvalidInvoiceTransition;
use App\Domain\Invoices\InvoiceStatus;
use PHPUnit\Framework\TestCase;

final class InvoiceStatusTest extends TestCase
{
    public function test_pending_only_moves_to_queued(): void
    {
        self::assertTrue(InvoiceStatus::Pending->canTransitionTo(InvoiceStatus::Queued));
        self::assertFalse(InvoiceStatus::Pending->canTransitionTo(InvoiceStatus::Processing));
        self::assertFalse(InvoiceStatus::Pending->canTransitionTo(InvoiceStatus::Signed));
    }

    public function test_processing_accepts_recovery_signed_and_failed(): void
    {
        self::assertSame(
            [InvoiceStatus::Queued, InvoiceStatus::Signed, InvoiceStatus::Failed],
            InvoiceStatus::Processing->allowedTransitions(),
        );
    }

    public function test_failed_can_be_reconciled_to_signed(): void
    {
        self::assertTrue(InvoiceStatus::Failed->canTransitionTo(InvoiceStatus::Signed));
        self::assertFalse(InvoiceStatus::Failed->canTransitionTo(InvoiceStatus::Queued));
    }

    public function test_invalid_transition_throws(): void
    {
        $this->expectException(InvalidInvoiceTransition::class);
        $this->expectExceptionMessage('pending" -> "signed');

        InvoiceStatus::Pending->transitionTo(InvoiceStatus::Signed);
    }

    public function test_signed_and_dead_letter_are_terminal(): void
    {
        self::assertTrue(InvoiceStatus::Signed->isTerminal());
        self::assertTrue(InvoiceStatus::DeadLetter->isTerminal());
        self::assertFalse(InvoiceStatus::Processing->isTerminal());
    }

    public function test_unknown_database_value_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        InvoiceStatus::fromDatabase('archived');
    }
}
