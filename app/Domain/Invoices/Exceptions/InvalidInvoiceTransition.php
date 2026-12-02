<?php

declare(strict_types=1);

namespace App\Domain\Invoices\Exceptions;

use App\Domain\Invoices\InvoiceStatus;

final class InvalidInvoiceTransition extends \DomainException
{
    public static function between(InvoiceStatus $from, InvoiceStatus $to): self
    {
        return new self(sprintf(
            'Invalid invoice status transition: "%s" -> "%s".',
            $from->value,
            $to->value,
        ));
    }
}
