<?php

declare(strict_types=1);

namespace App\Infrastructure\Invoices\Persistence;

use App\Application\Invoices\Ports\OutboxRepository;
use App\Domain\Invoices\ValueObjects\BatchSize;
use Illuminate\Support\Facades\DB;

final class MySqlOutboxRepository implements OutboxRepository
{
    private const DATETIME_FORMAT = 'Y-m-d H:i:s.v';

    public function assertSupportsRowLocking(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver !== 'mysql') {
            throw UnsupportedEngineException::forDriver($driver, 'invoices:relay-outbox');
        }
    }

    public function insertPending(array $invoiceIds, string $batchId, \DateTimeImmutable $availableAt): void
    {
        if ($invoiceIds === []) {
            return;
        }

        $availableAtSql = $availableAt->format(self::DATETIME_FORMAT);

        $rows = array_map(
            static fn (int $invoiceId): array => [
                'invoice_id' => $invoiceId,
                'batch_id' => $batchId,
                'status' => 'pending',
                'available_at' => $availableAtSql,
            ],
            $invoiceIds,
        );

        DB::table('dispatch_outbox')->insert($rows);
    }

    public function lockPendingForPublishing(BatchSize $batchSize): array
    {
        $rows = DB::select(
            'SELECT id, invoice_id, batch_id, attempts
             FROM dispatch_outbox
             WHERE status = ? AND available_at <= NOW(3)
             ORDER BY id
             LIMIT ? FOR UPDATE SKIP LOCKED',
            ['pending', $batchSize->value()],
        );

        return array_map(
            static fn (object $row): array => [
                'id' => (int) $row->id,
                'invoice_id' => (int) $row->invoice_id,
                'batch_id' => (string) $row->batch_id,
                'attempts' => (int) $row->attempts,
            ],
            $rows,
        );
    }

    public function markPublished(array $outboxIds, \DateTimeImmutable $publishedAt): int
    {
        if ($outboxIds === []) {
            return 0;
        }

        return DB::table('dispatch_outbox')
            ->whereIn('id', $outboxIds)
            ->where('status', 'pending')
            ->update([
                'status' => 'published',
                'published_at' => $publishedAt->format(self::DATETIME_FORMAT),
            ]);
    }

    public function markDoneForInvoices(array $invoiceIds): int
    {
        if ($invoiceIds === []) {
            return 0;
        }

        return DB::table('dispatch_outbox')
            ->whereIn('invoice_id', $invoiceIds)
            ->where('status', '<>', 'done')
            ->update(['status' => 'done']);
    }

    public function markFailedForInvoices(array $invoiceIds): int
    {
        if ($invoiceIds === []) {
            return 0;
        }

        return DB::table('dispatch_outbox')
            ->whereIn('invoice_id', $invoiceIds)
            ->whereIn('status', ['pending', 'published'])
            ->update(['status' => 'failed']);
    }

    public function markDoneForSignedInvoices(): int
    {
        return DB::transaction(function (): int {
            return DB::affectingStatement(
                'UPDATE dispatch_outbox o
                 INNER JOIN invoices i ON i.id = o.invoice_id
                 SET o.status = ?
                 WHERE i.status = ? AND o.status <> ?',
                ['done', 'signed', 'done'],
            );
        }, 3);
    }

    public function republishStale(int $maxAttempts): int
    {
        return DB::transaction(function () use ($maxAttempts): int {
            return DB::affectingStatement(
                'UPDATE dispatch_outbox o
                 INNER JOIN invoices i ON i.id = o.invoice_id
                 SET o.status = ?, o.available_at = NOW(3), o.published_at = NULL, o.attempts = o.attempts + 1
                 WHERE o.status = ? AND o.published_at < NOW(3) - INTERVAL 5 MINUTE
                   AND i.status <> ? AND o.attempts < ?',
                ['pending', 'published', 'signed', $maxAttempts],
            );
        }, 3);
    }

    public function failExhausted(int $maxAttempts): int
    {
        return DB::transaction(function () use ($maxAttempts): int {
            return DB::affectingStatement(
                'UPDATE dispatch_outbox o
                 INNER JOIN invoices i ON i.id = o.invoice_id
                 SET o.status = ?
                 WHERE o.status = ? AND o.published_at < NOW(3) - INTERVAL 5 MINUTE
                   AND i.status <> ? AND o.attempts >= ?',
                ['failed', 'published', 'signed', $maxAttempts],
            );
        }, 3);
    }
}
