<?php

declare(strict_types=1);

namespace App\Application\Invoices\Ports;

interface Clock
{
    public function now(): \DateTimeImmutable;
}
