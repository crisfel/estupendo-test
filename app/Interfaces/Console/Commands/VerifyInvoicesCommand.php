<?php

declare(strict_types=1);

namespace App\Interfaces\Console\Commands;

use App\Infrastructure\Invoices\Queries\InvoiceVerificationQuery;
use Illuminate\Console\Command;

final class VerifyInvoicesCommand extends Command
{
    protected $signature = 'invoices:verify
        {--expect=250000 : Total esperado de facturas}
        {--require-signed : Exige que todas las facturas estén firmadas}
        {--wait=0 : Espera máxima en segundos}
        {--json : Salida JSON}';

    protected $description = 'Verifica totales, duplicados, outbox y firmas (solo lectura)';

    public function handle(InvoiceVerificationQuery $query): int
    {
        $expect = (int) $this->option('expect');
        $waitSeconds = max(0, (int) $this->option('wait'));
        $requireSigned = (bool) $this->option('require-signed');

        if ($expect < 1) {
            $this->error('--expect must be a positive integer.');

            return self::FAILURE;
        }

        $deadline = microtime(true) + $waitSeconds;

        while (true) {
            try {
                $stats = $query->collect();
            } catch (\Throwable $exception) {
                $this->error('invoices:verify failed: '.$exception->getMessage());

                return self::FAILURE;
            }

            $ok = $this->evaluate($stats, $expect, $requireSigned);

            if ($ok || microtime(true) >= $deadline) {
                break;
            }

            usleep(2_000_000);
        }

        if ((bool) $this->option('json')) {
            $this->output->writeln(json_encode(
                ['ok' => $ok] + $stats,
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ));
        } else {
            $this->line(sprintf('ok=%s total=%d expect=%d', $ok ? 'true' : 'false', $stats['total'], $expect));
            $this->line(sprintf(
                'dispatch: sum=%d max=%d duplicates_invoice_number=%d',
                $stats['sum_dispatch_count'],
                $stats['max_dispatch_count'],
                $stats['duplicate_invoice_numbers'],
            ));
            $this->line(sprintf(
                'outbox: total=%d distinct=%d duplicates=%d',
                $stats['outbox_total'],
                $stats['outbox_distinct_invoices'],
                $stats['outbox_duplicate_invoices'],
            ));
            $this->line(sprintf(
                'signatures: signed=%d distinct=%d joined_signed=%d joined_distinct=%d '
                .'contingency_pending=%d stale_processing=%d',
                $stats['signature_signed'],
                $stats['signature_distinct_invoices'],
                $stats['signature_signed_for_invoices'],
                $stats['signature_distinct_for_invoices'],
                $stats['contingency_pending'],
                $stats['stale_processing'],
            ));

            foreach ($stats['by_status'] as $status => $total) {
                $this->line(sprintf('status[%s]=%d', $status, $total));
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Público para poder probar la regla sin ejecutar SQL.
     *
     * @param array<string, mixed> $stats
     */
    public function evaluate(array $stats, int $expect, bool $requireSigned): bool
    {
        $ok = $stats['total'] === $expect
            && $stats['sum_dispatch_count'] === $expect
            && $stats['max_dispatch_count'] <= 1
            && $stats['duplicate_invoice_numbers'] === 0
            && $stats['outbox_total'] === $expect
            && $stats['outbox_distinct_invoices'] === $expect
            && $stats['outbox_duplicate_invoices'] === 0;

        if ($requireSigned) {
            $ok = $ok
                && (($stats['by_status']['signed'] ?? 0) === $expect)
                && (($stats['signature_signed_for_invoices'] ?? 0) === $expect)
                && (($stats['signature_distinct_for_invoices'] ?? 0) === $expect);
        }

        return $ok;
    }
}
