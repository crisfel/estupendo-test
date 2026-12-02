<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

final class SeedInvoicesCommandTest extends TestCase
{
    public function test_empty_table_seeds(): void
    {
        $this->mockInvoicesTable(existing: 0, inserts: 2);

        $exitCode = Artisan::call('invoices:seed', [
            '--count' => '2',
            '--chunk' => '1',
        ]);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('Inserted 2 invoices', Artisan::output());
    }

    public function test_complete_table_with_if_empty_skips_with_zero(): void
    {
        $this->mockInvoicesTable(existing: 250000);

        $exitCode = Artisan::call('invoices:seed', [
            '--count' => '250000',
            '--chunk' => '1000',
            '--if-empty' => true,
        ]);

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('--if-empty set, nothing to do', Artisan::output());
    }

    public function test_partial_table_with_if_empty_fails_without_deleting(): void
    {
        $this->mockInvoicesTable(existing: 5);

        $exitCode = Artisan::call('invoices:seed', [
            '--count' => '250000',
            '--chunk' => '1000',
            '--if-empty' => true,
        ]);

        self::assertSame(1, $exitCode);

        // Artisan::output() hace fetch() y vacía el buffer: se captura una vez.
        $output = Artisan::output();
        self::assertStringContainsString('partially seeded (5 of 250000 rows)', $output);
        self::assertStringContainsString('no data was deleted', $output);
    }

    public function test_complete_table_without_if_empty_fails_without_deleting(): void
    {
        $this->mockInvoicesTable(existing: 250000);

        $exitCode = Artisan::call('invoices:seed', [
            '--count' => '250000',
            '--chunk' => '1000',
        ]);

        self::assertSame(1, $exitCode);

        $output = Artisan::output();
        self::assertStringContainsString('Pass --if-empty to skip seeding', $output);
        self::assertStringContainsString('no data was deleted', $output);
    }

    public function test_table_with_more_rows_than_expected_fails_without_deleting(): void
    {
        $this->mockInvoicesTable(existing: 250001);

        $exitCode = Artisan::call('invoices:seed', [
            '--count' => '250000',
            '--chunk' => '1000',
            '--if-empty' => true,
        ]);

        self::assertSame(1, $exitCode);

        $output = Artisan::output();
        self::assertStringContainsString('more than the expected 250000', $output);
        self::assertStringContainsString('no data was deleted', $output);
    }

    /**
     * @param int $existing filas que devuelve COUNT(*)
     * @param int $inserts  INSERT que debe ejecutar el seeder; 0 para los casos sin escritura
     */
    private function mockInvoicesTable(int $existing, int $inserts = 0): void
    {
        $builder = Mockery::mock();
        $builder->shouldReceive('count')->once()->andReturn($existing);

        if ($inserts > 0) {
            $builder->shouldReceive('insert')->times($inserts)->andReturn(true);
        }

        DB::shouldReceive('table')->with('invoices')->times(1 + $inserts)->andReturn($builder);
    }
}
