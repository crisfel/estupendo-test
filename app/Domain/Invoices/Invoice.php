<?php

declare(strict_types=1);

namespace App\Domain\Invoices;

use App\Domain\Invoices\ValueObjects\ClaimToken;
use App\Domain\Invoices\ValueObjects\InvoiceId;

/**
 * Agregado Invoice: invariantes de una factura individual.
 *
 * El procesamiento masivo (250.000 filas) NO hidrata este agregado: usa SQL
 * por lotes en la infraestructura. El agregado documenta y protege la máquina
 * de estados y las invariantes de una factura, y queda disponible para flujos
 * individuales futuros sin acoplar la aplicación a Eloquent.
 */
final class Invoice
{
    private const MAX_DISPATCH_COUNT = 255;
    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private function __construct(
        private readonly InvoiceId $id,
        private readonly string $invoiceNumber,
        private readonly string $customerTaxId,
        private readonly string $amount,
        private readonly string $currency,
        private readonly \DateTimeImmutable $issuedAt,
        private InvoiceStatus $status,
        private int $dispatchCount,
        private ?ClaimToken $claimToken,
        private ?string $batchId,
        private ?\DateTimeImmutable $queuedAt,
        private ?\DateTimeImmutable $processingStartedAt,
        private ?\DateTimeImmutable $signedAt,
        private ?string $lastError,
    ) {
        self::assertInvoiceNumber($invoiceNumber);
        self::assertCustomerTaxId($customerTaxId);
        self::assertAmount($amount);
        self::assertCurrency($currency);
        self::assertDispatchCount($dispatchCount);
        self::assertBatchId($batchId);
        self::assertLastError($lastError);
    }

    public static function pending(
        InvoiceId $id,
        string $invoiceNumber,
        string $customerTaxId,
        string $amount,
        string $currency,
        \DateTimeImmutable $issuedAt,
    ): self {
        return new self(
            $id,
            $invoiceNumber,
            $customerTaxId,
            $amount,
            $currency,
            $issuedAt,
            InvoiceStatus::Pending,
            0,
            null,
            null,
            null,
            null,
            null,
            null,
        );
    }

    /**
     * Reconstruye el agregado desde persistencia sin ejecutar transiciones.
     */
    public static function reconstitute(
        InvoiceId $id,
        string $invoiceNumber,
        string $customerTaxId,
        string $amount,
        string $currency,
        \DateTimeImmutable $issuedAt,
        InvoiceStatus $status,
        int $dispatchCount,
        ?ClaimToken $claimToken,
        ?string $batchId,
        ?\DateTimeImmutable $queuedAt,
        ?\DateTimeImmutable $processingStartedAt,
        ?\DateTimeImmutable $signedAt,
        ?string $lastError,
    ): self {
        return new self(
            $id,
            $invoiceNumber,
            $customerTaxId,
            $amount,
            $currency,
            $issuedAt,
            $status,
            $dispatchCount,
            $claimToken,
            $batchId,
            $queuedAt,
            $processingStartedAt,
            $signedAt,
            $lastError,
        );
    }

    /**
     * pending -> queued. La ejecuta invoices:dispatch; incrementa dispatch_count.
     */
    public function queue(ClaimToken $claimToken, string $batchId, \DateTimeImmutable $at): void
    {
        if ($this->dispatchCount >= self::MAX_DISPATCH_COUNT) {
            throw new \DomainException('dispatch_count would overflow TINYINT UNSIGNED.');
        }

        $this->status = $this->status->transitionTo(InvoiceStatus::Queued);
        $this->dispatchCount++;
        $this->claimToken = $claimToken;
        $this->batchId = $batchId;
        $this->queuedAt = $at;
        $this->processingStartedAt = null;
        $this->signedAt = null;
        $this->lastError = null;
    }

    /**
     * queued -> processing. La ejecuta SignInvoiceBatchJob al reclamar el lote.
     */
    public function startProcessing(ClaimToken $claimToken, string $batchId, \DateTimeImmutable $at): void
    {
        $this->status = $this->status->transitionTo(InvoiceStatus::Processing);
        $this->claimToken = $claimToken;
        $this->batchId = $batchId;
        $this->processingStartedAt = $at;
        $this->lastError = null;
    }

