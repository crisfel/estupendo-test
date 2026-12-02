<?php

declare(strict_types=1);

namespace App\Interfaces\Console\Commands;

use App\Application\Invoices\UseCases\RecoverStaleInvoices;
use App\Domain\Invoices\ValueObjects\ProcessingTimeout;
use Illuminate\Console\Command;

final class RecoverStaleInvoicesCommand extends Command
{
    protected $signature = 'invoices:recover-stale
        {--timeout=300 : Segundos tras los cuales processing se considera obsoleto}';

    protected $description = 'Devuelve a queued las facturas processing atascadas';

    public function handle(RecoverStaleInvoices $recover): int
    {
        try {
            $timeout = ProcessingTimeout::fromSeconds((int) $this->option('timeout'));
            $recovered = $recover->execute($timeout);
        } catch (\Throwable $exception) {
            $this->error('invoices:recover-stale failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Recovered %d stale processing invoices.', $recovered));

        return self::SUCCESS;
    }
}
