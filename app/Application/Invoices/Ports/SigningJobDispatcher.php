<?php

declare(strict_types=1);

namespace App\Application\Invoices\Ports;

/**
 * Publica el job de firma en la cola `signing`.
 */
interface SigningJobDispatcher
{
    /**
     * @throws \App\Application\Invoices\Exceptions\QueueUnavailableException
     */
    public function dispatch(string $batchId): void;
}
