<?php

declare(strict_types=1);

namespace Tests\Feature\Invoices;

use Illuminate\Contracts\Console\Kernel;
use Tests\TestCase;

final class CommandRegistrationTest extends TestCase
{
    /**
     * @return array<string, \Symfony\Component\Console\Command\Command>
     */
    private function commands(): array
    {
        return $this->app->make(Kernel::class)->all();
    }

    public function test_the_six_invoice_commands_are_registered(): void
    {
        $commands = $this->commands();

        foreach ([
            'invoices:seed',
            'invoices:dispatch',
            'invoices:recover-stale',
            'invoices:relay-outbox',
            'invoices:reconcile',
            'invoices:verify',
        ] as $name) {
            self::assertArrayHasKey($name, $commands, sprintf('Command "%s" is not registered.', $name));
        }
    }

    public function test_dispatch_exposes_the_contract_options(): void
    {
        $definition = $this->commands()['invoices:dispatch']->getDefinition();

        foreach (['batch', 'max-batches', 'recover-timeout', 'throttle-ms', 'worker-id', 'json'] as $option) {
            self::assertTrue($definition->hasOption($option), sprintf('Option "--%s" is missing.', $option));
        }
    }

    public function test_verify_exposes_the_contract_options(): void
    {
        $definition = $this->commands()['invoices:verify']->getDefinition();

        foreach (['expect', 'require-signed', 'wait', 'json'] as $option) {
            self::assertTrue($definition->hasOption($option), sprintf('Option "--%s" is missing.', $option));
        }
    }
}
