<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Invoices;

use App\Application\Invoices\UseCases\ReconcileInvoices;
use App\Domain\Invoices\ValueObjects\ProcessingTimeout;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Application\Invoices\Fakes\InMemoryInvoiceRepository;
use Tests\Unit\Application\Invoices\Fakes\InMemoryOutboxRepository;
use Tests\Unit\Application\Invoices\Fakes\RecordingMetrics;

final class ReconcileInvoicesTest extends TestCase
{
    public function test_it_reconciles_with_the_contract_maximum_attempts(): void
    {
        $invoices = new InMemoryInvoiceRepository();
        $invoices->recoverResult = 2;
        $invoices->syncResult = 4;

        $outbox = new InMemoryOutboxRepository();
        $outbox->doneForSignedResult = 4;
        $outbox->republishResult = 3;
        $outbox->failExhaustedResult = 1;

        $metrics = new RecordingMetrics();

        $report = (new ReconcileInvoices($invoices, $outbox, $metrics))
            ->execute(ProcessingTimeout::fromSeconds(300));

        self::assertSame(2, $report->recovered);
        self::assertSame(4, $report->signed);
        self::assertSame(4, $report->outboxDone);
        self::assertSame(3, $report->republished);
        self::assertSame(1, $report->outboxFailed);
        self::assertSame([ReconcileInvoices::MAX_PUBLISH_ATTEMPTS], $outbox->republishAttempts);
        self::assertSame([ReconcileInvoices::MAX_PUBLISH_ATTEMPTS], $outbox->failExhaustedAttempts);
        self::assertSame([300], $invoices->recoverCalls);
        self::assertSame(10, ReconcileInvoices::MAX_PUBLISH_ATTEMPTS);
    }
}
