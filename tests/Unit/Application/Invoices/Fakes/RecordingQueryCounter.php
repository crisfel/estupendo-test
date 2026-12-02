<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Invoices\Fakes;

use App\Application\Invoices\Ports\QueryCounter;

final class RecordingQueryCounter implements QueryCounter
{
    public int $starts = 0;

    public int $stops = 0;

    public function __construct(private readonly int $count = 0)
    {
    }

    public function start(): void
    {
        $this->starts++;
    }

    public function stop(): int
    {
        $this->stops++;

        return $this->count;
    }
}
