<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Invoices;

use App\Application\Invoices\Exceptions\QueueUnavailableException;
use App\Application\Invoices\UseCases\RelayOutbox;
use App\Domain\Invoices\ValueObjects\BatchSize;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Application\Invoices\Fakes\FrozenClock;
use Tests\Unit\Application\Invoices\Fakes\InMemoryOutboxRepository;
use Tests\Unit\Application\Invoices\Fakes\RecordingJobDispatcher;
use Tests\Unit\Application\Invoices\Fakes\RecordingTransactionManager;

final class RelayOutboxTest extends TestCase
{
    public function test_it_publishes_one_job_per_batch_and_marks_rows_published(): void
    {
        $outbox = new InMemoryOutboxRepository();
        $outbox->lockable = [
            ['id' => 1, 'invoice_id' => 10, 'batch_id' => 'batch-a', 'attempts' => 0],
            ['id' => 2, 'invoice_id' => 11, 'batch_id' => 'batch-a', 'attempts' => 0],
            ['id' => 3, 'invoice_id' => 12, 'batch_id' => 'batch-b', 'attempts' => 0],
        ];
        $jobs = new RecordingJobDispatcher();

        $published = (new RelayOutbox(
            $outbox,
            new RecordingTransactionManager(),
            $jobs,
            new FrozenClock(new \DateTimeImmutable('2026-12-01T00:00:00Z')),
        ))->relayOnce(BatchSize::fromInt(10));

        self::assertSame(3, $published);
        self::assertSame(['batch-a', 'batch-b'], $jobs->batchIds);
        self::assertCount(2, $outbox->publishedBatches);
        self::assertSame([1, 2], $outbox->publishedBatches[0]['ids']);
        self::assertSame([3], $outbox->publishedBatches[1]['ids']);
    }

    public function test_a_queue_failure_propagates_before_marking_published(): void
    {
        $outbox = new InMemoryOutboxRepository();
        $outbox->lockable = [
            ['id' => 1, 'invoice_id' => 10, 'batch_id' => 'batch-a', 'attempts' => 0],
        ];
        $jobs = new RecordingJobDispatcher();
        $jobs->failure = new QueueUnavailableException('redis down');

        $this->expectException(QueueUnavailableException::class);

        try {
            (new RelayOutbox(
                $outbox,
                new RecordingTransactionManager(),
                $jobs,
                new FrozenClock(new \DateTimeImmutable('2026-12-01T00:00:00Z')),
            ))->relayOnce(BatchSize::fromInt(10));
        } finally {
            self::assertSame([], $outbox->publishedBatches);
        }
    }

    public function test_empty_outbox_does_not_dispatch_jobs(): void
    {
        $outbox = new InMemoryOutboxRepository();
        $jobs = new RecordingJobDispatcher();

        $published = (new RelayOutbox(
            $outbox,
            new RecordingTransactionManager(),
            $jobs,
            new FrozenClock(new \DateTimeImmutable('2026-12-01T00:00:00Z')),
        ))->relayOnce(BatchSize::fromInt(10));

        self::assertSame(0, $published);
        self::assertSame([], $jobs->batchIds);
    }
}
