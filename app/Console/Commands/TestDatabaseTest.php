<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\InteractsWithTestDatabase;
use Illuminate\Console\Command;

final class TestDatabaseTest extends Command
{
    use InteractsWithTestDatabase;

    protected $signature = 'test:db:test';

    protected $description = 'Ejecuta la suite Laravel contra el entorno TEST registrado';

    public function handle(): int
    {
        if (! is_file(base_path('vendor/bin/phpunit'))) {
            $this->error('Falta vendor/bin/phpunit. No se ejecuta la suite ni se instala nada.');

            return self::FAILURE;
        }

        try {
            $this->assertTestDatabaseWritable('test:db:test');
        } catch (\Throwable $exception) {
            $this->error('Suite bloqueada: '.$exception->getMessage());

            return self::FAILURE;
        }

        $exitCode = $this->runAuthorizedInternalCommand('test', [], [
            'test' => null,
        ]);

        return $exitCode === 0 ? self::SUCCESS : self::FAILURE;
    }
}
