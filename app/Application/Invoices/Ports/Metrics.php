<?php

declare(strict_types=1);

namespace App\Application\Invoices\Ports;

/**
 * Métricas de aplicación sin acoplar los casos de uso a un backend concreto.
 */
interface Metrics
{
    /**
     * @param array<string, int|string> $labels
     */
    public function increment(string $metric, int $value = 1, array $labels = []): void;
}
