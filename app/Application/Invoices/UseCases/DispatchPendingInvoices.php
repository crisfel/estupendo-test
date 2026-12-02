<?php

declare(strict_types=1);

namespace App\Application\Invoices\UseCases;

use App\Application\Invoices\DTO\ClaimedBatch;
use App\Application\Invoices\DTO\DispatchOptions;
use App\Application\Invoices\DTO\DispatchReport;
use App\Application\Invoices\Exceptions\BatchConsistencyException;
use App\Application\Invoices\Exceptions\ConcurrencyException;
use App\Application\Invoices\Ports\Clock;
use App\Application\Invoices\Ports\IdGenerator;
use App\Application\Invoices\Ports\Metrics;
use App\Application\Invoices\Ports\OutboxRepository;
use App\Application\Invoices\Ports\QueryCounter;
use App\Application\Invoices\Ports\TransactionManager;
use App\Domain\Invoices\InvoiceRepository;
use App\Domain\Invoices\ValueObjects\ClaimToken;

/**
 * invoices:dispatch. No llama a Redis ni a FastAPI: reclama facturas pending
 * y escribe el outbox MySQL en la misma transacción.
 */
final class DispatchPendingInvoices
{
    public const EMPTY_WAIT_ATTEMPTS = 20;

    private const EMPTY_WAIT_MICROSECONDS = 100_000;

    private const MAX_DEADLOCK_RETRIES = 5;

    public function __construct(
        private readonly InvoiceRepository $invoices,
        private readonly OutboxRepository $outbox,
        private readonly TransactionManager $transactions,
        private readonly QueryCounter $queries,
        private readonly Clock $clock,
        private readonly IdGenerator $ids,
        private readonly Metrics $metrics,
    ) {
    }

    /**
     * @throws \Throwable
     */
    public function execute(DispatchOptions $options): DispatchReport
    {
        $startedAt = hrtime(true);
        $queries = 0;

        $this->invoices->assertSupportsRowLocking();

        // La recuperación inicial queda fuera del contador, como el conteo final.
        $this->invoices->recoverStale($options->recoverTimeout);

        // El contador incluye SET SESSION (1 sola vez) y las 3 sentencias por
        // lote: SELECT ... FOR UPDATE SKIP LOCKED + UPDATE + INSERT del outbox.
        // BEGIN/COMMIT no pasan por DB::listen.
        $this->queries->start();

        $claimed = 0;
        $batches = 0;
        $deadlockRetries = 0;

        try {
            $this->transactions->prepareReadCommitted();

            $emptyWaits = 0;

            while ($options->maxBatches === 0 || $batches < $options->maxBatches) {
                $batch = $this->claim($options, $deadlockRetries);

                if (! $batch instanceof ClaimedBatch) {
                    // Sin ids reclamables: si no quedan pendientes, terminamos;
                    // si quedan (bloqueados por otro worker), esperamos y reintentamos.
                    if ($this->invoices->countPending() === 0) {
                        break;
                    }

                    $emptyWaits++;

                    if ($emptyWaits >= self::EMPTY_WAIT_ATTEMPTS) {
                        break;
                    }

                    usleep(self::EMPTY_WAIT_MICROSECONDS);

                    continue;
                }

                $emptyWaits = 0;
                $claimed += $batch->count();
                $batches++;

                if ($options->throttleMs > 0) {
                    usleep($options->throttleMs * 1000);
                }
            }
        } finally {
            $queries = $this->queries->stop();
        }

        // El conteo final queda fuera del contador, como indica el contrato.
        $finalPending = $this->invoices->countPending();
        $elapsedMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        $report = new DispatchReport(
            workerId: $options->workerId,
            claimed: $claimed,
            batches: $batches,
            queries: $queries,
            elapsedMs: $elapsedMs,
            peakMemoryBytes: (int) memory_get_peak_usage(true),
            deadlockRetries: $deadlockRetries,
            finalPending: $finalPending,
            batchSize: $options->batchSize->value(),
        );

        $this->metrics->increment('invoices.dispatch.claimed', $claimed, ['worker' => $options->workerId]);
        $this->metrics->increment('invoices.dispatch.batches', $batches, ['worker' => $options->workerId]);

        if ($deadlockRetries > 0) {
            $this->metrics->increment('invoices.dispatch.deadlock_retries', $deadlockRetries, [
                'worker' => $options->workerId,
            ]);
        }

        return $report;
    }

    /**
     * Reclama un lote y escribe el outbox en una única transacción.
     *
     * Reintenta solo deadlocks reales (SQLSTATE 40001 / errno 1213) con jitter
     * acotado; cualquier otro error se propaga sin ocultarse.
     */
    private function claim(DispatchOptions $options, int &$deadlockRetries): ?ClaimedBatch
    {
        $attempt = 0;

        while (true) {
            try {
                /** @var mixed $result */
                $result = $this->transactions->run(function () use ($options): ?ClaimedBatch {
                    $invoiceIds = $this->invoices->lockPendingIds($options->batchSize);

                    if ($invoiceIds === []) {
                        return null;
                    }

                    $batchId = $this->ids->generate();
                    $claimToken = ClaimToken::generate();
                    $now = $this->clock->now();

                    $affected = $this->invoices->markQueued($invoiceIds, $claimToken, $batchId, $now);

                    if ($affected !== count($invoiceIds)) {
                        throw new BatchConsistencyException(sprintf(
                            'Claimed %d invoice ids but updated %d rows; rolling back.',
                            count($invoiceIds),
                            $affected,
                        ));
                    }

                    $this->outbox->insertPending($invoiceIds, $batchId, $now);

                    return new ClaimedBatch($batchId, $invoiceIds);
                });

                return $result instanceof ClaimedBatch ? $result : null;
            } catch (ConcurrencyException $exception) {
                if ($attempt >= self::MAX_DEADLOCK_RETRIES) {
                    throw $exception;
                }

                $attempt++;
                $deadlockRetries++;
                $this->backoffAfterDeadlock($attempt);
            }
        }
    }

    private function backoffAfterDeadlock(int $attempt): void
    {
        $capMilliseconds = min(250, 10 * (2 ** ($attempt - 1)));

        usleep(random_int(0, $capMilliseconds) * 1000);
    }
}
