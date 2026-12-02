<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\Commands\TestDatabaseCheck;
use App\Console\Commands\TestDatabaseMigrate;
use App\Console\Commands\TestDatabaseSeed;
use App\Console\Commands\TestDatabaseTest;
use App\Console\Commands\TestDatabaseVerify;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\ServiceProvider;
use MultiagentSecurity\AuthorizationMatrix;
use MultiagentSecurity\CommandPolicy;
use MultiagentSecurity\EngineIdentity;
use MultiagentSecurity\GuardViolation;
use MultiagentSecurity\TestDatabaseGuard;
use MultiagentSecurity\TestDatabaseRegistry;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Integra el guard TEST de seguridad/mecanismos/src con Laravel.
 *
 * Raíz de confianza: en este repositorio `seguridad/` está DENTRO de
 * estupendo-test. No se usa MULTIAGENT_SECURITY_PATH ni otra variable de
 * entorno; la ruta se fija con base_path('seguridad'). Por eso el guard se
 * construye con fromFile() y no con forLaravel(), cuyo helper asume que
 * seguridad/ es un directorio hermano del proyecto Laravel.
 */
final class TestDatabaseGuardServiceProvider extends ServiceProvider
{
    private const SECURITY_SOURCE = 'seguridad/mecanismos/src';

    private const REGISTRY_PATH = 'seguridad/bases-de-datos/test-database.md';

    public function register(): void
    {
        $this->requireSecurityClasses();

        // Las clases son estáticas, pero se registran como singletons para que
        // el guard y sus colaboradores tengan una única instancia en el proceso.
        $this->app->singleton(TestDatabaseRegistry::class);
        $this->app->singleton(CommandPolicy::class);
        $this->app->singleton(EngineIdentity::class);
        $this->app->singleton(AuthorizationMatrix::class);

        $this->app->singleton(TestDatabaseGuard::class, function (): TestDatabaseGuard {
            $registry = base_path(self::REGISTRY_PATH);

            if (! is_file($registry)) {
                throw new GuardViolation('No existe el registro TEST en seguridad/bases-de-datos/test-database.md.');
            }

            return TestDatabaseGuard::fromFile($registry);
        });
    }

    public function boot(): void
    {
        // El guard solo se activa en el entorno TEST. La demo usa APP_ENV=local
        // para migrar/sembrar invoices; el wrapper bin/test-db.php fija TEST y
        // activa la validación de identidad y comandos.
        if ($this->environment() === 'TEST') {
            $events = $this->app['events'];

            $events->listen(CommandStarting::class, function (CommandStarting $event): void {
                $this->guardCommand($event->command, $event->input);
            });

            // Laravel reenvía ConsoleEvents::COMMAND a CommandStarting. Este
            // listener solo garantiza que las clases de seguridad estén cargadas
            // antes de que se resuelvan los comandos.
            $events->listen(ArtisanStarting::class, function (): void {
                $this->requireSecurityClasses();
            });

            $events->listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
                $this->guardConnection($event);
            });
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                TestDatabaseCheck::class,
                TestDatabaseVerify::class,
                TestDatabaseMigrate::class,
                TestDatabaseSeed::class,
                TestDatabaseTest::class,
            ]);
        }
    }

    private function guardCommand(string $command, InputInterface $input): void
    {
        if (! CommandPolicy::requiresGuard($command)) {
            return;
        }

        $guard = $this->app->make(TestDatabaseGuard::class);

        // Solo se comprueba la política de comandos. Los wrappers destructivos
        // llaman además a assertDestructiveCommand() antes de escribir.
        $guard->assertCommand($this->environment(), $command, $this->commandOptions($input));
    }

    private function guardConnection(ConnectionEstablished $event): void
    {
        $environment = $this->environment();

        if ($environment === 'UNKNOWN') {
            throw new GuardViolation(
                'El entorno actual no está autorizado para abrir conexiones de base de datos. Use APP_ENV=TEST y bin/test-db.php.'
            );
        }

        if ($environment !== 'TEST') {
            // DEVELOPMENT/STAGING/PRODUCTION conservan la lectura permitida;
            // los comandos destructivos quedan bloqueados por la política.
            return;
        }

        $guard = $this->app->make(TestDatabaseGuard::class);
        $connection = $event->connection;

        $guard->assertPdo($event->connectionName, $connection->getConfig(), $connection->getPdo());

        $connection->beforeExecuting(function ($query, $bindings, $connection) use ($guard): void {
            $guard->assertPdo($connection->getName(), $connection->getConfig(), $connection->getPdo());
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function environment(): string
    {
        return CommandPolicy::canonicalEnvironment((string) config('app.env'));
    }

    /**
     * @return array<string, mixed>
     */
    private function commandOptions(InputInterface $input): array
    {
        $options = $input->getOptions();

        // Laravel/Symfony pueden no incluir opciones globales en la definición
        // del comando; se recuperan también del raw input.
        foreach ([
            'env',
            'database',
            'path',
            'output',
            'realpath',
            'pretend',
            'parallel',
            'recreate-databases',
            'isolated',
            'force',
            'seed',
            'class',
            'without-tty',
            'coverage',
            'coverage-clover',
            'coverage-cobertura',
            'coverage-html',
            'coverage-text',
            'coverage-xml',
        ] as $name) {
            if (array_key_exists($name, $options)) {
                continue;
            }

            if ($input->hasParameterOption('--'.$name, true)) {
                $value = $input->getParameterOption('--'.$name, null, true);
                $options[$name] = $value === null ? true : $value;
            }
        }

        return $options;
    }

    private function requireSecurityClasses(): void
    {
        if (class_exists(TestDatabaseGuard::class, false)) {
            return;
        }

        $source = base_path(self::SECURITY_SOURCE);

        $files = [
            'TestDatabaseRegistry.php',
            'AuthorizationMatrix.php',
            'GuardViolation.php',
            'ConnectionIdentityProvider.php',
            'CommandPolicy.php',
            'adapters/MysqlIdentityProvider.php',
            'adapters/PgsqlIdentityProvider.php',
            'adapters/SqliteIdentityProvider.php',
            'EngineIdentity.php',
            'TestDatabaseGuard.php',
        ];

        foreach ($files as $file) {
            $path = $source.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $file);

            if (! is_file($path)) {
                throw new \RuntimeException('Falta un archivo del mecanismo de seguridad TEST: '.$path);
            }

            require_once $path;
        }

        if (! class_exists(TestDatabaseGuard::class, false)) {
            throw new \RuntimeException('No se pudo cargar TestDatabaseGuard desde seguridad/mecanismos/src.');
        }
    }
}
