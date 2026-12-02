<?php

declare(strict_types=1);

namespace App\Application\Invoices\DTO;

final readonly class ClaimedBatch
{
    /**
     * @param list<int> $invoiceIds
     */
    public function __construct(
        public string $batchId,
        public array $invoiceIds,
    ) {
        foreach ($invoiceIds as $invoiceId) {
            if (! is_int($invoiceId) || $invoiceId <= 0) {
                throw new \InvalidArgumentException('ClaimedBatch only accepts positive integer invoice ids.');
            }
        }
    }

    public function count(): int
    {
        return count($this->invoiceIds);
    }

    public function isEmpty(): bool
    {
        return $this->invoiceIds === [];
    }
}
