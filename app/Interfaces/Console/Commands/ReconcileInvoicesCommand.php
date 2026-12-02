<?php

declare(strict_types=1);

namespace App\Interfaces\Console\Commands;

use App\Application\Invoices\UseCases\ReconcileInvoices;
use App\Domain\Invoices\ValueObjects\ProcessingTimeout;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class ReconcileInvoicesCommand extends Command
{
    protected $signature = 'invoices:reconcile
        {--watch : Ejecuta indefinidamente}
        {--interval=10 : Segundos entre pasadas en modo watch}
        {--stale-timeout=300 : Segundos para recuperar processing obsoletos}';

    protected $description = 'Reconcilia firmas, outbox y facturas atascadas (no escribe signature_requests)';

    public function handle(ReconcileInvoices $reconcile): int
    {
        try {
            $staleTimeout = ProcessingTimeout::fromSeconds((int) $this->option('stale-timeout'));
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $watch = (bool) $this->option('watch');
        $interval = max(1, (int) $this->option('interval'));

        while (true) {
            try {
                $report = $reconcile->execute($staleTimeout);

                Log::info('invoices.reconcile.completed', $report->toArray());
                $this->line(sprintf(
                    'recovered=%d signed=%d outbox_done=%d republished=%d outbox_failed=%d',
                    $report->recovered,
                    $report->signed,
                    $report->outboxDone,
                    $report->republished,
                    $report->outboxFailed,
                ));
            } catch (\Throwable $exception) {
                Log::error('invoices.reconcile.failed', ['error' => $exception->getMessage()]);

                if (! $watch) {
                    $this->error('invoices:reconcile failed: '.$exception->getMessage());

                    return self::FAILURE;
                }
            }

            if (! $watch) {
                break;
            }

            sleep($interval);
        }

        return self::SUCCESS;
    }
}
