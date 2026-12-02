<?php

declare(strict_types=1);

namespace App\Interfaces\Console\Commands;

use App\Application\Invoices\Exceptions\QueueUnavailableException;
use App\Application\Invoices\UseCases\RelayOutbox;
use App\Domain\Invoices\ValueObjects\BatchSize;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

final class RelayOutboxCommand extends Command
{
    protected $signature = 'invoices:relay-outbox
        {--watch : Ejecuta indefinidamente}
        {--batch=500 : Filas de outbox por pasada (1..1000)}
        {--sleep-ms=200 : Pausa entre pasadas en modo watch}';

    protected $description = 'Publica en la cola signing el outbox pendiente (Redis)';

    public function handle(RelayOutbox $relay): int
    {
        try {
            $batchSize = BatchSize::fromInt((int) $this->option('batch'));
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $watch = (bool) $this->option('watch');
        $sleepMs = max(0, (int) $this->option('sleep-ms'));

        if (config('queue.default') === 'sync') {
            $this->error(
                'invoices:relay-outbox requires an asynchronous queue (QUEUE_CONNECTION=redis). '
                .'The sync driver would execute the signing job inside the relay transaction.',
            );

            return self::FAILURE;
        }

        $consecutiveFailures = 0;

        while (true) {
            try {
                $published = $relay->relayOnce($batchSize);
                $consecutiveFailures = 0;
            } catch (QueueUnavailableException $exception) {
                $consecutiveFailures++;

                Log::warning('redis_unavailable', [
                    'error' => $exception->getMessage(),
                    'consecutive_failures' => $consecutiveFailures,
                ]);

                if (! $watch && $consecutiveFailures >= 3) {
                    $this->error('signing queue unavailable after 3 attempts: '.$exception->getMessage());

                    return self::FAILURE;
                }

                $this->sleepBeforeRetry($consecutiveFailures);

                continue;
            } catch (\Throwable $exception) {
                Log::error('outbox_relay_failed', ['error' => $exception->getMessage()]);

                if (! $watch) {
                    $this->error('invoices:relay-outbox failed: '.$exception->getMessage());

                    return self::FAILURE;
                }

                sleep(1);

                continue;
            }

            if ($published > 0) {
                Log::info('outbox_relay_published', ['rows' => $published]);
                $this->line(sprintf('published %d outbox rows', $published));
            }

            if (! $watch) {
                if ($published === 0) {
                    break;
                }

                continue;
            }

            if ($sleepMs > 0) {
                usleep($sleepMs * 1000);
            }
        }

        return self::SUCCESS;
    }

    private function sleepBeforeRetry(int $failures): void
    {
        $maxMilliseconds = min(2000, 200 * $failures);
        usleep(random_int(200, $maxMilliseconds) * 1000);
    }
}
