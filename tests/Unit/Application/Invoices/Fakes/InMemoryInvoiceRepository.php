<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Invoices\Fakes;

use App\Domain\Invoices\InvoiceRepository;
use App\Domain\Invoices\ValueObjects\BatchSize;
use App\Domain\Invoices\ValueObjects\ClaimToken;
use App\Domain\Invoices\ValueObjects\ProcessingTimeout;

final class InMemoryInvoiceRepository implements InvoiceRepository
{
    /**
     * @var array<int, array{
     *     status: string,
     *     dispatch_count: int,
     *     batch_id: string|null,
     *     claim_token: string|null,
     *     last_error: string|null,
     *     invoice_number: string,
     *     customer_tax_id: string,
     *     amount: string,
     *     currency: string,
     *     issued_at: string
     * }>
     */
    public array $invoices = [];

    /**
     * @var list<int>
     */
    public array $recoverCalls = [];

    public int $recoverResult = 0;

    public int $syncResult = 0;

    /**
     * Si es true, lockPendingIds devuelve [] aunque haya pendientes
     * (simula filas bloqueadas por otro worker).
     */
    public bool $returnNoLocks = false;

    /**
     * Si es >= 0, markQueued devuelve este valor en vez de las filas reales
     * (simula una inconsistencia para comprobar el rollback).
     */
    public int $forcedAffected = -1;

    /**
     * @var list<array{ids: list<int>, batch_id: string}>
     */
    public array $queuedBatches = [];

    /**
     * @var list<array{ids: list<int>, token: string, batch_id: string}>
     */
    public array $processingBatches = [];

    /**
     * @var list<array{ids: list<int>, token: string, signed_at: \DateTimeImmutable}>
     */
    public array $signedBatches = [];

    /**
     * @var list<array{ids: list<int>, token: string, error: string}>
     */
    public array $failedBatches = [];

    /**
     * IDs con signature_requests.signed que el fake usa para simular la
     * reconciliación de una factura que quedó queued tras recoverStale.
     *
     * @var list<int>
     */
    public array $signedSignatureRequests = [];

    public static function withPending(int ...$ids): self
    {
        $repository = new self();

        foreach ($ids as $id) {
            $repository->invoices[$id] = self::row('pending', 0, null);
        }

        return $repository;
    }

    public function addInvoice(int $id, string $batchId, string $status = 'queued'): void
    {
        $row = self::row($status, 1, $batchId);
        $row['invoice_number'] = sprintf('INV-TEST-%09d', $id);
        $row['customer_tax_id'] = 'NIT-900123456';
        $row['amount'] = '1500.00';
        $row['currency'] = 'COP';
        $row['issued_at'] = '2026-12-01 00:00:00';

        $this->invoices[$id] = $row;
    }

    public function assertSupportsRowLocking(): void
    {
    }

    public function lockPendingIds(BatchSize $batchSize): array
    {
        if ($this->returnNoLocks) {
            return [];
        }

        $ids = [];

        foreach ($this->invoices as $id => $row) {
            if ($row['status'] === 'pending') {
                $ids[] = $id;
            }
        }

        sort($ids);

        return array_slice($ids, 0, $batchSize->value());
    }

    public function markQueued(
        array $invoiceIds,
        ClaimToken $claimToken,
        string $batchId,
        \DateTimeImmutable $queuedAt,
    ): int {
        $affected = 0;

        foreach ($invoiceIds as $id) {
            if (($this->invoices[$id]['status'] ?? null) !== 'pending') {
                continue;
            }

            $this->invoices[$id]['status'] = 'queued';
            $this->invoices[$id]['dispatch_count']++;
            $this->invoices[$id]['batch_id'] = $batchId;
            $this->invoices[$id]['claim_token'] = $claimToken->value();
            $affected++;
        }

        $this->queuedBatches[] = ['ids' => $invoiceIds, 'batch_id' => $batchId];

        return $this->forcedAffected >= 0 ? $this->forcedAffected : $affected;
    }

    public function countPending(): int
    {
        return count(array_filter(
            $this->invoices,
            static fn (array $row): bool => $row['status'] === 'pending',
        ));
    }

    public function recoverStale(ProcessingTimeout $timeout): int
    {
        $this->recoverCalls[] = $timeout->seconds();

        return $this->recoverResult;
    }

