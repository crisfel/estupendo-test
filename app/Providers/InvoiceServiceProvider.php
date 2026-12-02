<?php

declare(strict_types=1);

namespace App\Providers;

use App\Application\Invoices\Ports\Clock;
use App\Application\Invoices\Ports\IdGenerator;
use App\Application\Invoices\Ports\InvoiceSigner;
use App\Application\Invoices\Ports\Metrics;
use App\Application\Invoices\Ports\OutboxRepository;
use App\Application\Invoices\Ports\QueryCounter;
use App\Application\Invoices\Ports\SigningJobDispatcher;
use App\Application\Invoices\Ports\TransactionManager;
use App\Domain\Invoices\InvoiceRepository;
use App\Infrastructure\Invoices\Database\DatabaseQueryCounter;
use App\Infrastructure\Invoices\Jobs\LaravelSigningJobDispatcher;
use App\Infrastructure\Invoices\Http\FastApiInvoiceSigner;
use App\Infrastructure\Invoices\LaravelTransactionManager;
use App\Infrastructure\Invoices\LaravelUuidGenerator;
use App\Infrastructure\Invoices\LogMetrics;
use App\Infrastructure\Invoices\Persistence\MySqlInvoiceRepository;
use App\Infrastructure\Invoices\Persistence\MySqlOutboxRepository;
use App\Infrastructure\Invoices\SystemClock;
use App\Interfaces\Console\Commands\DispatchInvoicesCommand;
use App\Interfaces\Console\Commands\ReconcileInvoicesCommand;
use App\Interfaces\Console\Commands\RecoverStaleInvoicesCommand;
use App\Interfaces\Console\Commands\RelayOutboxCommand;
use App\Interfaces\Console\Commands\SeedInvoicesCommand;
use App\Interfaces\Console\Commands\VerifyInvoicesCommand;
use Illuminate\Support\ServiceProvider;

final class InvoiceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Clock::class, SystemClock::class);
        $this->app->singleton(Metrics::class, LogMetrics::class);
        $this->app->singleton(QueryCounter::class, DatabaseQueryCounter::class);
        $this->app->bind(IdGenerator::class, LaravelUuidGenerator::class);

        $this->app->bind(TransactionManager::class, LaravelTransactionManager::class);
        $this->app->bind(InvoiceRepository::class, MySqlInvoiceRepository::class);
        $this->app->bind(OutboxRepository::class, MySqlOutboxRepository::class);

        // La URL se resuelve en composición (no dentro del adaptador); con
        // config:cache se toma la variable de entorno del proceso.
        $this->app->bind(InvoiceSigner::class, static fn (): FastApiInvoiceSigner => new FastApiInvoiceSigner(
            (string) env('FASTAPI_URL', 'http://fastapi:8000'),
        ));
        $this->app->bind(SigningJobDispatcher::class, LaravelSigningJobDispatcher::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(app_path('Database/Migrations'));

        if ($this->app->runningInConsole()) {
            $this->commands([
                SeedInvoicesCommand::class,
                DispatchInvoicesCommand::class,
                RecoverStaleInvoicesCommand::class,
                RelayOutboxCommand::class,
                ReconcileInvoicesCommand::class,
                VerifyInvoicesCommand::class,
            ]);
        }
    }
}
