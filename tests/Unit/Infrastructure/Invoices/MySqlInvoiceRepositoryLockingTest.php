<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Invoices;

use App\Domain\Invoices\ValueObjects\ClaimToken;
use App\Infrastructure\Invoices\Persistence\MySqlInvoiceRepository;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

final class MySqlInvoiceRepositoryLockingTest extends TestCase
{
    private const BATCH_ID = '11111111-1111-4111-8111-111111111111';

    public function test_mark_processing_uses_skip_locked_and_three_attempts(): void
    {
        $token = ClaimToken::generate();
        $now = new \DateTimeImmutable('2026-12-01T00:00:00Z');

        $this->mockTransactionWithThreeAttempts();

        DB::shouldReceive('select')
            ->once()
            ->withArgs(static function (string $sql, array $bindings) use ($token): bool {
                return str_contains($sql, 'FOR UPDATE SKIP LOCKED')
                    && $bindings === [1, 2, self::BATCH_ID, 'queued', 'processing'];
            })
            ->andReturn([(object) ['id' => 1], (object) ['id' => 2]]);

        $builder = Mockery::mock();
        $builder->shouldReceive('whereIn')->once()->with('id', [1, 2])->andReturnSelf();
        $builder->shouldReceive('update')->once()->andReturn(2);

        DB::shouldReceive('table')->once()->with('invoices')->andReturn($builder);

        $repository = new MySqlInvoiceRepository();

        self::assertSame([1, 2], $repository->markProcessing([1, 2], self::BATCH_ID, $token, $now));
    }

    public function test_mark_signed_uses_skip_locked_and_three_attempts(): void
    {
        $token = ClaimToken::generate();
        $now = new \DateTimeImmutable('2026-12-01T00:00:00Z');

        $this->mockTransactionWithThreeAttempts();

        DB::shouldReceive('select')
            ->once()
            ->withArgs(static function (string $sql, array $bindings) use ($token): bool {
                return str_contains($sql, 'FOR UPDATE SKIP LOCKED')
                    && $bindings === [1, 2, 'processing', $token->value()];
            })
            ->andReturn([(object) ['id' => 1], (object) ['id' => 2]]);

        $builder = Mockery::mock();
        $builder->shouldReceive('whereIn')->once()->with('id', [1, 2])->andReturnSelf();
        $builder->shouldReceive('where')->twice()->andReturnSelf();
        $builder->shouldReceive('update')->once()->andReturn(2);

        DB::shouldReceive('table')->once()->with('invoices')->andReturn($builder);

        $repository = new MySqlInvoiceRepository();

        self::assertSame([1, 2], $repository->markSigned([1, 2], $token, $now));
    }

    public function test_mark_failed_uses_skip_locked_and_three_attempts(): void
    {
        $token = ClaimToken::generate();

        $this->mockTransactionWithThreeAttempts();

        DB::shouldReceive('select')
            ->once()
            ->withArgs(static function (string $sql, array $bindings) use ($token): bool {
                return str_contains($sql, 'FOR UPDATE SKIP LOCKED')
                    && $bindings === [1, 2, 'processing', $token->value()];
            })
            ->andReturn([(object) ['id' => 1], (object) ['id' => 2]]);

        $builder = Mockery::mock();
        $builder->shouldReceive('whereIn')->once()->with('id', [1, 2])->andReturnSelf();
        $builder->shouldReceive('where')->twice()->andReturnSelf();
        $builder->shouldReceive('update')->once()->andReturn(2);

        DB::shouldReceive('table')->once()->with('invoices')->andReturn($builder);

        $repository = new MySqlInvoiceRepository();

        self::assertSame([1, 2], $repository->markFailed([1, 2], $token, 'signing_failed'));
    }

    private function mockTransactionWithThreeAttempts(): void
    {
        DB::shouldReceive('transaction')
            ->once()
            ->withArgs(static fn ($callback, int $attempts): bool => $callback instanceof \Closure
                && $attempts === 3)
            ->andReturnUsing(static fn (\Closure $callback) => $callback());
    }
}
