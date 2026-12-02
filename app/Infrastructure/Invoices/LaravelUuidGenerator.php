<?php

declare(strict_types=1);

namespace App\Infrastructure\Invoices;

use App\Application\Invoices\Ports\IdGenerator;
use Illuminate\Support\Str;

final class LaravelUuidGenerator implements IdGenerator
{
    public function generate(): string
    {
        return Str::uuid()->toString();
    }
}
