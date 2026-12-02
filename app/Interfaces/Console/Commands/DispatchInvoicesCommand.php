<?php

declare(strict_types=1);

namespace App\Interfaces\Console\Commands;

use App\Application\Invoices\DTO\DispatchOptions;
use App\Application\Invoices\UseCases\DispatchPendingInvoices;
use App\Domain\Invoices\ValueObjects\BatchSize;
use App\Domain\Invoices\ValueObjects\ProcessingTimeout;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class DispatchInvoicesCommand extends Command
{
    protected $signature = 'invoices:dispatch
        {--batch=500 : Facturas por lote (1..1000)}
        {--max-batches=0 : Máximo de lotes; 0 = sin límite}
        {--recover-timeout=300 : Segundos para recuperar processing obsoletos}
        {--throttle-ms=0 : Pausa entre lotes en milisegundos}
        {--worker-id= : Identificador del worker}
        {--json : Salida JSON}';

    protected $description = 'Reclama facturas pending y escribe el outbox MySQL (sin Redis ni FastAPI)';

    public function handle(DispatchPendingInvoices $dispatch): int
    {
        try {
            $workerId = trim((string) $this->option('worker-id'));

            if ($workerId === '') {
                $host = gethostname();

                $workerId = ($host === false || $host === '' ? 'worker' : $host).':'.getmypid();
            }

            $options = new DispatchOptions(
                batchSize: BatchSize::fromInt((int) $this->option('batch')),
                maxBatches: (int) $this->option('max-batches'),
                recoverTimeout: ProcessingTimeout::fromSeconds((int) $this->option('recover-timeout')),
                throttleMs: (int) $this->option('throttle-ms'),
                workerId: $workerId,
            );

            $report = $dispatch->execute($options);
        } catch (\Throwable $exception) {
            $this->error('invoices:dispatch failed: '.$exception->getMessage());

            Log::error('invoices.dispatch.failed', [
                'error' => $exception->getMessage(),
            ]);

            return self::FAILURE;
        }

        if ((bool) $this->option('json')) {
            $this->output->writeln(json_encode(
                $report->toArray(),
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ));
        } else {
            $this->line(sprintf(
                'worker=%s claimed=%d batches=%d queries=%d elapsed_ms=%d peak_memory_bytes=%d '
                .'deadlock_retries=%d final_pending=%d batch_size=%d',
                $report->workerId,
                $report->claimed,
                $report->batches,
                $report->queries,
                $report->elapsedMs,
                $report->peakMemoryBytes,
                $report->deadlockRetries,
                $report->finalPending,
                $report->batchSize,
            ));
        }

        Log::info('invoices.dispatch.completed', $report->toArray());

        return self::SUCCESS;
    }
}
