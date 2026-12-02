<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Invoices\Fakes;

use App\Application\Invoices\Ports\OutboxRepository;
use App\Domain\Invoices\ValueObjects\BatchSize;

final class InMemoryOutboxRepository implements OutboxRepository
{
    /**
     * @var list<array{invoice_id: int, batch_id: string, status: string}>
     */
    public array $rows = [];

    /**
     * @var list<array{id: int, invoice_id: int, batch_id: string, attempts: int}>
     */
    public array $lockable = [];

    /**
     * @var list<array{ids: list<int>, published_at: \DateTimeImmutable}>
     */
    public array $publishedBatches = [];

    /**
     * @var list<int>
     */
    public array $doneInvoiceIds = [];

    /**
     * @var list<int>
     */
    public array $failedInvoiceIds = [];

    public int $doneForSignedResult = 0;

    public int $republishResult = 0;

    public int $failExhaustedResult = 0;

    /**
     * @var list<int>
     */
    public array $republishAttempts = [];

    /**
     * @var list<int>
     */
    public array $failExhaustedAttempts = [];

    public function assertSupportsRowLocking(): void
    {
    }

    public function insertPending(array $invoiceIds, string $batchId, \DateTimeImmutable $availableAt): void
    {
        foreach ($invoiceIds as $invoiceId) {
            $this->rows[] = [
                'invoice_id' => $invoiceId,
                'batch_id' => $batchId,
                'status' => 'pending',
            ];
        }
    }

    public function lockPendingForPublishing(BatchSize $batchSize): array
    {
        return array_splice($this->lockable, 0, $batchSize->value());
    }

    public function markPublished(array $outboxIds, \DateTimeImmutable $publishedAt): int
    {
        $this->publishedBatches[] = ['ids' => $outboxIds, 'published_at' => $publishedAt];

        return count($outboxIds);
    }

    public function markDoneForInvoices(array $invoiceIds): int
    {
        $this->doneInvoiceIds = array_merge($this->doneInvoiceIds, $invoiceIds);

        return count($invoiceIds);
    }

    public function markFailedForInvoices(array $invoiceIds): int
    {
        $this->failedInvoiceIds = array_merge($this->failedInvoiceIds, $invoiceIds);

        return count($invoiceIds);
    }

    public function markDoneForSignedInvoices(): int
    {
        return $this->doneForSignedResult;
    }

    public function republishStale(int $maxAttempts): int
    {
        $this->republishAttempts[] = $maxAttempts;

        return $this->republishResult;
    }

    public function failExhausted(int $maxAttempts): int
    {
        $this->failExhaustedAttempts[] = $maxAttempts;

        return $this->failExhaustedResult;
    }
}
