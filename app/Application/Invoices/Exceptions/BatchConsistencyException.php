<?php

declare(strict_types=1);

namespace App\Application\Invoices\Exceptions;

/**
 * Se esperaba afectar exactamente N filas y el motor afectó otra cantidad.
 * Se lanza dentro de la transacción para forzar rollback.
 */
final class BatchConsistencyException extends \RuntimeException
{
}
