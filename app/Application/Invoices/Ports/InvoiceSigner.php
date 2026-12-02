<?php

declare(strict_types=1);

namespace App\Application\Invoices\Ports;

use App\Application\Invoices\DTO\SigningBatch;
use App\Application\Invoices\DTO\SigningResult;

/**
 * Cliente del microservicio FastAPI. Nunca se llama al proveedor directamente.
 */
interface InvoiceSigner
{
    /**
     * @throws \App\Application\Invoices\Exceptions\RetryableSigningException
     * @throws \App\Application\Invoices\Exceptions\PermanentSigningException
     */
    public function sign(SigningBatch $batch): SigningResult;
}
