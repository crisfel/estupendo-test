<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Invoices;

use App\Infrastructure\Invoices\Persistence\MySqlInvoiceRepository;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MySqlInvoiceRepositorySqlTest extends TestCase
{
    public function test_sync_signed_clears_processing_started_at(): void
    {
        // El repositorio ejecuta el UPDATE dentro de DB::transaction(..., 3).
        // El mock debe ejecutar el callback para que la sentencia llegue al
        // affectingStatement esperado y para no alterar el contrato real.
        DB::shouldReceive('transaction')
            ->once()
            ->withArgs(static fn (callable $callback, int $attempts): bool => $attempts === 3)
            ->andReturnUsing(static fn (callable $callback): mixed => $callback());

        DB::shouldReceive('affectingStatement')
            ->once()
            ->withArgs(static function (string $sql, array $bindings): bool {
                return str_contains($sql, 'i.processing_started_at = NULL')
                    && str_contains($sql, 'i.status IN (?, ?, ?)')
                    && $bindings === ['signed', 'signed', 'processing', 'failed', 'queued'];
            })
            ->andReturn(1);

        $repository = new MySqlInvoiceRepository();

        self::assertSame(1, $repository->syncSignedFromSignatureRequests());
    }
}
