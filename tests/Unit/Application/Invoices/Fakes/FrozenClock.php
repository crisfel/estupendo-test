<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Invoices\Fakes;

use App\Application\Invoices\Ports\Clock;

final class FrozenClock implements Clock
{
    public function __construct(private readonly \DateTimeImmutable $now)
    {
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }
}
