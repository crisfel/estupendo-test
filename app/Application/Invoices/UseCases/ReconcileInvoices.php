<?php

declare(strict_types=1);

namespace App\Application\Invoices\UseCases;

use App\Application\Invoices\DTO\ReconcileReport;
use App\Application\Invoices\Ports\Metrics;
use App\Application\Invoices\Ports\OutboxRepository;
use App\Domain\Invoices\InvoiceRepository;
use App\Domain\Invoices\ValueObjects\ProcessingTimeout;

/**
 * invoices:reconcile. Nunca escribe en signature_requests: solo lee el
 * resultado firmado y actualiza invoices/outbox.
 */
final class ReconcileInvoices
{
    public const MAX_PUBLISH_ATTEMPTS = 10;

    public function __construct(
        private readonly InvoiceRepository $invoices,
        private readonly OutboxRepository $outbox,
        private readonly Metrics $metrics,
    ) {
    }

    public function execute(ProcessingTimeout $staleTimeout): ReconcileReport
    {
        $recovered = $this->invoices->recoverStale($staleTimeout);
        $signed = $this->invoices->syncSignedFromSignatureRequests();
        $outboxDone = $this->outbox->markDoneForSignedInvoices();
        $republished = $this->outbox->republishStale(self::MAX_PUBLISH_ATTEMPTS);
        $outboxFailed = $this->outbox->failExhausted(self::MAX_PUBLISH_ATTEMPTS);

        $report = new ReconcileReport(
            recovered: $recovered,
            signed: $signed,
            outboxDone: $outboxDone,
            republished: $republished,
            outboxFailed: $outboxFailed,
        );

        if ($recovered > 0) {
            $this->metrics->increment('invoices.reconcile.recovered', $recovered);
        }

        if ($signed > 0) {
            $this->metrics->increment('invoices.reconcile.signed', $signed);
        }

        if ($republished > 0) {
            $this->metrics->increment('invoices.reconcile.republished', $republished);
        }

        return $report;
    }
}
