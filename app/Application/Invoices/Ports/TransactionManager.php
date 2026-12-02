<?php

declare(strict_types=1);

namespace App\Application\Invoices\Ports;

/**
 * Frontera transaccional. La implementación Laravel usa DB::transaction con
 * un único intento y traduce los deadlocks reales (40001/1213) a
 * ConcurrencyException; la aplicación decide el reintento acotado.
 */
interface TransactionManager
{
    public function run(callable $callback): mixed;

    /**
     * Ajusta la sesión a READ COMMITTED una vez por conexión.
     *
     * Si ya hay una transacción abierta (por ejemplo, pruebas con
     * DatabaseTransactions) no puede cambiarse el nivel y se conserva el actual.
     */
    public function prepareReadCommitted(): void;
}
