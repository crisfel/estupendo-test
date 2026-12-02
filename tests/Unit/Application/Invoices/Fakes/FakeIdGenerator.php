<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Invoices\Fakes;

use App\Application\Invoices\Ports\IdGenerator;

final class FakeIdGenerator implements IdGenerator
{
    private int $next = 1;

    /**
     * @var list<string>
     */
    public array $generated = [];

    public function generate(): string
    {
        $id = sprintf('00000000-0000-4000-8000-%012d', $this->next++);
        $this->generated[] = $id;

        return $id;
    }
}
