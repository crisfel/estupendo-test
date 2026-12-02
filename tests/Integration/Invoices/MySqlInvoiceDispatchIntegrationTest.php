<?php

declare(strict_types=1);

namespace Tests\Integration\Invoices;

use App\Application\Invoices\DTO\DispatchOptions;
use App\Application\Invoices\UseCases\DispatchPendingInvoices;
use App\Application\Invoices\UseCases\RecoverStaleInvoices;
use App\Domain\Invoices\ValueObjects\BatchSize;
use App\Domain\Invoices\ValueObjects\ProcessingTimeout;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Integración opcional con MySQL 8.0.
 *
 * Ejecución explícita (no forma parte de la suite por defecto porque
 * tests/Integration no está declarado en phpunit.xml):
 *
 *   RUN_MYSQL_INTEGRATION=1 php artisan test tests/Integration
 *
 * Usa DatabaseTransactions (nunca RefreshDatabase) y exige el esquema real.
 */
final class MySqlInvoiceDispatchIntegrationTest extends TestCase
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

        if (! Schema::hasTable('invoices') || ! Schema::hasTable('dispatch_outbox')) {
            self::markTestSkipped('Run the invoice migrations before the MySQL integration suite.');
        }
    }

    public function test_dispatch_claims_each_pending_invoice_exactly_once(): void
    {
        $invoiceIds = $this->insertInvoices(5, 'pending');

        $service = $this->app->make(DispatchPendingInvoices::class);
        $options = new DispatchOptions(
            batchSize: BatchSize::fromInt(2),
            maxBatches: 0,
            recoverTimeout: ProcessingTimeout::fromSeconds(300),
            throttleMs: 0,
            workerId: 'phpunit-integration',
        );

        $report = $service->execute($options);

        // Puede haber otras facturas pending si la base no es exclusiva; el
        // test verifica estrictamente sus propios ids.
        self::assertGreaterThanOrEqual(5, $report->claimed);
        self::assertSame(0, $report->finalPending);

        self::assertSame(5, DB::table('dispatch_outbox')->whereIn('invoice_id', $invoiceIds)->count());
        self::assertSame(5, DB::table('invoices')->whereIn('id', $invoiceIds)->where('status', 'queued')->count());
        self::assertSame(1, (int) DB::table('invoices')->whereIn('id', $invoiceIds)->max('dispatch_count'));
        self::assertSame(5, (int) DB::table('invoices')->whereIn('id', $invoiceIds)->sum('dispatch_count'));
        self::assertSame(0, DB::table('invoices')->whereIn('id', $invoiceIds)->where('status', 'pending')->count());

        $second = $service->execute($options);

        self::assertSame(1, (int) DB::table('invoices')->whereIn('id', $invoiceIds)->max('dispatch_count'));
        self::assertSame(5, DB::table('dispatch_outbox')->whereIn('invoice_id', $invoiceIds)->count());
    }

    public function test_recover_stale_only_touches_rows_older_than_the_timeout(): void
    {
        $oldId = $this->insertInvoices(1, 'processing', (new \DateTimeImmutable('-10 minutes'))->format('Y-m-d H:i:s.v'))[0];
        $freshId = $this->insertInvoices(1, 'processing', (new \DateTimeImmutable('-1 second'))->format('Y-m-d H:i:s.v'))[0];

        $recovered = $this->app->make(RecoverStaleInvoices::class)
            ->execute(ProcessingTimeout::fromSeconds(300));

        self::assertSame(1, $recovered);
        self::assertSame('queued', DB::table('invoices')->where('id', $oldId)->value('status'));
        self::assertNull(DB::table('invoices')->where('id', $oldId)->value('processing_started_at'));
        self::assertSame('processing', DB::table('invoices')->where('id', $freshId)->value('status'));
    }

    /**
     * @return list<int>
     */
    private function insertInvoices(int $count, string $status, ?string $processingStartedAt = null): array
    {
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $ids[] = DB::table('invoices')->insertGetId([
                'invoice_number' => 'INV-INT-'.bin2hex(random_bytes(6)),
                'customer_tax_id' => 'NIT-900123456',
                'amount' => '1500.00',
                'currency' => 'COP',
                'issued_at' => '2026-12-01 00:00:00',
                'status' => $status,
                'dispatch_count' => $status === 'processing' ? 1 : 0,
                'processing_started_at' => $processingStartedAt,
            ]);
        }

        return $ids;
    }
}
