<?php

declare(strict_types=1);

namespace App\Application\Invoices\Enums;

/**
 * Estados por factura devueltos por FastAPI en POST /api/v1/sign-invoice.
 */
enum SigningStatus: string
{
    case Signed = 'signed';
    case Contingency = 'contingency';
    case Failed = 'failed';
}
