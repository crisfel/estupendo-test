<?php

declare(strict_types=1);

namespace App\Application\Invoices\Exceptions;

/**
 * Fallo permanente (400/422/4xx de validación, respuesta ilegible o
 * inconsistente). No debe reintentarse indefinidamente.
 */
final class PermanentSigningException extends \RuntimeException
{
}
