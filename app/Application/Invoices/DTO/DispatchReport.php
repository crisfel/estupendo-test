<?php

declare(strict_types=1);

namespace App\Application\Invoices\DTO;

final readonly class DispatchReport
{
    public function __construct(
        public string $workerId,
        public int $claimed,
        public int $batches,
        public int $queries,
        public int $elapsedMs,
        public int $peakMemoryBytes,
        public int $deadlockRetries,
        public int $finalPending,
        public int $batchSize,
    ) {
    }

    /**
     * @return array<string, int|string>
     */
    public function toArray(): array
    {
        return [
            'worker_id' => $this->workerId,
            'claimed' => $this->claimed,
            'batches' => $this->batches,
            'queries' => $this->queries,
            'elapsed_ms' => $this->elapsedMs,
            'peak_memory_bytes' => $this->peakMemoryBytes,
            'deadlock_retries' => $this->deadlockRetries,
            'final_pending' => $this->finalPending,
            'batch_size' => $this->batchSize,
        ];
    }
}
