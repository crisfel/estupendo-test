<?php

declare(strict_types=1);

namespace App\Application\Invoices\Exceptions;

/**
 * Fallo de concurrencia (deadlock) detectado por la capa de persistencia.
 * La aplicación decide el reintento acotado con jitter.
 */
final class ConcurrencyException extends \RuntimeException
{
}
