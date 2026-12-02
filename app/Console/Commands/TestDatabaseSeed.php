<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\InteractsWithTestDatabase;
use Illuminate\Console\Command;

final class TestDatabaseSeed extends Command
{
    use InteractsWithTestDatabase;

    public const SEEDER = 'Database\\Seeders\\TestDatabaseSeeder';

    protected $signature = 'test:db:seed';

    protected $description = 'Ejecuta TestDatabaseSeeder únicamente en la base TEST registrada';

    public function handle(): int
    {
        if (! class_exists(self::SEEDER)) {
            $this->error(
                'No existe la clase fija '.self::SEEDER
                .'. Cree database/seeders/TestDatabaseSeeder.php antes de ejecutar este comando.'
            );

            return self::FAILURE;
        }

        try {
            $this->assertTestDatabaseWritable('test:db:seed');
        } catch (\Throwable $exception) {
            $this->error('Siembra bloqueada: '.$exception->getMessage());

            return self::FAILURE;
        }

        $exitCode = $this->runAuthorizedInternalCommand('db:seed', [
            '--class' => self::SEEDER,
        ], [
            'db:seed' => self::SEEDER,
        ]);

        return $exitCode === 0 ? self::SUCCESS : self::FAILURE;
    }
}