    /**
     * processing -> queued. Recuperación de `processing` obsoletos.
     *
     * Igual que el SQL del contrato, conserva claim_token y batch_id como
     * rastro del último reclamo y solo limpia processing_started_at.
     */
    public function release(): void
    {
        $this->status = $this->status->transitionTo(InvoiceStatus::Queued);
        $this->processingStartedAt = null;
    }

    /**
     * processing|failed -> signed.
     */
    public function markSigned(\DateTimeImmutable $at): void
    {
        $this->status = $this->status->transitionTo(InvoiceStatus::Signed);
        $this->signedAt = $at;
        $this->processingStartedAt = null;
        $this->lastError = null;
    }

    /**
     * processing -> failed.
     */
    public function markFailed(string $error): void
    {
        self::assertLastError($error);

        $this->status = $this->status->transitionTo(InvoiceStatus::Failed);
        $this->lastError = $error;
        $this->processingStartedAt = null;
    }

    public function id(): InvoiceId
    {
        return $this->id;
    }

    public function invoiceNumber(): string
    {
        return $this->invoiceNumber;
    }

    public function customerTaxId(): string
    {
        return $this->customerTaxId;
    }

    public function amount(): string
    {
        return $this->amount;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function issuedAt(): \DateTimeImmutable
    {
        return $this->issuedAt;
    }

    public function status(): InvoiceStatus
    {
        return $this->status;
    }

    public function dispatchCount(): int
    {
        return $this->dispatchCount;
    }

    public function claimToken(): ?ClaimToken
    {
        return $this->claimToken;
    }

    public function batchId(): ?string
    {
        return $this->batchId;
    }

    public function queuedAt(): ?\DateTimeImmutable
    {
        return $this->queuedAt;
    }

    public function processingStartedAt(): ?\DateTimeImmutable
    {
        return $this->processingStartedAt;
    }

    public function signedAt(): ?\DateTimeImmutable
    {
        return $this->signedAt;
    }

    public function lastError(): ?string
    {
        return $this->lastError;
    }

    private static function assertInvoiceNumber(string $value): void
    {
        if (trim($value) === '' || mb_strlen($value) > 64) {
            throw new \InvalidArgumentException('invoice_number must be non-empty and at most 64 characters.');
        }
    }

    private static function assertCustomerTaxId(string $value): void
    {
        if (trim($value) === '' || mb_strlen($value) > 32) {
            throw new \InvalidArgumentException('customer_tax_id must be non-empty and at most 32 characters.');
        }
    }

    private static function assertAmount(string $value): void
    {
        if (preg_match('/^(?:0|[1-9]\d{0,12})\.\d{2}$/', $value) !== 1) {
            throw new \InvalidArgumentException(sprintf('amount must match DECIMAL(15,2), got "%s".', $value));
        }

        if ((int) str_replace('.', '', $value) <= 0) {
            throw new \InvalidArgumentException('amount must be greater than zero.');
        }
    }

    private static function assertCurrency(string $value): void
    {
        if (preg_match('/^[A-Z]{3}$/', $value) !== 1) {
            throw new \InvalidArgumentException(sprintf('currency must be an ISO-4217 code, got "%s".', $value));
        }
    }

    private static function assertDispatchCount(int $value): void
    {
        if ($value < 0 || $value > self::MAX_DISPATCH_COUNT) {
            throw new \InvalidArgumentException('dispatch_count must fit TINYINT UNSIGNED.');
        }
    }

    private static function assertBatchId(?string $value): void
    {
        if ($value !== null && preg_match(self::UUID_PATTERN, $value) !== 1) {
            throw new \InvalidArgumentException(sprintf('batch_id must be a UUID, got "%s".', $value));
        }
    }

    private static function assertLastError(?string $value): void
    {
        if ($value === null) {
            return;
        }

        $length = mb_strlen($value);

        if ($length < 1 || $length > 500) {
            throw new \InvalidArgumentException('last_error must be between 1 and 500 characters.');
        }
    }
}
