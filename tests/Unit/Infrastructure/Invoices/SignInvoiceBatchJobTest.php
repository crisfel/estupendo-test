<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Invoices;

use App\Application\Invoices\DTO\SigningBatch;
use App\Application\Invoices\DTO\SigningInvoiceResult;
use App\Application\Invoices\DTO\SigningResult;
use App\Application\Invoices\Enums\SigningStatus;
use App\Application\Invoices\Exceptions\PermanentSigningException;
use App\Application\Invoices\Exceptions\RetryableSigningException;
use App\Infrastructure\Invoices\Jobs\SignInvoiceBatchJob;
use Tests\TestCase;
use Tests\Unit\Application\Invoices\Fakes\FakeInvoiceSigner;
use Tests\Unit\Application\Invoices\Fakes\FrozenClock;
use Tests\Unit\Application\Invoices\Fakes\InMemoryInvoiceRepository;
use Tests\Unit\Application\Invoices\Fakes\InMemoryOutboxRepository;
use Tests\Unit\Application\Invoices\Fakes\RecordingMetrics;

/**
 * El job registra con el facade Log. Se arranca la aplicación para que el
 * facade tenga contenedor y los mensajes se emitan realmente, sin sustituir
 * el logging del job.
 */
final class SignInvoiceBatchJobTest extends TestCase
{
    private const BATCH_ID = '11111111-1111-4111-8111-111111111111';

    public function test_it_signs_queued_invoices_and_marks_the_outbox_done(): void
    {
        $invoices = new InMemoryInvoiceRepository();
        $invoices->addInvoice(1, self::BATCH_ID, 'queued');
        $invoices->addInvoice(2, self::BATCH_ID, 'queued');
        $outbox = new InMemoryOutboxRepository();
        $signer = new FakeInvoiceSigner();

        $this->job()->handle(
            $invoices,
            $outbox,
            $signer,
            new FrozenClock(new \DateTimeImmutable('2026-12-01T00:00:00Z')),
            new RecordingMetrics(),
        );

        self::assertSame('signed', $invoices->invoices[1]['status']);
        self::assertSame('signed', $invoices->invoices[2]['status']);
        self::assertSame([1, 2], $outbox->doneInvoiceIds);
        self::assertSame([], $outbox->failedInvoiceIds);
        self::assertCount(1, $signer->batches);
        self::assertSame([1, 2], $invoices->processingBatches[0]['ids']);
    }

    public function test_failed_and_contingency_results_mark_invoices_but_only_failed_outbox(): void
    {
        $invoices = new InMemoryInvoiceRepository();
        $invoices->addInvoice(1, self::BATCH_ID, 'queued');
        $invoices->addInvoice(2, self::BATCH_ID, 'queued');
        $invoices->addInvoice(3, self::BATCH_ID, 'queued');
        $outbox = new InMemoryOutboxRepository();

        $signer = new FakeInvoiceSigner(
            static fn (SigningBatch $batch): SigningResult => new SigningResult($batch->batchId, [
                new SigningInvoiceResult(1, SigningStatus::Signed),
                new SigningInvoiceResult(2, SigningStatus::Failed),
                new SigningInvoiceResult(3, SigningStatus::Contingency),
            ], 200),
        );

        $this->job()->handle(
            $invoices,
            $outbox,
            $signer,
            new FrozenClock(new \DateTimeImmutable('2026-12-01T00:00:00Z')),
            new RecordingMetrics(),
        );

        self::assertSame('signed', $invoices->invoices[1]['status']);
        self::assertSame('failed', $invoices->invoices[2]['status']);
        self::assertSame('signing_failed', $invoices->invoices[2]['last_error']);
        self::assertSame('failed', $invoices->invoices[3]['status']);
        self::assertSame('contingency', $invoices->invoices[3]['last_error']);

        self::assertSame([1], $outbox->doneInvoiceIds);
        self::assertSame([2], $outbox->failedInvoiceIds);
    }

