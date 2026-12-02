<?php

declare(strict_types=1);

namespace Tests\Unit\Interfaces\Console\Commands;

use App\Interfaces\Console\Commands\VerifyInvoicesCommand;
use Tests\TestCase;

final class VerifyInvoicesCommandTest extends TestCase
{
    public function test_require_signed_accepts_matching_counters(): void
    {
        $command = $this->app->make(VerifyInvoicesCommand::class);

        self::assertTrue($command->evaluate($this->stats(), 250000, true));
    }

    public function test_require_signed_rejects_signature_counters_below_expect(): void
    {
        $command = $this->app->make(VerifyInvoicesCommand::class);

        $stats = $this->stats();
        $stats['signature_signed_for_invoices'] = 249999;

        self::assertFalse($command->evaluate($stats, 250000, true));

        $stats = $this->stats();
        $stats['signature_distinct_for_invoices'] = 249999;

        self::assertFalse($command->evaluate($stats, 250000, true));
    }

    public function test_without_require_signed_the_signature_counters_are_not_required(): void
    {
        $command = $this->app->make(VerifyInvoicesCommand::class);

        $stats = $this->stats();
        $stats['signature_signed_for_invoices'] = 0;
        $stats['signature_distinct_for_invoices'] = 0;

        self::assertTrue($command->evaluate($stats, 250000, false));
    }

    /**
     * @return array<string, mixed>
     */
    private function stats(): array
    {
        return [
            'total' => 250000,
            'by_status' => ['signed' => 250000],
            'sum_dispatch_count' => 250000,
            'max_dispatch_count' => 1,
            'duplicate_invoice_numbers' => 0,
            'outbox_total' => 250000,
            'outbox_distinct_invoices' => 250000,
            'outbox_duplicate_invoices' => 0,
            'signature_signed' => 250000,
            'signature_distinct_invoices' => 250000,
            'signature_signed_for_invoices' => 250000,
            'signature_distinct_for_invoices' => 250000,
            'contingency_pending' => 0,
            'stale_processing' => 0,
        ];
    }
}
