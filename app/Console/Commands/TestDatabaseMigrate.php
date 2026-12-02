<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\InteractsWithTestDatabase;
use Illuminate\Console\Command;

final class TestDatabaseMigrate extends Command
{
    use InteractsWithTestDatabase;

    protected $signature = 'test:db:migrate';

    protected $description = 'Migra únicamente la base TEST registrada';

    public function handle(): int
    {
        try {
            $this->assertTestDatabaseWritable('test:db:migrate');
        } catch (\Throwable $exception) {
            $this->error('Migración bloqueada: '.$exception->getMessage());

            return self::FAILURE;
        }

        $exitCode = $this->runAuthorizedInternalCommand('migrate', [], [
            'migrate' => null,
            'migrate:install' => null,
        ]);

        return $exitCode === 0 ? self::SUCCESS : self::FAILURE;
    }
}
