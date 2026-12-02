<?php

declare(strict_types=1);

namespace App\Application\Invoices\DTO;

use App\Application\Invoices\Enums\SigningStatus;

final readonly class SigningResult
{
    /**
     * @param list<SigningInvoiceResult> $results
     */
    public function __construct(
        public string $batchId,
        public array $results,
        public int $httpStatus,
    ) {
    }

    /**
     * @return list<int>
     */
    public function invoiceIdsWithStatus(SigningStatus $status): array
    {
        $ids = [];

        foreach ($this->results as $result) {
            if ($result->status === $status) {
                $ids[] = $result->invoiceId;
            }
        }

        return $ids;
    }
}
