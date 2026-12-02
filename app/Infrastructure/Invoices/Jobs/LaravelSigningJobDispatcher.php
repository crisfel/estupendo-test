<?php

declare(strict_types=1);

namespace App\Infrastructure\Invoices\Jobs;

use App\Application\Invoices\Exceptions\QueueUnavailableException;
use App\Application\Invoices\Ports\SigningJobDispatcher;

final class LaravelSigningJobDispatcher implements SigningJobDispatcher
{
    public function dispatch(string $batchId): void
    {
        try {
            SignInvoiceBatchJob::dispatch($batchId)->onQueue('signing');
        } catch (\Throwable $exception) {
            throw new QueueUnavailableException(
                'signing_queue_unavailable: '.$exception->getMessage(),
                0,
                $exception,
            );
        }
    }
}
