<?php

declare(strict_types=1);

namespace App\Application\Invoices\UseCases;

use App\Application\Invoices\Ports\Metrics;
use App\Domain\Invoices\InvoiceRepository;
use App\Domain\Invoices\ValueObjects\ProcessingTimeout;

final class RecoverStaleInvoices
{
    public function __construct(
        private readonly InvoiceRepository $invoices,
        private readonly Metrics $metrics,
    ) {
    }

    public function execute(ProcessingTimeout $timeout): int
    {
        $recovered = $this->invoices->recoverStale($timeout);

        if ($recovered > 0) {
            $this->metrics->increment('invoices.recovered_stale', $recovered);
        }

        return $recovered;
    }
}
