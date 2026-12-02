<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Invoices;

use App\Application\Invoices\DTO\DispatchOptions;
use App\Application\Invoices\Exceptions\BatchConsistencyException;
use App\Application\Invoices\Exceptions\ConcurrencyException;
use App\Application\Invoices\UseCases\DispatchPendingInvoices;
use App\Domain\Invoices\ValueObjects\BatchSize;
use App\Domain\Invoices\ValueObjects\ProcessingTimeout;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Application\Invoices\Fakes\FakeIdGenerator;
use Tests\Unit\Application\Invoices\Fakes\FrozenClock;
use Tests\Unit\Application\Invoices\Fakes\InMemoryInvoiceRepository;
use Tests\Unit\Application\Invoices\Fakes\InMemoryOutboxRepository;
use Tests\Unit\Application\Invoices\Fakes\RecordingMetrics;
use Tests\Unit\Application\Invoices\Fakes\RecordingQueryCounter;
use Tests\Unit\Application\Invoices\Fakes\RecordingTransactionManager;

final class DispatchPendingInvoicesTest extends TestCase
{
    public function test_it_claims_pending_invoices_in_batches_and_writes_the_outbox(): void
    {
        $invoices = InMemoryInvoiceRepository::withPending(1, 2, 3, 4, 5);
        $outbox = new InMemoryOutboxRepository();
        $transactions = new RecordingTransactionManager();
        $queries = new RecordingQueryCounter(9);
        $metrics = new RecordingMetrics();

        $service = new DispatchPendingInvoices(
            $invoices,
            $outbox,
            $transactions,
            $queries,
            new FrozenClock(new \DateTimeImmutable('2026-12-01T00:00:00Z')),
            new FakeIdGenerator(),
            $metrics,
        );

        $report = $service->execute($this->options(2));

        self::assertSame(5, $report->claimed);
        self::assertSame(3, $report->batches);
        self::assertSame(9, $report->queries);
        self::assertSame(0, $report->finalPending);
        self::assertSame(2, $report->batchSize);
        self::assertSame(0, $report->deadlockRetries);

        self::assertSame(1, $transactions->prepareCalls);
        self::assertSame([300], $invoices->recoverCalls);
        self::assertSame(1, $queries->starts);
        self::assertSame(1, $queries->stops);

        self::assertSame(1, $invoices->invoices[1]['dispatch_count']);
        self::assertSame(1, $invoices->invoices[5]['dispatch_count']);
        self::assertSame('queued', $invoices->invoices[5]['status']);
        self::assertCount(5, $outbox->rows);
        self::assertCount(3, $invoices->queuedBatches);
        self::assertCount(3, array_unique(array_column($invoices->queuedBatches, 'batch_id')));
    }

    public function test_it_stops_when_there_are_no_pending_invoices(): void
    {
        $invoices = new InMemoryInvoiceRepository();
        $outbox = new InMemoryOutboxRepository();
        $transactions = new RecordingTransactionManager();

        $report = $this->service($invoices, $outbox, $transactions)
            ->execute($this->options(500));

        self::assertSame(0, $report->claimed);
        self::assertSame(0, $report->batches);
        self::assertSame(0, $report->finalPending);
        self::assertSame(1, $transactions->runs);
    }

    public function test_it_waits_and_stops_when_all_pending_rows_are_locked_by_other_workers(): void
    {
        $invoices = InMemoryInvoiceRepository::withPending(1);
        $invoices->returnNoLocks = true;
        $outbox = new InMemoryOutboxRepository();
        $transactions = new RecordingTransactionManager();

        $startedAt = microtime(true);

        $report = $this->service($invoices, $outbox, $transactions)
            ->execute($this->options(500));

        self::assertSame(0, $report->claimed);
        self::assertSame(1, $report->finalPending);
        self::assertSame(DispatchPendingInvoices::EMPTY_WAIT_ATTEMPTS, $transactions->runs);
        self::assertGreaterThanOrEqual(1.5, microtime(true) - $startedAt);
    }

    public function test_it_retries_only_real_deadlocks(): void
    {
        $invoices = InMemoryInvoiceRepository::withPending(1, 2);
        $outbox = new InMemoryOutboxRepository();
        $transactions = new RecordingTransactionManager();
        $transactions->failuresBeforeSuccess = [new ConcurrencyException('deadlock detected')];

        $report = $this->service($invoices, $outbox, $transactions)
            ->execute($this->options(2));

        self::assertSame(2, $report->claimed);
        self::assertSame(1, $report->deadlockRetries);

        // runs=3: intento que sufre el deadlock, lote que sí reclama las dos
        // facturas y sondeo final que devuelve [] para detectar el fin.
        self::assertSame(3, $transactions->runs);
    }

    public function test_non_concurrency_errors_are_not_retried(): void
    {
        $invoices = InMemoryInvoiceRepository::withPending(1);
        $outbox = new InMemoryOutboxRepository();
        $transactions = new RecordingTransactionManager();
        $transactions->failuresBeforeSuccess = [
            new \RuntimeException('Lock wait timeout exceeded; try restarting transaction'),
        ];

        try {
            $this->service($invoices, $outbox, $transactions)->execute($this->options(1));
            self::fail('A non-ConcurrencyException must not be retried.');
        } catch (\RuntimeException) {
            self::assertSame(1, $transactions->runs);
        }
    }

    public function test_affected_rows_mismatch_rolls_back_before_inserting_outbox(): void
    {
        $invoices = InMemoryInvoiceRepository::withPending(1, 2);
        $invoices->forcedAffected = 1;
        $outbox = new InMemoryOutboxRepository();

        $this->expectException(BatchConsistencyException::class);

        try {
            $this->service($invoices, $outbox, new RecordingTransactionManager())
                ->execute($this->options(2));
        } finally {
            self::assertSame([], $outbox->rows);
        }
    }

    private function service(
        InMemoryInvoiceRepository $invoices,
        InMemoryOutboxRepository $outbox,
        RecordingTransactionManager $transactions,
    ): DispatchPendingInvoices {
        return new DispatchPendingInvoices(
            $invoices,
            $outbox,
            $transactions,
            new RecordingQueryCounter(),
            new FrozenClock(new \DateTimeImmutable('2026-12-01T00:00:00Z')),
            new FakeIdGenerator(),
            new RecordingMetrics(),
        );
    }

    private function options(int $batchSize): DispatchOptions
    {
        return new DispatchOptions(
            batchSize: BatchSize::fromInt($batchSize),
            maxBatches: 0,
            recoverTimeout: ProcessingTimeout::fromSeconds(300),
            throttleMs: 0,
            workerId: 'phpunit-worker',
        );
    }
}
