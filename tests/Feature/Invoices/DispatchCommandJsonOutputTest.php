<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices;

use App\Application\Invoices\Ports\Clock;
use App\Application\Invoices\Ports\IdGenerator;
use App\Application\Invoices\Ports\InvoiceSigner;
use App\Application\Invoices\Ports\Metrics;
use App\Application\Invoices\Ports\OutboxRepository;
use App\Application\Invoices\Ports\QueryCounter;
use App\Application\Invoices\Ports\SigningJobDispatcher;
use App\Application\Invoices\Ports\TransactionManager;
use App\Domain\Invoices\InvoiceRepository;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;
use Tests\Unit\Application\Invoices\Fakes\FakeIdGenerator;
use Tests\Unit\Application\Invoices\Fakes\FakeInvoiceSigner;
use Tests\Unit\Application\Invoices\Fakes\FrozenClock;
use Tests\Unit\Application\Invoices\Fakes\InMemoryInvoiceRepository;
use Tests\Unit\Application\Invoices\Fakes\InMemoryOutboxRepository;
use Tests\Unit\Application\Invoices\Fakes\RecordingJobDispatcher;
use Tests\Unit\Application\Invoices\Fakes\RecordingMetrics;
use Tests\Unit\Application\Invoices\Fakes\RecordingQueryCounter;
use Tests\Unit\Application\Invoices\Fakes\RecordingTransactionManager;

/**
 * Prueba de integración de la capa de interfaz sin base de datos: todos los
 * puertos se sustituyen por dobles en memoria.
 */
final class DispatchCommandJsonOutputTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(InvoiceRepository::class, InMemoryInvoiceRepository::withPending(1));
        $this->app->instance(OutboxRepository::class, new InMemoryOutboxRepository());
        $this->app->instance(TransactionManager::class, new RecordingTransactionManager());
        $this->app->instance(QueryCounter::class, new RecordingQueryCounter(9));
        $this->app->instance(Clock::class, new FrozenClock(new \DateTimeImmutable('2026-12-01T00:00:00Z')));
        $this->app->instance(IdGenerator::class, new FakeIdGenerator());
        $this->app->instance(Metrics::class, new RecordingMetrics());
        $this->app->instance(SigningJobDispatcher::class, new RecordingJobDispatcher());
        $this->app->instance(InvoiceSigner::class, new FakeInvoiceSigner());
    }

    public function test_dispatch_json_output_matches_the_contract_fields(): void
    {
        $exitCode = Artisan::call('invoices:dispatch', [
            '--batch' => '500',
            '--max-batches' => '1',
            '--json' => true,
        ]);

        self::assertSame(0, $exitCode);

        $output = trim(Artisan::output());
        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame([
            'worker_id',
            'claimed',
            'batches',
            'queries',
            'elapsed_ms',
            'peak_memory_bytes',
            'deadlock_retries',
            'final_pending',
            'batch_size',
        ], array_keys($decoded));

        self::assertSame(1, $decoded['claimed']);
        self::assertSame(1, $decoded['batches']);
        self::assertSame(9, $decoded['queries']);
        self::assertSame(0, $decoded['deadlock_retries']);
        self::assertSame(0, $decoded['final_pending']);
        self::assertSame(500, $decoded['batch_size']);
    }

    public function test_dispatch_returns_failure_for_an_invalid_batch_size(): void
    {
        $exitCode = Artisan::call('invoices:dispatch', [
            '--batch' => '1001',
            '--json' => true,
        ]);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('BatchSize must be between 1 and 1000', Artisan::output());
    }
}
