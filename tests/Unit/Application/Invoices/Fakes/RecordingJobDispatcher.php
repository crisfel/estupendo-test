<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Invoices\Fakes;

use App\Application\Invoices\Ports\SigningJobDispatcher;

final class RecordingJobDispatcher implements SigningJobDispatcher
{
    /**
     * @var list<string>
     */
    public array $batchIds = [];

    public ?\Throwable $failure = null;

    public function dispatch(string $batchId): void
    {
        if ($this->failure !== null) {
            throw $this->failure;
        }

        $this->batchIds[] = $batchId;
    }
}