    public function findSignableByBatch(string $batchId): array
    {
        $rows = [];

        foreach ($this->invoices as $id => $row) {
            if ($row['batch_id'] !== $batchId || ! in_array($row['status'], ['queued', 'processing'], true)) {
                continue;
            }

            $rows[] = [
                'id' => $id,
                'invoice_number' => $row['invoice_number'],
                'customer_tax_id' => $row['customer_tax_id'],
                'amount' => $row['amount'],
                'currency' => $row['currency'],
                'issued_at' => $row['issued_at'],
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return $rows;
    }

    public function markProcessing(array $invoiceIds, string $batchId, ClaimToken $claimToken, \DateTimeImmutable $startedAt): array
    {
        /** @var list<int> $claimed */
        $claimed = [];

        foreach ($invoiceIds as $id) {
            if (($this->invoices[$id]['batch_id'] ?? null) !== $batchId) {
                continue;
            }

            if (! in_array($this->invoices[$id]['status'] ?? null, ['queued', 'processing'], true)) {
                continue;
            }

            $this->invoices[$id]['status'] = 'processing';
            $this->invoices[$id]['claim_token'] = $claimToken->value();
            $claimed[] = $id;
        }

        $this->processingBatches[] = [
            'ids' => $claimed,
            'token' => $claimToken->value(),
            'batch_id' => $batchId,
        ];

        return $claimed;
    }

    public function markSigned(array $invoiceIds, ClaimToken $claimToken, \DateTimeImmutable $signedAt): array
    {
        /** @var list<int> $signed */
        $signed = [];

        foreach ($invoiceIds as $id) {
            if (($this->invoices[$id]['status'] ?? null) !== 'processing') {
                continue;
            }

            if (($this->invoices[$id]['claim_token'] ?? null) !== $claimToken->value()) {
                continue;
            }

            $this->invoices[$id]['status'] = 'signed';
            $this->invoices[$id]['last_error'] = null;
            $signed[] = $id;
        }

        $this->signedBatches[] = [
            'ids' => $signed,
            'token' => $claimToken->value(),
            'signed_at' => $signedAt,
        ];

        return $signed;
    }

    public function markFailed(array $invoiceIds, ClaimToken $claimToken, string $error): array
    {
        /** @var list<int> $failed */
        $failed = [];

        foreach ($invoiceIds as $id) {
            if (($this->invoices[$id]['status'] ?? null) !== 'processing') {
                continue;
            }

            if (($this->invoices[$id]['claim_token'] ?? null) !== $claimToken->value()) {
                continue;
            }

            $this->invoices[$id]['status'] = 'failed';
            $this->invoices[$id]['last_error'] = $error;
            $failed[] = $id;
        }

        $this->failedBatches[] = [
            'ids' => $failed,
            'token' => $claimToken->value(),
            'error' => $error,
        ];

        return $failed;
    }

    public function syncSignedFromSignatureRequests(): int
    {
        if ($this->signedSignatureRequests === []) {
            return $this->syncResult;
        }

        $affected = 0;

        foreach ($this->signedSignatureRequests as $id) {
            if (! isset($this->invoices[$id])) {
                continue;
            }

            if ($this->invoices[$id]['status'] === 'signed') {
                continue;
            }

            $this->invoices[$id]['status'] = 'signed';
            $this->invoices[$id]['last_error'] = null;
            $affected++;
        }

        return $affected;
    }

    /**
     * Simula que otro worker/recoverStale cambió el token de la factura.
     */
    public function stealClaim(int $invoiceId): void
    {
        $this->invoices[$invoiceId]['claim_token'] = ClaimToken::generate()->value();
    }

    /**
     * Simula recoverStale entre markProcessing y markSigned.
     */
    public function returnToQueued(int $invoiceId): void
    {
        $this->invoices[$invoiceId]['status'] = 'queued';
        $this->invoices[$invoiceId]['claim_token'] = null;
        $this->invoices[$invoiceId]['last_error'] = null;
    }

    /**
     * @return array{
     *     status: string,
     *     dispatch_count: int,
     *     batch_id: string|null,
     *     claim_token: string|null,
     *     last_error: string|null,
     *     invoice_number: string,
     *     customer_tax_id: string,
     *     amount: string,
     *     currency: string,
     *     issued_at: string
     * }
     */
    private static function row(string $status, int $dispatchCount, ?string $batchId): array
    {
        return [
            'status' => $status,
            'dispatch_count' => $dispatchCount,
            'batch_id' => $batchId,
            'claim_token' => null,
            'last_error' => null,
            'invoice_number' => 'INV-TEST-000000000',
            'customer_tax_id' => 'NIT-900123456',
            'amount' => '1500.00',
            'currency' => 'COP',
            'issued_at' => '2026-12-01 00:00:00',
        ];
    }
}
