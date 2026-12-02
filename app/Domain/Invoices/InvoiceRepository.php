<?php

declare(strict_types=1);

namespace App\Domain\Invoices;

use App\Domain\Invoices\ValueObjects\BatchSize;
use App\Domain\Invoices\ValueObjects\ClaimToken;
use App\Domain\Invoices\ValueObjects\ProcessingTimeout;

/**
 * Puerto de persistencia por lotes de facturas.
 *
 * Devuelve arrays/ids, no agregados hidratados: el requisito de 32 MB y
 * ~3 consultas por lote exige SQL masivo sin Eloquent ni colecciones de
 * 250.000 elementos. El agregado Invoice queda para invariantes y flujos
 * individuales.
 */
interface InvoiceRepository
{
    /**
     * Falla de forma explícita si el motor no soporta SELECT ... SKIP LOCKED.
     */
    public function assertSupportsRowLocking(): void;

    /**
     * SELECT id ... WHERE status='pending' ORDER BY id LIMIT ? FOR UPDATE SKIP LOCKED.
     *
     * @return list<int>
     */
    public function lockPendingIds(BatchSize $batchSize): array;

    /**
     * pending -> queued con claim_token, batch_id y dispatch_count+1.
     *
     * @param list<int> $invoiceIds
     */
    public function markQueued(
        array $invoiceIds,
        ClaimToken $claimToken,
        string $batchId,
        \DateTimeImmutable $queuedAt,
    ): int;

    public function countPending(): int;

    /**
     * processing obsoletos -> queued, limpiando processing_started_at.
     */
    public function recoverStale(ProcessingTimeout $timeout): int;

    /**
     * Facturas que el job puede firmar (queued|processing), ordenadas por id.
     *
     * @return list<array{
     *     id: int,
     *     invoice_number: string,
     *     customer_tax_id: string,
     *     amount: string,
     *     currency: string,
     *     issued_at: string
     * }>
     */
    public function findSignableByBatch(string $batchId): array;

    /**
     * Reclama las facturas del lote y devuelve solo los IDs realmente
     * transicionados a processing. Debe ejecutarse en una transacción con
     * bloqueo de las filas.
     *
     * @param list<int> $invoiceIds
     *
     * @return list<int>
     */
    public function markProcessing(
        array $invoiceIds,
        string $batchId,
        ClaimToken $claimToken,
        \DateTimeImmutable $startedAt,
    ): array;

    /**
     * Firma solo las facturas que siguen en processing y cuyo claim_token
     * coincide. Devuelve los IDs realmente firmados.
     *
     * @param list<int> $invoiceIds
     *
     * @return list<int>
     */
    public function markSigned(array $invoiceIds, ClaimToken $claimToken, \DateTimeImmutable $signedAt): array;

    /**
     * Marca failed solo las facturas que siguen en processing y cuyo
     * claim_token coincide. Devuelve los IDs realmente marcados.
     *
     * @param list<int> $invoiceIds
     *
     * @return list<int>
     */
    public function markFailed(array $invoiceIds, ClaimToken $claimToken, string $error): array;

    /**
     * Reconciliación: copia el estado firmado desde signature_requests.
     * Nunca escribe en signature_requests.
     */
    public function syncSignedFromSignatureRequests(): int;
}
