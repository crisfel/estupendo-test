<?php

declare(strict_types=1);

namespace App\Application\Invoices\Ports;

/**
 * Generador de identificadores de lote. La aplicación no depende de Str/UUID.
 */
interface IdGenerator
{
    public function generate(): string;
}
