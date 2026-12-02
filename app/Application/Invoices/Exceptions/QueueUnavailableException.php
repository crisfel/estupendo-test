<?php

declare(strict_types=1);

namespace App\Application\Invoices\Exceptions;

/**
 * La cola `signing` no está disponible (por ejemplo, Redis caído).
 */
final class QueueUnavailableException extends \RuntimeException
{
}
