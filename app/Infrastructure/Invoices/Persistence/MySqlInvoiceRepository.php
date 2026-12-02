<?php

declare(strict_types=1);

namespace App\Infrastructure\Invoices\Persistence;

use App\Domain\Invoices\InvoiceRepository;
use App\Domain\Invoices\InvoiceStatus;
use App\Domain\Invoices\ValueObjects\BatchSize;
use App\Domain\Invoices\ValueObjects\ClaimToken;
use App\Domain\Invoices\ValueObjects\ProcessingTimeout;
use Illuminate\Support\Facades\DB;

/**
 * Repositorio MySQL orientado a lotes. Nunca hidrata Eloquent: devuelve ids y
 * arrays para mantener el pico de memoria bajo con 250.000 facturas.
 */
final class MySqlInvoiceRepository implements InvoiceRepository
{
    private const DATETIME_FORMAT = 'Y-m-d H:i:s.v';

    public function assertSupportsRowLocking(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver !== 'mysql') {
            throw UnsupportedEngineException::forDriver($driver, 'invoices:dispatch');
        }
    }

    public function lockPendingIds(BatchSize $batchSize): array
    {
        $rows = DB::select(
            'SELECT id FROM invoices WHERE status = ? ORDER BY id LIMIT ? FOR UPDATE SKIP LOCKED',
            [InvoiceStatus::Pending->value, $batchSize->value()],
        );

        return array_map(
            static fn (object $row): int => (int) $row->id,
            $rows,
        );
    }

    public function markQueued(
        array $invoiceIds,
        ClaimToken $claimToken,
        string $batchId,
        \DateTimeImmutable $queuedAt,
    ): int {
        if ($invoiceIds === []) {
            return 0;
        }

        return DB::table('invoices')
            ->whereIn('id', $invoiceIds)
            ->where('status', InvoiceStatus::Pending->value)
            ->update([
                'status' => InvoiceStatus::Queued->value,
                'dispatch_count' => DB::raw('dispatch_count + 1'),
                'claim_token' => $claimToken->value(),
                'batch_id' => $batchId,
                'queued_at' => $queuedAt->format(self::DATETIME_FORMAT),
                'processing_started_at' => null,
            ]);
    }

    public function countPending(): int
    {
        return (int) DB::table('invoices')->where('status', InvoiceStatus::Pending->value)->count();
    }

    public function recoverStale(ProcessingTimeout $timeout): int
    {
        return DB::transaction(function () use ($timeout): int {
            return DB::table('invoices')
                ->where('status', InvoiceStatus::Processing->value)
                ->whereRaw(
                    sprintf('processing_started_at < NOW(3) - INTERVAL %d SECOND', $timeout->seconds()),
                )
                ->update([
                    'status' => InvoiceStatus::Queued->value,
                    'processing_started_at' => null,
                ]);
        }, 3);
    }

    public function findSignableByBatch(string $batchId): array
    {
        $rows = DB::table('invoices')
            ->select(['id', 'invoice_number', 'customer_tax_id', 'amount', 'currency', 'issued_at'])
            ->where('batch_id', $batchId)
            ->whereIn('status', [InvoiceStatus::Queued->value, InvoiceStatus::Processing->value])
            ->orderBy('id')
            ->get();

        return array_map(
            static fn (object $row): array => [
                'id' => (int) $row->id,
                'invoice_number' => (string) $row->invoice_number,
                'customer_tax_id' => (string) $row->customer_tax_id,
                'amount' => (string) $row->amount,
                'currency' => (string) $row->currency,
                'issued_at' => (string) $row->issued_at,
            ],
            $rows->all(),
        );
    }

    public function markProcessing(array $invoiceIds, string $batchId, ClaimToken $claimToken, \DateTimeImmutable $startedAt): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        return DB::transaction(function () use ($invoiceIds, $batchId, $claimToken, $startedAt): array {
            $placeholders = $this->placeholders($invoiceIds);

            $rows = DB::select(
                "SELECT id FROM invoices
                 WHERE id IN ({$placeholders}) AND batch_id = ? AND status IN (?, ?)
                 ORDER BY id FOR UPDATE SKIP LOCKED",
                [
                    ...$invoiceIds,
                    $batchId,
                    InvoiceStatus::Queued->value,
                    InvoiceStatus::Processing->value,
                ],
            );

            /** @var list<int> $claimed */
            $claimed = array_map(static fn (object $row): int => (int) $row->id, $rows);

            if ($claimed === []) {
                return [];
            }

            $affected = DB::table('invoices')
                ->whereIn('id', $claimed)
                ->update([
                    'status' => InvoiceStatus::Processing->value,
                    'claim_token' => $claimToken->value(),
                    'processing_started_at' => $startedAt->format(self::DATETIME_FORMAT),
                    'last_error' => null,
                ]);

            if ($affected !== count($claimed)) {
                throw new \RuntimeException(sprintf(
                    'markProcessing locked %d invoices but updated %d rows.',
                    count($claimed),
                    $affected,
                ));
            }

            return $claimed;
        }, 3);
    }

    public function markSigned(array $invoiceIds, ClaimToken $claimToken, \DateTimeImmutable $signedAt): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        return DB::transaction(function () use ($invoiceIds, $claimToken, $signedAt): array {
            $placeholders = $this->placeholders($invoiceIds);

            $rows = DB::select(
                "SELECT id FROM invoices
                 WHERE id IN ({$placeholders}) AND status = ? AND claim_token = ?
                 ORDER BY id FOR UPDATE SKIP LOCKED",
                [
                    ...$invoiceIds,
                    InvoiceStatus::Processing->value,
                    $claimToken->value(),
                ],
            );

            /** @var list<int> $signed */
            $signed = array_map(static fn (object $row): int => (int) $row->id, $rows);

            if ($signed === []) {
                return [];
            }

            $affected = DB::table('invoices')
                ->whereIn('id', $signed)
                ->where('status', InvoiceStatus::Processing->value)
                ->where('claim_token', $claimToken->value())
                ->update([
                    'status' => InvoiceStatus::Signed->value,
                    'signed_at' => $signedAt->format(self::DATETIME_FORMAT),
                    'processing_started_at' => null,
                    'last_error' => null,
                ]);

            if ($affected !== count($signed)) {
                throw new \RuntimeException(sprintf(
                    'markSigned locked %d invoices but updated %d rows.',
                    count($signed),
                    $affected,
                ));
            }

            return $signed;
        }, 3);
    }

    public function markFailed(array $invoiceIds, ClaimToken $claimToken, string $error): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        $message = mb_substr($error, 0, 500);

        if ($message === '') {
            $message = 'unknown_error';
        }

        return DB::transaction(function () use ($invoiceIds, $claimToken, $message): array {
            $placeholders = $this->placeholders($invoiceIds);

            $rows = DB::select(
                "SELECT id FROM invoices
                 WHERE id IN ({$placeholders}) AND status = ? AND claim_token = ?
                 ORDER BY id FOR UPDATE SKIP LOCKED",
                [
                    ...$invoiceIds,
                    InvoiceStatus::Processing->value,
                    $claimToken->value(),
                ],
            );

            /** @var list<int> $failed */
            $failed = array_map(static fn (object $row): int => (int) $row->id, $rows);

            if ($failed === []) {
                return [];
            }

            $affected = DB::table('invoices')
                ->whereIn('id', $failed)
                ->where('status', InvoiceStatus::Processing->value)
                ->where('claim_token', $claimToken->value())
                ->update([
                    'status' => InvoiceStatus::Failed->value,
                    'last_error' => $message,
                    'processing_started_at' => null,
                ]);

            if ($affected !== count($failed)) {
                throw new \RuntimeException(sprintf(
                    'markFailed locked %d invoices but updated %d rows.',
                    count($failed),
                    $affected,
                ));
            }

            return $failed;
        }, 3);
    }

    public function syncSignedFromSignatureRequests(): int
    {
        return DB::transaction(function (): int {
            return DB::affectingStatement(
                'UPDATE invoices i
                 INNER JOIN signature_requests s ON s.invoice_id = i.id
                 SET i.status = ?, i.signed_at = s.signed_at, i.processing_started_at = NULL, i.last_error = NULL
                 WHERE s.status = ? AND i.status IN (?, ?, ?)',
                [
                    'signed',
                    InvoiceStatus::Signed->value,
                    InvoiceStatus::Processing->value,
                    InvoiceStatus::Failed->value,
                    InvoiceStatus::Queued->value,
                ],
            );
        }, 3);
    }

    /**
     * @param list<int> $values
     */
    private function placeholders(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
