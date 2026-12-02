<?php

declare(strict_types=1);

namespace App\Infrastructure\Invoices\Database;

use App\Application\Invoices\Ports\QueryCounter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/**
 * Cuenta sentencias SQL por listener de Laravel. Solo almacena un entero:
 * nunca guarda SQL, bindings ni resultados. BEGIN/COMMIT no pasan por
 * QueryExecuted, por lo que no se contabilizan.
 */
final class DatabaseQueryCounter implements QueryCounter
{
    private int $count = 0;

    private bool $listening = false;

    private bool $counting = false;

    public function start(): void
    {
        $this->count = 0;
        $this->counting = true;

        if ($this->listening) {
            return;
        }

        DB::listen(function (QueryExecuted $event): void {
            if ($this->counting) {
                $this->count++;
            }
        });

        $this->listening = true;
    }

    public function stop(): int
    {
        $this->counting = false;

        return $this->count;
    }
}
