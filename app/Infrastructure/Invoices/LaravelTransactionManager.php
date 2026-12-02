<?php

declare(strict_types=1);

namespace App\Infrastructure\Invoices;

use App\Application\Invoices\Exceptions\ConcurrencyException;
use App\Application\Invoices\Ports\TransactionManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class LaravelTransactionManager implements TransactionManager
{
    /**
     * Un único intento: el reintento por deadlock (40001/1213) lo controla
     * DispatchPendingInvoices para poder contarlo y aplicar jitter.
     */
    public function run(callable $callback): mixed
    {
        try {
            return DB::transaction($callback, 1);
        } catch (QueryException $exception) {
            if ($this->isDeadlock($exception)) {
                throw new ConcurrencyException(
                    'Database deadlock detected; the transaction was rolled back.',
                    0,
                    $exception,
                );
            }

            throw $exception;
        }
    }

    public function prepareReadCommitted(): void
    {
        $connection = DB::connection();

        // MySQL no permite cambiar el nivel dentro de una transacción activa.
        // En pruebas con DatabaseTransactions se conserva el nivel del test.
        if ($connection->transactionLevel() > 0) {
            return;
        }

        $connection->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }

    /**
     * Solo SQLSTATE 40001 / errno 1213 o un mensaje explícito de deadlock.
     * 1205 (lock wait timeout) no se considera deadlock.
     */
    private function isDeadlock(QueryException $exception): bool
    {
        $errorInfo = $exception->errorInfo;
        $sqlState = is_array($errorInfo) ? ($errorInfo[0] ?? null) : null;
        $driverCode = is_array($errorInfo) ? ($errorInfo[1] ?? null) : null;

        if ($sqlState === '40001' || $sqlState === 40001 || $driverCode === 1213 || $driverCode === '1213') {
            return true;
        }

        $message = strtolower($exception->getMessage());

        return str_contains($message, 'deadlock found') || str_contains($message, 'deadlock detected');
    }
}
