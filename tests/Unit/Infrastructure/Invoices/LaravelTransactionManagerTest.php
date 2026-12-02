<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Invoices;

use App\Application\Invoices\Exceptions\ConcurrencyException;
use App\Infrastructure\Invoices\LaravelTransactionManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\TestCase;

final class LaravelTransactionManagerTest extends TestCase
{
    public function test_sqlstate_40001_is_translated_to_concurrency_exception(): void
    {
        DB::shouldReceive('transaction')->once()->andThrow($this->queryException('40001', 1213));

        $manager = new LaravelTransactionManager();

        $this->expectException(ConcurrencyException::class);

        $manager->run(static fn () => null);
    }

    public function test_errno_1213_is_translated_to_concurrency_exception(): void
    {
        DB::shouldReceive('transaction')->once()->andThrow($this->queryException('HY000', 1213));

        $manager = new LaravelTransactionManager();

        $this->expectException(ConcurrencyException::class);

        $manager->run(static fn () => null);
    }

    public function test_lock_wait_timeout_1205_is_rethrown_as_query_exception(): void
    {
        DB::shouldReceive('transaction')->once()->andThrow($this->queryException('HY000', 1205));

        $manager = new LaravelTransactionManager();

        try {
            $manager->run(static fn () => null);
            self::fail('1205 must not be translated to ConcurrencyException.');
        } catch (QueryException) {
            self::assertTrue(true);
        }
    }

    public function test_deadlock_message_without_error_info_is_translated(): void
    {
        $pdoException = new PDOException('Deadlock found when trying to get lock; try restarting transaction');

        DB::shouldReceive('transaction')->once()->andThrow(
            new QueryException('mysql', 'select 1', [], $pdoException),
        );

        $manager = new LaravelTransactionManager();

        $this->expectException(ConcurrencyException::class);

        $manager->run(static fn () => null);
    }

    private function queryException(string $sqlState, int $driverCode): QueryException
    {
        $pdoException = new PDOException('Database error');
        $pdoException->errorInfo = [$sqlState, $driverCode, 'Database error'];

        return new QueryException('mysql', 'select 1', [], $pdoException);
    }
}
