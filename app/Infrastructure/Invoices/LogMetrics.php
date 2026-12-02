<?php

declare(strict_types=1);

namespace App\Infrastructure\Invoices;

use App\Application\Invoices\Ports\Metrics;
use Illuminate\Support\Facades\Log;

/**
 * Métricas mínimas basadas en logs estructurados. No sustituye a Prometheus;
 * el contrato solo exige observabilidad básica en esta capa.
 */
final class LogMetrics implements Metrics
{
    public function increment(string $metric, int $value = 1, array $labels = []): void
    {
        Log::info('invoices.metric', [
            'metric' => $metric,
            'value' => $value,
            'labels' => $labels,
        ]);
    }
}
