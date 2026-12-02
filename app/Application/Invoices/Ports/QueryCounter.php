<?php

declare(strict_types=1);

namespace App\Application\Invoices\Ports;

/**
 * Contador de sentencias SQL emitidas por la conexión por defecto.
 *
 * La implementación usa DB::listen y solo guarda un entero: no almacena SQL,
 * bindings ni resultados. BEGIN/COMMIT no pasan por el listener.
 */
interface QueryCounter
{
    public function start(): void;

    public function stop(): int;
}
