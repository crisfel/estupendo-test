<?php

declare(strict_types=1);

namespace Tests\Integration\Invoices;

use App\Domain\Invoices\InvoiceRepository;
use App\Domain\Invoices\ValueObjects\ClaimToken;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Evidencia de las carreras REV-LAR-001 contra MySQL real.
 *
 * Ejecución explícita:
 *   RUN_MYSQL_INTEGRATION=1 vendor/bin/phpunit -c tests/phpunit.integration.xml
 *
 * DatabaseTransactions abre una transacción externa, por lo que
 * prepareReadCommitted() no puede cambiar el nivel de aislamiento dentro del
 * test. La evidencia real de READ COMMITTED y de la carrera de 3 workers es la
 * ejecución de 3 terminales de invoices:dispatch en Docker.
 */
final class MySqlInvoiceRepositoryTokenIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('RUN_MYSQL_INTEGRATION') !== '1') {
            self::markTestSkipped('Set RUN_MYSQL_INTEGRATION=1 to run MySQL integration tests.');
        }

        if (DB::connection()->getDriverName() !== 'mysql') {
            self::markTestSkipped('MySQL integration tests require DB_CONNECTION=mysql.');
        }

        if (! Schema::hasTable('invoices')
            || ! Schema::hasTable('dispatch_outbox')
            || ! Schema::hasTable('signature_requests')
        ) {
            self::markTestSkipped('Run the invoice migrations before the MySQL integration suite.');
        }
    }

    public function test_stale_recovery_between_claim_and_sign_does_not_sign_and_reconcile_rescues_queued(): void
    {
        $batchId = ClaimToken::generate()->value();
        $invoiceId = $this->insertQueuedInvoice($batchId);

        DB::table('dispatch_outbox')->insert([
            'invoice_id' => $invoiceId,
            'batch_id' => $batchId,
            'status' => 'published',
            'attempts' => 1,
            'available_at' => (new \DateTimeImmutable('-10 minutes'))->format('Y-m-d H:i:s.v'),
            'published_at' => (new \DateTimeImmutable('-10 minutes'))->format('Y-m-d H:i:s.v'),
        ]);

        /** @var InvoiceRepository $repository */
        $repository = $this->app->make(InvoiceRepository::class);
        $claimToken = ClaimToken::generate();
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        self::assertSame([$invoiceId], $repository->markProcessing([$invoiceId], $batchId, $claimToken, $now));

        // recoverStale entre markProcessing y markSigned.
        DB::table('invoices')->where('id', $invoiceId)->update([
            'status' => 'queued',
            'processing_started_at' => (new \DateTimeImmutable('-10 minutes'))->format('Y-m-d H:i:s.v'),
        ]);

        self::assertSame([], $repository->markSigned([$invoiceId], $claimToken, $now));
        self::assertSame('published', DB::table('dispatch_outbox')->where('invoice_id', $invoiceId)->value('status'));

        DB::table('signature_requests')->insert([
            'invoice_id' => $invoiceId,
            'batch_id' => $batchId,
            'status' => 'signed',
            'attempts' => 1,
            'signed_at' => $now->format('Y-m-d H:i:s.v'),
        ]);

        self::assertGreaterThanOrEqual(1, $repository->syncSignedFromSignatureRequests());

        $row = DB::table('invoices')->where('id', $invoiceId)->first();

        self::assertNotNull($row);
        self::assertSame('signed', $row->status);
        self::assertNull($row->processing_started_at);
    }

    public function test_mark_signed_and_failed_require_the_same_claim_token(): void
    {
        $batchId = ClaimToken::generate()->value();
        $firstId = $this->insertQueuedInvoice($batchId);
        $secondId = $this->insertQueuedInvoice($batchId);

        /** @var InvoiceRepository $repository */
        $repository = $this->app->make(InvoiceRepository::class);
        $claimToken = ClaimToken::generate();
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        self::assertSame(
            [$firstId, $secondId],
            $repository->markProcessing([$firstId, $secondId], $batchId, $claimToken, $now),
        );

        $wrongToken = ClaimToken::generate();

        self::assertSame([], $repository->markSigned([$firstId, $secondId], $wrongToken, $now));
        self::assertSame([], $repository->markFailed([$firstId, $secondId], $wrongToken, 'wrong_token'));

        self::assertSame([$firstId], $repository->markSigned([$firstId], $claimToken, $now));
        self::assertSame([$secondId], $repository->markFailed([$secondId], $claimToken, 'signing_failed'));

        self::assertSame('signed', DB::table('invoices')->where('id', $firstId)->value('status'));
        self::assertSame('failed', DB::table('invoices')->where('id', $secondId)->value('status'));
    }

    private function insertQueuedInvoice(string $batchId): int
    {
        return DB::table('invoices')->insertGetId([
            'invoice_number' => 'INV-INT-'.bin2hex(random_bytes(6)),
            'customer_tax_id' => 'NIT-900123456',
            'amount' => '1500.00',
            'currency' => 'COP',
            'issued_at' => '2026-12-01 00:00:00',
            'status' => 'queued',
            'dispatch_count' => 1,
            'batch_id' => $batchId,
        ]);
    }
}
