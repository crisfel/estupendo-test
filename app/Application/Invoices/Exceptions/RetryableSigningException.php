<?php

declare(strict_types=1);

namespace App\Application\Invoices\Exceptions;

/**
 * Fallo transitorio: conexión, timeout, 202, 429, 503 o 5xx. El job reintenta.
 */
final class RetryableSigningException extends \RuntimeException
{
}