    public function test_permanent_error_marks_the_attempted_chunk_without_retrying(): void
    {
        $invoices = new InMemoryInvoiceRepository();
        $invoices->addInvoice(1, self::BATCH_ID, 'queued');
        $invoices->addInvoice(2, self::BATCH_ID, 'queued');
        $outbox = new InMemoryOutboxRepository();

        $signer = new FakeInvoiceSigner(
            static fn (): SigningResult => throw new PermanentSigningException('fastapi_validation_422'),
        );

        $this->job()->handle(
            $invoices,
            $outbox,
            $signer,
            new FrozenClock(new \DateTimeImmutable('2026-12-01T00:00:00Z')),
            new RecordingMetrics(),
        );

        self::assertSame('failed', $invoices->invoices[1]['status']);
        self::assertSame('failed', $invoices->invoices[2]['status']);
        self::assertSame([1, 2], $outbox->failedInvoiceIds);
        self::assertSame([], $outbox->doneInvoiceIds);
    }

    public function test_permanent_failure_does_not_fail_unattempted_chunks(): void
    {
        $invoices = new InMemoryInvoiceRepository();

        for ($id = 1; $id <= 150; $id++) {
            $invoices->addInvoice($id, self::BATCH_ID, 'queued');
        }

        $outbox = new InMemoryOutboxRepository();
        $signer = new FakeInvoiceSigner(
            static fn (): SigningResult => throw new PermanentSigningException('fastapi_validation_422'),
        );

        $this->job()->handle(
            $invoices,
            $outbox,
            $signer,
            new FrozenClock(new \DateTimeImmutable('2026-12-01T00:00:00Z')),
            new RecordingMetrics(),
        );

        self::assertSame('failed', $invoices->invoices[1]['status']);
        self::assertSame('failed', $invoices->invoices[100]['status']);
        self::assertSame('processing', $invoices->invoices[101]['status']);
        self::assertSame('processing', $invoices->invoices[150]['status']);

        self::assertCount(100, $outbox->failedInvoiceIds);
        self::assertNotContains(101, $outbox->failedInvoiceIds);
        self::assertCount(1, $signer->batches);
    }

    public function test_token_mismatch_does_not_mark_the_outbox(): void
    {
        $invoices = new InMemoryInvoiceRepository();
        $invoices->addInvoice(1, self::BATCH_ID, 'queued');
        $invoices->addInvoice(2, self::BATCH_ID, 'queued');
        $outbox = new InMemoryOutboxRepository();

        $signer = new FakeInvoiceSigner(function (SigningBatch $batch) use ($invoices): SigningResult {
            foreach ($batch->invoices as $invoice) {
                $invoices->stealClaim($invoice->invoiceId);
            }

            return new SigningResult($batch->batchId, [
                new SigningInvoiceResult(1, SigningStatus::Signed),
                new SigningInvoiceResult(2, SigningStatus::Failed),
            ], 200);
        });

        $this->job()->handle(
            $invoices,
            $outbox,
            $signer,
            new FrozenClock(new \DateTimeImmutable('2026-12-01T00:00:00Z')),
            new RecordingMetrics(),
        );

        self::assertSame('processing', $invoices->invoices[1]['status']);
        self::assertSame('processing', $invoices->invoices[2]['status']);
        self::assertSame([], $outbox->doneInvoiceIds);
        self::assertSame([], $outbox->failedInvoiceIds);
        self::assertSame([], $invoices->signedBatches[0]['ids']);
        self::assertSame([], $invoices->failedBatches[0]['ids']);
    }

