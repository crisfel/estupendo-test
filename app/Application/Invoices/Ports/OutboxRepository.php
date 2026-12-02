<?php

declare(strict_types=1);

namespace App\Application\Invoices\Ports;

use App\Domain\Invoices\ValueObjects\BatchSize;

/**
 * Outbox transaccional (MySQL). Es la fuente de verdad del despacho:
 * invoice:dispatch nunca habla con Redis ni con FastAPI.
 */
interface OutboxRepository
{
    public function assertSupportsRowLocking(): void;

    /**
     * @param list<int> $invoiceIds
     */
    public function insertPending(array $invoiceIds, string $batchId, \DateTimeImmutable $availableAt): void;

    /**
     * SELECT ... WHERE status='pending' AND available_at <= NOW(3)
     * ORDER BY id LIMIT ? FOR UPDATE SKIP LOCKED.
     *
     * @return list<array{id: int, invoice_id: int, batch_id: string, attempts: int}>
     */
    public function lockPendingForPublishing(BatchSize $batchSize): array;

    /**
     * @param list<int> $outboxIds
     */
    public function markPublished(array $outboxIds, \DateTimeImmutable $publishedAt): int;

    /**
     * Marca done el outbox de las facturas indicadas.
     *
     * @param list<int> $invoiceIds
     */
    public function markDoneForInvoices(array $invoiceIds): int;

    /**
     * Marca failed el outbox de las facturas indicadas (fallo permanente).
     *
     * @param list<int> $invoiceIds
     */
    public function markFailedForInvoices(array $invoiceIds): int;

    /**
     * Marca done el outbox de todas las facturas en estado signed.
     */
    public function markDoneForSignedInvoices(): int;

    /**
     * Re-publica outbox `published` con published_at < NOW(3) - INTERVAL 5 MINUTE
     * cuya factura no está firmada, incrementando attempts.
     */
    public function republishStale(int $maxAttempts): int;

    /**
     * Marca failed el outbox re-publicado que agotó los intentos.
     */
    public function failExhausted(int $maxAttempts): int;
}
