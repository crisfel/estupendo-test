<?php

declare(strict_types=1);

namespace App\Console\Commands\Concerns;

use Illuminate\Support\Facades\Artisan;
use MultiagentSecurity\CommandPolicy;
use MultiagentSecurity\TestDatabaseGuard;

trait InteractsWithTestDatabase
{
    protected function testDatabaseGuard(): TestDatabaseGuard
    {
        return $this->laravel->make(TestDatabaseGuard::class);
    }

    protected function canonicalEnvironment(): string
    {
        return CommandPolicy::canonicalEnvironment((string) config('app.env'));
    }

    protected function defaultConnectionName(): string
    {
        return (string) config('database.default');
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaultConnectionConfig(): array
    {
        return (array) config('database.connections.'.$this->defaultConnectionName(), []);
    }

    protected function registryPath(): string
    {
        return base_path('seguridad/bases-de-datos/test-database.md');
    }

    protected function assertTestDatabaseWritable(string $command): void
    {
        $this->testDatabaseGuard()->assertDestructiveCommand(
            $this->canonicalEnvironment(),
            $command,
            [],
            $this->defaultConnectionName(),
            $this->defaultConnectionConfig(),
        );
    }

    /**
     * Ejecuta un comando interno autorizándolo solo durante la llamada.
     *
     * @param array<string, mixed> $parameters
     * @param array<string, class-string|null> $authorizations comando => clase permitida
     */
    protected function runAuthorizedInternalCommand(string $command, array $parameters, array $authorizations): int
    {
        foreach ($authorizations as $internalCommand => $allowedClass) {
            CommandPolicy::authorizeInternal($internalCommand, $allowedClass);
        }

        try {
            $exitCode = Artisan::call($command, $parameters);
            $this->output->write(Artisan::output());

            return (int) $exitCode;
        } finally {
            foreach (array_keys($authorizations) as $internalCommand) {
                CommandPolicy::revokeInternal($internalCommand);
            }
        }
    }
}
