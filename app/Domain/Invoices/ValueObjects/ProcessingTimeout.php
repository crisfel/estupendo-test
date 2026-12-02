<?php

declare(strict_types=1);

namespace App\Domain\Invoices\ValueObjects;

/**
 * Segundos tras los cuales una factura en `processing` se considera obsoleta.
 *
 * Se admite 0 para recuperar de inmediato (útil en demostraciones y pruebas);
 * los valores negativos son inválidos.
 */
final readonly class ProcessingTimeout
{
    private function __construct(private int $seconds)
    {
    }

    public static function fromSeconds(int $seconds): self
    {
        if ($seconds < 0) {
            throw new \InvalidArgumentException(sprintf('ProcessingTimeout cannot be negative, got %d.', $seconds));
        }

        return new self($seconds);
    }

    public function seconds(): int
    {
        return $this->seconds;
    }
}
