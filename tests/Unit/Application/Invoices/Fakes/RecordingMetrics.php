<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Invoices\Fakes;

use App\Application\Invoices\Ports\Metrics;

final class RecordingMetrics implements Metrics
{
    /**
     * @var list<array{metric: string, value: int, labels: array<string, int|string>}>
     */
    public array $increments = [];

    public function increment(string $metric, int $value = 1, array $labels = []): void
    {
        $this->increments[] = [
            'metric' => $metric,
            'value' => $value,
            'labels' => $labels,
        ];
    }
}