    public function test_stale_recovery_between_claim_and_sign_keeps_outbox_and_reconcile_rescues(): void
    {
        $invoices = new InMemoryInvoiceRepository();
        $invoices->addInvoice(1, self::BATCH_ID, 'queued');

        $outbox = new InMemoryOutboxRepository();
        $outbox->rows[] = [
            'invoice_id' => 1,
            'batch_id' => self::BATCH_ID,
            'status' => 'published',
        ];

        $signer = new FakeInvoiceSigner(function (SigningBatch $batch) use ($invoices): SigningResult {
            // recoverStale entre markProcessing y markSigned.
            $invoices->returnToQueued(1);

            return new SigningResult($batch->batchId, [
                new SigningInvoiceResult(1, SigningStatus::Signed),
            ], 200);
        });

        $this->job()->handle(
            $invoices,
            $outbox,
            $signer,
            new FrozenClock(new \DateTimeImmutable('2026-12-01T00:00:00Z')),
            new RecordingMetrics(),
        );

        self::assertSame('queued', $invoices->invoices[1]['status']);
        self::assertSame('published', $outbox->rows[0]['status']);
        self::assertSame([], $outbox->doneInvoiceIds);

        $invoices->signedSignatureRequests = [1];

        self::assertSame(1, $invoices->syncSignedFromSignatureRequests());
        self::assertSame('signed', $invoices->invoices[1]['status']);
    }

    public function test_retryable_error_is_rethrown_and_leaves_invoices_processing(): void
    {
        $invoices = new InMemoryInvoiceRepository();
        $invoices->addInvoice(1, self::BATCH_ID, 'queued');
        $outbox = new InMemoryOutboxRepository();

        $signer = new FakeInvoiceSigner(
            static fn (): SigningResult => throw new RetryableSigningException('fastapi_status_503'),
        );

        $this->expectException(RetryableSigningException::class);

        try {
            $this->job()->handle(
                $invoices,
                $outbox,
                $signer,
                new FrozenClock(new \DateTimeImmutable('2026-12-01T00:00:00Z')),
                new RecordingMetrics(),
            );
        } finally {
            self::assertSame('processing', $invoices->invoices[1]['status']);
            self::assertSame([], $outbox->failedInvoiceIds);
            self::assertSame([], $outbox->doneInvoiceIds);
        }
    }

    public function test_it_splits_the_batch_into_sub_batches_of_one_hundred(): void
    {
        $invoices = new InMemoryInvoiceRepository();

        for ($id = 1; $id <= 250; $id++) {
            $invoices->addInvoice($id, self::BATCH_ID, 'queued');
        }

        $signer = new FakeInvoiceSigner();

        $this->job()->handle(
            $invoices,
            new InMemoryOutboxRepository(),
            $signer,
            new FrozenClock(new \DateTimeImmutable('2026-12-01T00:00:00Z')),
            new RecordingMetrics(),
        );

        self::assertCount(3, $signer->batches);
        self::assertCount(100, $signer->batches[0]->invoices);
        self::assertCount(100, $signer->batches[1]->invoices);
        self::assertCount(50, $signer->batches[2]->invoices);
    }

    public function test_invalid_dto_marks_the_chunk_failed_without_throwing(): void
    {
        $invoices = new InMemoryInvoiceRepository();
        $invoices->addInvoice(1, self::BATCH_ID, 'queued');
        $invoices->invoices[1]['amount'] = 'not-a-decimal';

        $outbox = new InMemoryOutboxRepository();
        $signer = new FakeInvoiceSigner();

        $this->job()->handle(
            $invoices,
            $outbox,
            $signer,
            new FrozenClock(new \DateTimeImmutable('2026-12-01T00:00:00Z')),
            new RecordingMetrics(),
        );

        self::assertSame('failed', $invoices->invoices[1]['status']);
        self::assertSame('invalid_payload', $invoices->invoices[1]['last_error']);
        self::assertSame([1], $outbox->failedInvoiceIds);
        self::assertSame([], $outbox->doneInvoiceIds);
        self::assertCount(0, $signer->batches);
    }

    private function job(): SignInvoiceBatchJob
    {
        return new SignInvoiceBatchJob(self::BATCH_ID);
    }
}
