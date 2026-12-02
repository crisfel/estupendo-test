<?php

declare(strict_types=1);

namespace App\Infrastructure\Invoices\Jobs;

use App\Application\Invoices\DTO\SigningBatch;
use App\Application\Invoices\DTO\SigningInvoice;
use App\Application\Invoices\Enums\SigningStatus;
use App\Application\Invoices\Exceptions\PermanentSigningException;
use App\Application\Invoices\Exceptions\RetryableSigningException;
use App\Application\Invoices\Ports\Clock;
use App\Application\Invoices\Ports\InvoiceSigner;
use App\Application\Invoices\Ports\Metrics;
use App\Application\Invoices\Ports\OutboxRepository;
use App\Domain\Invoices\InvoiceRepository;
use App\Domain\Invoices\ValueObjects\ClaimToken;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Firma un batch_id contra FastAPI en sub-lotes de 100.
 *
 * At-least-once: un job duplicado puede repetir la llamada, pero FastAPI es
 * idempotente por invoice_id (signature_requests + Idempotency-Key).
 *
 * El timeout es 180 s para que un lote de 500 (5 sub-lotes) quepa incluso con
 * varios timeouts de 30 s. Un lote de 1000 puede excederlo; el comando usa 500
 * por defecto y el arquitecto coordina worker --timeout=180 en el compose.
 */
final class SignInvoiceBatchJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const SUB_BATCH_SIZE = 100;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [2, 5, 10, 30, 60];

    public int $timeout = 180;

    public function __construct(public readonly string $batchId)
    {
        $this->onQueue('signing');
    }

    public function handle(
        InvoiceRepository $invoices,
        OutboxRepository $outbox,
        InvoiceSigner $signer,
        Clock $clock,
        Metrics $metrics,
    ): void {
        $rows = $invoices->findSignableByBatch($this->batchId);

        if ($rows === []) {
            $metrics->increment('invoices.signing.empty', 1, ['batch_id' => $this->batchId]);

            return;
        }

        /** @var list<int> $allIds */
        $allIds = array_map(static fn (array $row): int => $row['id'], $rows);

        $claimToken = ClaimToken::generate();
        $claimedIds = $invoices->markProcessing($allIds, $this->batchId, $claimToken, $clock->now());

        if ($claimedIds === []) {
            $metrics->increment('invoices.signing.not_claimed', count($allIds), [
                'batch_id' => $this->batchId,
            ]);

            return;
        }

        /** @var array<int, true> $claimedSet */
        $claimedSet = array_fill_keys($claimedIds, true);

        $rows = array_values(array_filter(
            $rows,
            static fn (array $row): bool => isset($claimedSet[$row['id']]),
        ));

        foreach (array_chunk($rows, self::SUB_BATCH_SIZE) as $chunk) {
            /** @var list<int> $chunkIds */
            $chunkIds = array_map(static fn (array $row): int => $row['id'], $chunk);

            try {
                $signingInvoices = array_map(
                    fn (array $row): SigningInvoice => $this->toSigningInvoice($row),
                    $chunk,
                );

                $result = $signer->sign(new SigningBatch($this->batchId, $signingInvoices));
            } catch (PermanentSigningException $exception) {
                // Solo el chunk realmente intentado; los chunks siguientes
                // quedan intactos para una nueva ejecución/reconciliación.
                $failedAffected = $invoices->markFailed($chunkIds, $claimToken, $exception->getMessage());

                Log::error('invoices.signing.permanent_failure', [
                    'batch_id' => $this->batchId,
                    'error' => $exception->getMessage(),
                    'affected' => count($failedAffected),
                ]);

                if ($failedAffected !== []) {
                    $outbox->markFailedForInvoices($failedAffected);
                }

                $metrics->increment('invoices.signing.permanent_failure', count($failedAffected), [
                    'batch_id' => $this->batchId,
                ]);

                return;
            } catch (RetryableSigningException $exception) {
                Log::warning('invoices.signing.retry', [
                    'batch_id' => $this->batchId,
                    'error' => $exception->getMessage(),
                ]);

                throw $exception;
            } catch (\InvalidArgumentException $exception) {
                // DTO inválido: fallo permanente del chunk, sin reintentos.
                $failedAffected = $invoices->markFailed($chunkIds, $claimToken, 'invalid_payload');

                Log::error('invoices.signing.invalid_payload', [
                    'batch_id' => $this->batchId,
                    'error' => $exception->getMessage(),
                    'affected' => count($failedAffected),
                ]);

                if ($failedAffected !== []) {
                    $outbox->markFailedForInvoices($failedAffected);
                }

                $metrics->increment('invoices.signing.invalid_payload', count($failedAffected), [
                    'batch_id' => $this->batchId,
                ]);

                return;
            }

            $signedIds = $result->invoiceIdsWithStatus(SigningStatus::Signed);

            if ($signedIds !== []) {
                $signedAffected = $invoices->markSigned($signedIds, $claimToken, $clock->now());

                if ($signedAffected !== []) {
                    $outbox->markDoneForInvoices($signedAffected);
                    $metrics->increment('invoices.signing.signed', count($signedAffected), [
                        'batch_id' => $this->batchId,
                    ]);
                }
            }

            $failedIds = $result->invoiceIdsWithStatus(SigningStatus::Failed);

            if ($failedIds !== []) {
                $failedAffected = $invoices->markFailed($failedIds, $claimToken, 'signing_failed');

                if ($failedAffected !== []) {
                    $outbox->markFailedForInvoices($failedAffected);
                    $metrics->increment('invoices.signing.failed', count($failedAffected), [
                        'batch_id' => $this->batchId,
                    ]);
                }
            }

            // Contingencia: el worker externo y invoices:reconcile completan.
            // El outbox queda publicado para que el reconciliador lo cierre.
            $contingencyIds = $result->invoiceIdsWithStatus(SigningStatus::Contingency);

            if ($contingencyIds !== []) {
                $contingencyAffected = $invoices->markFailed($contingencyIds, $claimToken, 'contingency');

                if ($contingencyAffected !== []) {
                    $metrics->increment('invoices.signing.contingency', count($contingencyAffected), [
                        'batch_id' => $this->batchId,
                    ]);
                }
            }
        }

        Log::info('invoices.signing.completed', [
            'batch_id' => $this->batchId,
            'invoices' => count($rows),
        ]);
    }

    public function failed(?\Throwable $exception): void
    {
        Log::error('invoices.signing.job_failed', [
            'batch_id' => $this->batchId,
            'error' => $exception?->getMessage(),
        ]);
    }

    /**
     * @param array{id: int, invoice_number: string, customer_tax_id: string, amount: string, currency: string, issued_at: string} $row
     */
    private function toSigningInvoice(array $row): SigningInvoice
    {
        $issuedAt = new \DateTimeImmutable($row['issued_at'], new \DateTimeZone('UTC'));

        return new SigningInvoice(
            invoiceId: $row['id'],
            invoiceNumber: $row['invoice_number'],
            customerTaxId: $row['customer_tax_id'],
            amount: $row['amount'],
            currency: $row['currency'],
            issuedAt: $issuedAt->format('Y-m-d\TH:i:s\Z'),
        );
    }
}
