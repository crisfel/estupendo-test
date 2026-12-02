<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Invoices\Fakes;

use App\Application\Invoices\Ports\TransactionManager;

final class RecordingTransactionManager implements TransactionManager
{
    public int $runs = 0;

    public int $prepareCalls = 0;

    /**
     * @var list<\Throwable>
     */
    public array $failuresBeforeSuccess = [];

    public function run(callable $callback): mixed
    {
        $this->runs++;

        if ($this->failuresBeforeSuccess !== []) {
            throw array_shift($this->failuresBeforeSuccess);
        }

        return $callback();
    }

    public function prepareReadCommitted(): void
    {
        $this->prepareCalls++;
    }
}
