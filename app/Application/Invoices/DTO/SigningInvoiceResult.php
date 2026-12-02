<?php

declare(strict_types=1);

namespace App\Application\Invoices\DTO;

use App\Application\Invoices\Enums\SigningStatus;

final readonly class SigningInvoiceResult
{
    public function __construct(
        public int $invoiceId,
        public SigningStatus $status,
    ) {
    }
}
