<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\InteractsWithTestDatabase;
use Illuminate\Console\Command;

final class TestDatabaseCheck extends Command
{
    use InteractsWithTestDatabase;

    protected $signature = 'test:db:check';

    protected $description = 'Diagnóstico de configuración TEST sin abrir conexión';

    public function handle(): int
    {
        $environment = $this->canonicalEnvironment();
        $connectionName = $this->defaultConnectionName();
        $config = $this->defaultConnectionConfig();

        $this->line('Entorno canónico: '.$environment);
        $this->line('Conexión por defecto: '.$connectionName);
        $this->line(sprintf(
            'Configuración efectiva: driver=%s host=%s port=%s database=%s',
            (string) ($config['driver'] ?? ''),
            (string) ($config['host'] ?? ''),
            (string) ($config['port'] ?? ''),
            (string) ($config['database'] ?? ''),
        ));
        $this->line('DB_URL: '.(empty($config['url']) ? 'vacío' : 'presente (bloqueante)'));
        $this->line('Registro: '.$this->registryPath());

        $ok = $environment === 'TEST';

        if (! $ok) {
            $this->warn('El entorno no es TEST; los comandos destructivos permanecerán bloqueados.');
        }

        try {
            $guard = $this->testDatabaseGuard();
            $registry = $guard->registry();
            $status = (string) ($registry['status'] ?? 'UNKNOWN');

            $this->line('Estado del registro: '.$status);
            $this->line(
                'Confirmación del usuario: '
                .(($registry['confirmed_by_user'] ?? false) === true ? 'sí' : 'no')
            );

            $guard->assertEnvironmentDbUrlEmpty();

            if ($status !== 'CONFIGURED' || ($registry['confirmed_by_user'] ?? false) !== true) {
                $this->warn('El registro no está CONFIGURED y confirmado; no se habilitan escrituras.');
                $ok = false;
            } elseif (($registry['authorized_test_database']['server_identifier'] ?? null) === null) {
                $this->warn(
                    'El registro no tiene server_identifier. Ejecute test:db:verify, confirme el fingerprint '
                    .'y actualice el registro antes de migrar, sembrar o probar.'
                );
                $ok = false;
            } else {
                $guard->assertConfiguredConnection($connectionName, $config);
                $this->info('La configuración efectiva coincide con el registro TEST.');
            }
        } catch (\Throwable $exception) {
            $this->error('Diagnóstico bloqueado: '.$exception->getMessage());
            $ok = false;
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
