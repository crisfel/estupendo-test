<?php

declare(strict_types=1);

namespace App\Application\Invoices\UseCases;

use App\Application\Invoices\Exceptions\BatchConsistencyException;
use App\Application\Invoices\Ports\Clock;
use App\Application\Invoices\Ports\OutboxRepository;
use App\Application\Invoices\Ports\SigningJobDispatcher;
use App\Application\Invoices\Ports\TransactionManager;
use App\Domain\Invoices\ValueObjects\BatchSize;

/**
 * invoices:relay-outbox. Publica un job por batch_id y marca el outbox como
 * published en la misma transacción. Si la cola falla, la transacción hace
 * rollback y el outbox permanece pending.
 */
final class RelayOutbox
{
    public function __construct(
        private readonly OutboxRepository $outbox,
        private readonly TransactionManager $transactions,
        private readonly SigningJobDispatcher $jobs,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return int filas de outbox publicadas en esta pasada
     *
     * @throws \App\Application\Invoices\Exceptions\QueueUnavailableException
     */
    public function relayOnce(BatchSize $batchSize): int
    {
        $this->outbox->assertSupportsRowLocking();

        /** @var mixed $published */
        $published = $this->transactions->run(function () use ($batchSize): int {
            $rows = $this->outbox->lockPendingForPublishing($batchSize);

            if ($rows === []) {
                return 0;
            }

            /** @var array<string, list<int>> $grouped */
            $grouped = [];

            foreach ($rows as $row) {
                $grouped[$row['batch_id']][] = $row['id'];
            }

            foreach ($grouped as $batchId => $outboxIds) {
                $this->jobs->dispatch($batchId);

                $affected = $this->outbox->markPublished($outboxIds, $this->clock->now());

                if ($affected !== count($outboxIds)) {
                    throw new BatchConsistencyException(sprintf(
                        'Locked %d outbox rows for batch %s but marked %d as published.',
                        count($outboxIds),
                        $batchId,
                        $affected,
                    ));
                }
            }

            return count($rows);
        });

        return is_int($published) ? $published : 0;
    }
}
