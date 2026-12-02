<?php

declare(strict_types=1);

namespace App\Application\Invoices\DTO;

final readonly class SigningInvoice
{
    public function __construct(
        public int $invoiceId,
        public string $invoiceNumber,
        public string $customerTaxId,
        public string $amount,
        public string $currency,
        public string $issuedAt,
    ) {
        if ($invoiceId <= 0) {
            throw new \InvalidArgumentException('invoice_id must be positive.');
        }

        if (trim($invoiceNumber) === '' || mb_strlen($invoiceNumber) > 64) {
            throw new \InvalidArgumentException('invoice_number must be non-empty and at most 64 characters.');
        }

        if (trim($customerTaxId) === '' || mb_strlen($customerTaxId) > 32) {
            throw new \InvalidArgumentException('customer_tax_id must be non-empty and at most 32 characters.');
        }

        if (preg_match('/^(?:0|[1-9]\d{0,12})\.\d{2}$/', $amount) !== 1
            || (int) str_replace('.', '', $amount) <= 0
        ) {
            throw new \InvalidArgumentException('amount must be DECIMAL(15,2) and greater than zero.');
        }

        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new \InvalidArgumentException('currency must be an ISO-4217 uppercase code.');
        }

        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $issuedAt, new \DateTimeZone('UTC'));

        if ($parsed === false || $parsed->format('Y-m-d\TH:i:s\Z') !== $issuedAt) {
            throw new \InvalidArgumentException('issued_at must be an ISO-8601 UTC timestamp (e.g. 2026-12-01T00:00:00Z).');
        }
    }

    /**
     * @return array<string, int|string>
     */
    public function toArray(): array
    {
        return [
            'invoice_id' => $this->invoiceId,
            'invoice_number' => $this->invoiceNumber,
            'customer_tax_id' => $this->customerTaxId,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'issued_at' => $this->issuedAt,
        ];
    }
}
