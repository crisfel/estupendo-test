<?php

declare(strict_types=1);

namespace App\Infrastructure\Invoices\Persistence;

/**
 * El contrato exige MySQL 8.0 por SELECT ... FOR UPDATE SKIP LOCKED.
 */
final class UnsupportedEngineException extends \RuntimeException
{
    public static function forDriver(string $driver, string $command): self
    {
        return new self(sprintf(
            '%s requires MySQL 8.0 (driver "mysql"); current driver is "%s".',
            $command,
            $driver,
        ));
    }
}
