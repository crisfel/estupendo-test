<?php

declare(strict_types=1);

namespace App\Infrastructure\Invoices\Seeding;

use App\Domain\Invoices\InvoiceStatus;
use Illuminate\Support\Facades\DB;

/**
 * Genera las 250.000 facturas pending de forma determinista y por lotes.
 * Sin Eloquent y sin mantener 250.000 arrays en memoria.
 */
final class InvoiceBulkSeeder
{
    public const DEFAULT_SEED = 20261201;

    private const BASE_ISSUED_AT = 1767225600; // 2026-01-01T00:00:00Z

    private const SECONDS_PER_YEAR = 31536000;

    public function count(): int
    {
        return (int) DB::table('invoices')->count();
    }

    /**
     * @param callable(int, int): void|null $onChunk recibe (insertadas, total)
     *
     * @return int filas insertadas
     */
    public function seed(int $count, int $chunkSize, ?callable $onChunk = null): int
    {
        mt_srand(self::DEFAULT_SEED);

        $inserted = 0;

        for ($offset = 1; $offset <= $count; $offset += $chunkSize) {
            $upper = min($count, $offset + $chunkSize - 1);
            $rows = [];

            for ($sequence = $offset; $sequence <= $upper; $sequence++) {
                $cents = mt_rand(100000, 99999999);

                $rows[] = [
                    'invoice_number' => sprintf('INV-2026-%09d', $sequence),
                    'customer_tax_id' => sprintf('NIT-%09d', mt_rand(1, 999999999)),
                    'amount' => sprintf('%d.%02d', intdiv($cents, 100), $cents % 100),
                    'currency' => 'COP',
                    'issued_at' => gmdate(
                        'Y-m-d H:i:s',
                        self::BASE_ISSUED_AT + (($sequence * 37) % self::SECONDS_PER_YEAR),
                    ),
                    'status' => InvoiceStatus::Pending->value,
                    'dispatch_count' => 0,
                ];
            }

            DB::table('invoices')->insert($rows);

            $inserted += count($rows);

            if ($onChunk !== null) {
                $onChunk($inserted, $count);
            }
        }

        return $inserted;
    }
}
