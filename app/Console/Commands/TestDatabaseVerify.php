<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\InteractsWithTestDatabase;
use Illuminate\Console\Command;
use MultiagentSecurity\EngineIdentity;

final class TestDatabaseVerify extends Command
{
    use InteractsWithTestDatabase;

    protected $signature = 'test:db:verify';

    protected $description = 'Lee la identidad real de la base TEST sin escribir';

    public function handle(): int
    {
        if ($this->canonicalEnvironment() !== 'TEST') {
            $this->error('test:db:verify solo puede ejecutarse con APP_ENV=TEST.');

            return self::FAILURE;
        }

        $connectionName = $this->defaultConnectionName();
        $config = $this->defaultConnectionConfig();
        $driver = (string) ($config['driver'] ?? '');

        try {
            $identity = EngineIdentity::make($driver)->identity($connectionName, $config);
        } catch (\Throwable $exception) {
            $this->error('No se pudo leer la identidad real: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->line('Identidad observada (sin credenciales):');
        foreach ([
            'engine',
            'database_name',
            'connection_name',
            'host',
            'port',
            'schema',
            'server_identifier',
        ] as $field) {
            $value = $identity[$field] ?? null;
            $this->line(sprintf('  %s: %s', $field, $value === null ? 'null' : (string) $value));
        }

        try {
            $guard = $this->testDatabaseGuard();
            $guard->assertObservedIdentity($identity);

            $this->info('La identidad real coincide con el registro TEST.');

            return self::SUCCESS;
        } catch (\Throwable $exception) {
            $this->error(
                'Identidad o registro no válidos. Actualice el registro con los metadatos observados: '
                .$exception->getMessage()
            );

            return self::FAILURE;
        }
    }
}
