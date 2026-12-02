<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Invoices;

use App\Infrastructure\Invoices\Queries\InvoiceVerificationQuery;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

final class InvoiceVerificationQueryTest extends TestCase
{
    public function test_duplicate_count_is_resolved_in_sql_without_loading_rows(): void
    {
        DB::shouldReceive('selectOne')
            ->once()
            ->withArgs(static function (string $sql): bool {
                return str_contains($sql, 'SELECT COUNT(*) AS total')
                    && str_contains($sql, 'SELECT invoice_number FROM invoices')
                    && str_contains($sql, 'GROUP BY invoice_number')
                    && str_contains($sql, 'HAVING COUNT(*) > 1');
            })
            ->andReturn((object) ['total' => 3]);

        $query = new InvoiceVerificationQuery();

        self::assertSame(3, $query->duplicateCount('invoices', 'invoice_number'));
    }

    public function test_outbox_duplicate_count_queries_invoice_id(): void
    {
        DB::shouldReceive('selectOne')
            ->once()
            ->withArgs(static function (string $sql): bool {
                return str_contains($sql, 'SELECT invoice_id FROM dispatch_outbox')
                    && str_contains($sql, 'GROUP BY invoice_id');
            })
            ->andReturn((object) ['total' => 0]);

        $query = new InvoiceVerificationQuery();

        self::assertSame(0, $query->duplicateCount('dispatch_outbox', 'invoice_id'));
    }

    public function test_unknown_duplicate_source_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new InvoiceVerificationQuery())->duplicateCount('users', 'email');
    }

    public function test_collect_executes_joined_signature_counters_with_existing_counters(): void
    {
        DB::shouldReceive('raw')
            ->once()
            ->with('COUNT(*) as total')
            ->andReturn('COUNT(*) as total');

        DB::shouldReceive('selectOne')
            ->twice()
            ->andReturn((object) ['total' => 0]);

        /** @var list<\Mockery\MockInterface> $builders */
        $builders = [
            $this->groupedStatusBuilder(),
            $this->countBuilder(250000),
            $this->sumBuilder(250000),
            $this->maxBuilder(1),
            $this->countBuilder(250000),
            $this->distinctCountBuilder('invoice_id', 250000),
            $this->whereCountBuilder('status', 'signed', 250000),
            $this->distinctCountBuilder('invoice_id', 250000),
            $this->joinedCountBuilder(250000),
            $this->joinedDistinctCountBuilder(250000),
            $this->whereCountBuilder('status', 'pending', 0),
            $this->staleProcessingBuilder(),
        ];

        /** @var list<string> $tables */
        $tables = [];

        DB::shouldReceive('table')
            ->times(12)
            ->andReturnUsing(static function (string $table) use (&$builders, &$tables) {
                $tables[] = $table;

                return array_shift($builders);
            });

        $stats = (new InvoiceVerificationQuery())->collect();

        self::assertSame(250000, $stats['total']);
        self::assertSame(['signed' => 250000], $stats['by_status']);
        self::assertSame(250000, $stats['sum_dispatch_count']);
        self::assertSame(1, $stats['max_dispatch_count']);
        self::assertSame(0, $stats['duplicate_invoice_numbers']);
        self::assertSame(250000, $stats['outbox_total']);
        self::assertSame(250000, $stats['outbox_distinct_invoices']);
        self::assertSame(0, $stats['outbox_duplicate_invoices']);
        self::assertSame(250000, $stats['signature_signed']);
        self::assertSame(250000, $stats['signature_distinct_invoices']);
        self::assertSame(250000, $stats['signature_signed_for_invoices']);
        self::assertSame(250000, $stats['signature_distinct_for_invoices']);
        self::assertSame(0, $stats['contingency_pending']);
        self::assertSame(0, $stats['stale_processing']);

        self::assertCount(12, $tables);
        self::assertContains('signature_requests as s', $tables);
        self::assertSame(2, count(array_keys($tables, 'signature_requests as s', true)));
    }

    private function builder(): \Mockery\MockInterface
    {
        return Mockery::mock();
    }

    private function groupedStatusBuilder(): \Mockery\MockInterface
    {
        $builder = $this->builder();
        $builder->shouldReceive('select')->once()->andReturnSelf();
        $builder->shouldReceive('groupBy')->once()->with('status')->andReturnSelf();
        $builder->shouldReceive('get')->once()->andReturn([(object) ['status' => 'signed', 'total' => 250000]]);

        return $builder;
    }

    private function countBuilder(int $total): \Mockery\MockInterface
    {
        $builder = $this->builder();
        $builder->shouldReceive('count')->once()->andReturn($total);

        return $builder;
    }

    private function sumBuilder(int $total): \Mockery\MockInterface
    {
        $builder = $this->builder();
        $builder->shouldReceive('sum')->once()->with('dispatch_count')->andReturn($total);

        return $builder;
    }

    private function maxBuilder(int $max): \Mockery\MockInterface
    {
        $builder = $this->builder();
        $builder->shouldReceive('max')->once()->with('dispatch_count')->andReturn($max);

        return $builder;
    }

    private function distinctCountBuilder(string $column, int $total): \Mockery\MockInterface
    {
        $builder = $this->builder();
        $builder->shouldReceive('distinct')->once()->andReturnSelf();
        $builder->shouldReceive('count')->once()->with($column)->andReturn($total);

        return $builder;
    }

    private function whereCountBuilder(string $column, string $value, int $total): \Mockery\MockInterface
    {
        $builder = $this->builder();
        $builder->shouldReceive('where')->once()->with($column, $value)->andReturnSelf();
        $builder->shouldReceive('count')->once()->andReturn($total);

        return $builder;
    }

    private function joinedCountBuilder(int $total): \Mockery\MockInterface
    {
        $builder = $this->builder();
        $builder->shouldReceive('join')
            ->once()
            ->with('invoices as i', 'i.id', '=', 's.invoice_id')
            ->andReturnSelf();
        $builder->shouldReceive('where')->once()->with('s.status', 'signed')->andReturnSelf();
        $builder->shouldReceive('count')->once()->andReturn($total);

        return $builder;
    }

    private function joinedDistinctCountBuilder(int $total): \Mockery\MockInterface
    {
        $builder = $this->builder();
        $builder->shouldReceive('join')
            ->once()
            ->with('invoices as i', 'i.id', '=', 's.invoice_id')
            ->andReturnSelf();
        $builder->shouldReceive('where')->once()->with('s.status', 'signed')->andReturnSelf();
        $builder->shouldReceive('distinct')->once()->andReturnSelf();
        $builder->shouldReceive('count')->once()->with('s.invoice_id')->andReturn($total);

        return $builder;
    }

    private function staleProcessingBuilder(): \Mockery\MockInterface
    {
        $builder = $this->builder();
        $builder->shouldReceive('where')->once()->with('status', 'processing')->andReturnSelf();
        $builder->shouldReceive('whereRaw')
            ->once()
            ->with('processing_started_at < NOW(3) - INTERVAL 300 SECOND')
            ->andReturnSelf();
        $builder->shouldReceive('count')->once()->andReturn(0);

        return $builder;
    }
}
