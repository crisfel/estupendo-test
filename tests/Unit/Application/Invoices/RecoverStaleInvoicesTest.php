<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Invoices;

use App\Application\Invoices\UseCases\RecoverStaleInvoices;
use App\Domain\Invoices\ValueObjects\ProcessingTimeout;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Application\Invoices\Fakes\InMemoryInvoiceRepository;
use Tests\Unit\Application\Invoices\Fakes\RecordingMetrics;

final class RecoverStaleInvoicesTest extends TestCase
{
    public function test_it_delegates_recovery_with_the_requested_timeout(): void
    {
        $invoices = new InMemoryInvoiceRepository();
        $invoices->recoverResult = 7;
        $metrics = new RecordingMetrics();

        $recovered = (new RecoverStaleInvoices($invoices, $metrics))
            ->execute(ProcessingTimeout::fromSeconds(120));

        self::assertSame(7, $recovered);
        self::assertSame([120], $invoices->recoverCalls);
        self::assertSame('invoices.recovered_stale', $metrics->increments[0]['metric']);
        self::assertSame(7, $metrics->increments[0]['value']);
    }

    public function test_zero_rows_does_not_emit_a_metric(): void
    {
        $invoices = new InMemoryInvoiceRepository();
        $metrics = new RecordingMetrics();

        $recovered = (new RecoverStaleInvoices($invoices, $metrics))
            ->execute(ProcessingTimeout::fromSeconds(300));

        self::assertSame(0, $recovered);
        self::assertSame([], $metrics->increments);
    }
}
