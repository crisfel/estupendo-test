<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Invoices\Fakes;

use App\Application\Invoices\DTO\SigningBatch;
use App\Application\Invoices\DTO\SigningInvoiceResult;
use App\Application\Invoices\DTO\SigningResult;
use App\Application\Invoices\Enums\SigningStatus;
use App\Application\Invoices\Ports\InvoiceSigner;

final class FakeInvoiceSigner implements InvoiceSigner
{
    /**
     * @var list<SigningBatch>
     */
    public array $batches = [];

    /**
     * @var callable(SigningBatch): SigningResult
     */
    public $responder;

    public function __construct(?callable $responder = null)
    {
        $this->responder = $responder ?? static function (SigningBatch $batch): SigningResult {
            $results = [];

            foreach ($batch->invoices as $invoice) {
                $results[] = new SigningInvoiceResult($invoice->invoiceId, SigningStatus::Signed);
            }

            return new SigningResult($batch->batchId, $results, 200);
        };
    }

    public function sign(SigningBatch $batch): SigningResult
    {
        $this->batches[] = $batch;

        return ($this->responder)($batch);
    }
}
