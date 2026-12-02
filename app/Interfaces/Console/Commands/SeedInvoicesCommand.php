<?php

declare(strict_types=1);

namespace App\Interfaces\Console\Commands;

use App\Infrastructure\Invoices\Seeding\InvoiceBulkSeeder;
use Illuminate\Console\Command;

final class SeedInvoicesCommand extends Command
{
    protected $signature = 'invoices:seed
        {--count=250000 : Total de facturas a generar}
        {--chunk=1000 : Filas por INSERT}
        {--if-empty : Sale con 0 solo si la tabla ya está completa; una tabla parcial siempre falla}';

    protected $description = 'Genera facturas pending deterministas por lotes (sin Eloquent)';

    public function handle(InvoiceBulkSeeder $seeder): int
    {
        $count = (int) $this->option('count');
        $chunk = (int) $this->option('chunk');
        $ifEmpty = (bool) $this->option('if-empty');

        if ($count < 1) {
            $this->error('--count must be a positive integer.');

            return self::FAILURE;
        }

        // Límite de seguridad: 5000 filas x 9 columnas queda por debajo del
        // máximo de placeholders de MySQL (65535) y del uso de memoria razonable.
        if ($chunk < 1 || $chunk > 5000) {
            $this->error('--chunk must be between 1 and 5000.');

            return self::FAILURE;
        }

        try {
            $existing = $seeder->count();
        } catch (\Throwable $exception) {
            $this->error('Cannot inspect invoices table: '.$exception->getMessage());

            return self::FAILURE;
        }

        if ($existing > $count) {
            $this->error(sprintf(
                'invoices contains %d rows, more than the expected %d. Refusing to write; no data was deleted.',
                $existing,
                $count,
            ));

            return self::FAILURE;
        }

        if ($existing === $count) {
            if ($ifEmpty) {
                $this->info(sprintf(
                    'invoices already contains the expected %d rows; --if-empty set, nothing to do.',
                    $count,
                ));

                return self::SUCCESS;
            }

            $this->error(sprintf(
                'invoices already contains the expected %d rows. Pass --if-empty to skip seeding; '
                .'no data was deleted.',
                $count,
            ));

            return self::FAILURE;
        }

        if ($existing > 0) {
            $this->error(sprintf(
                'invoices is partially seeded (%d of %d rows). Refusing to complete or skip; '
                .'no data was deleted.',
                $existing,
                $count,
            ));

            return self::FAILURE;
        }

        $bar = $this->output->createProgressBar($count);
        $bar->start();
        $previous = 0;

        try {
            $seeder->seed($count, $chunk, function (int $inserted) use ($bar, &$previous): void {
                $bar->advance($inserted - $previous);
                $previous = $inserted;
            });
        } catch (\Throwable $exception) {
            $bar->clear();
            $this->error('Seeding failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $bar->finish();
        $this->newLine(2);
        $this->info(sprintf('Inserted %d invoices (chunk=%d, seed=%d).', $count, $chunk, InvoiceBulkSeeder::DEFAULT_SEED));

        return self::SUCCESS;
    }
}
