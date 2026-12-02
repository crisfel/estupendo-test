<?php

declare(strict_types=1);

namespace App\Domain\Invoices\ValueObjects;

/**
 * Tamaño de lote de reclamo/despacho. El contrato fija el rango 1..1000.
 */
final readonly class BatchSize
{
    public const MIN = 1;
    public const MAX = 1000;

    private function __construct(private int $value)
    {
    }

    public static function fromInt(int $value): self
    {
        if ($value < self::MIN || $value > self::MAX) {
            throw new \InvalidArgumentException(sprintf(
                'BatchSize must be between %d and %d, got %d.',
                self::MIN,
                self::MAX,
                $value,
            ));
        }

        return new self($value);
    }

    public function value(): int
    {
        return $this->value;
    }
}
