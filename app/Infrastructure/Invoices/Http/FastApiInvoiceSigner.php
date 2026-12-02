<?php

declare(strict_types=1);

namespace App\Infrastructure\Invoices\Http;

use App\Application\Invoices\DTO\SigningBatch;
use App\Application\Invoices\DTO\SigningInvoiceResult;
use App\Application\Invoices\DTO\SigningResult;
use App\Application\Invoices\Enums\SigningStatus;
use App\Application\Invoices\Exceptions\PermanentSigningException;
use App\Application\Invoices\Exceptions\RetryableSigningException;
use App\Application\Invoices\Ports\InvoiceSigner;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Adaptador HTTP a FastAPI (POST /api/v1/sign-invoice).
 *
 * Sin reintentos internos: los gestiona SignInvoiceBatchJob. Los timeouts
 * (connect 2 s, total 30 s) quedan por debajo del timeout del job.
 *
 * La URL se inyecta desde el composition root (InvoiceServiceProvider) con
 * env('FASTAPI_URL'); con config:cache la composición resuelve la variable de
 * entorno del proceso, no se lee .env desde esta clase.
 */
final class FastApiInvoiceSigner implements InvoiceSigner
{
    private const PATH = '/api/v1/sign-invoice';

    private const CONNECT_TIMEOUT_SECONDS = 2;

    private const TOTAL_TIMEOUT_SECONDS = 30;

    public function __construct(private readonly string $baseUrl)
    {
    }

    public function sign(SigningBatch $batch): SigningResult
    {
        $url = rtrim($this->baseUrl, '/').self::PATH;

        try {
            $response = Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::TOTAL_TIMEOUT_SECONDS)
                ->acceptJson()
                ->withHeaders(['X-Correlation-Id' => $batch->batchId])
                ->post($url, $batch->toPayload());
        } catch (ConnectionException $exception) {
            throw new RetryableSigningException(
                'fastapi_connection_failed: '.$exception->getMessage(),
                0,
                $exception,
            );
        }

        return $this->mapResponse($batch, $response);
    }

    private function mapResponse(SigningBatch $batch, Response $response): SigningResult
    {
        $status = $response->status();

        if ($status === 200) {
            return $this->parseSuccess($batch, $response);
        }

        if ($status === 202) {
            throw new RetryableSigningException('fastapi_pending_202');
        }

        if ($status === 429 || $status >= 500) {
            throw new RetryableSigningException('fastapi_status_'.$status);
        }

        if ($status >= 400) {
            throw new PermanentSigningException('fastapi_validation_'.$status);
        }

        throw new PermanentSigningException('fastapi_unexpected_status_'.$status);
    }

    private function parseSuccess(SigningBatch $batch, Response $response): SigningResult
    {
        try {
            $payload = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RetryableSigningException('fastapi_invalid_json', 0, $exception);
        }

        if (! is_array($payload)
            || ($payload['batch_id'] ?? null) !== $batch->batchId
            || ! is_array($payload['results'] ?? null)
        ) {
            throw new PermanentSigningException('fastapi_invalid_payload');
        }

        /** @var array<int, true> $expected */
        $expected = [];

        foreach ($batch->invoices as $invoice) {
            $expected[$invoice->invoiceId] = true;
        }

        /** @var array<int, true> $seen */
        $seen = [];
        $results = [];

        foreach ($payload['results'] as $row) {
            if (! is_array($row) || ! array_key_exists('invoice_id', $row) || ! array_key_exists('status', $row)) {
                throw new PermanentSigningException('fastapi_invalid_result_item');
            }

            $rawId = $row['invoice_id'];
            $invoiceId = is_int($rawId) || (is_string($rawId) && ctype_digit($rawId)) ? (int) $rawId : 0;

            if ($invoiceId <= 0 || ! isset($expected[$invoiceId])) {
                throw new PermanentSigningException('fastapi_unexpected_invoice_id');
            }

            if (isset($seen[$invoiceId])) {
                throw new PermanentSigningException('fastapi_duplicate_invoice_id');
            }

            $rawStatus = $row['status'];

            if (! is_string($rawStatus)) {
                throw new PermanentSigningException('fastapi_invalid_status_type');
            }

            $signingStatus = SigningStatus::tryFrom($rawStatus);

            if ($signingStatus === null) {
                throw new PermanentSigningException('fastapi_unknown_status');
            }

            $seen[$invoiceId] = true;
            $results[] = new SigningInvoiceResult($invoiceId, $signingStatus);
        }

        if (count($seen) !== count($expected)) {
            Log::warning('invoices.signing.incomplete_result', [
                'batch_id' => $batch->batchId,
                'expected' => count($expected),
                'received' => count($seen),
            ]);

            throw new RetryableSigningException('fastapi_incomplete_results');
        }

        return new SigningResult($batch->batchId, $results, 200);
    }
}
