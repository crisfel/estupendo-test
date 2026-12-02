<?php

declare(strict_types=1);

namespace App\Application\Invoices\DTO;

use App\Domain\Invoices\ValueObjects\BatchSize;
use App\Domain\Invoices\ValueObjects\ProcessingTimeout;

final readonly class DispatchOptions
{
    public function __construct(
        public BatchSize $batchSize,
        public int $maxBatches,
        public ProcessingTimeout $recoverTimeout,
        public int $throttleMs,
        public string $workerId,
    ) {
        if ($maxBatches < 0) {
            throw new \InvalidArgumentException('max-batches cannot be negative (0 means unlimited).');
        }

        if ($throttleMs < 0) {
            throw new \InvalidArgumentException('throttle-ms cannot be negative.');
        }

        if (trim($workerId) === '') {
            throw new \InvalidArgumentException('worker-id cannot be empty.');
        }
    }
}
