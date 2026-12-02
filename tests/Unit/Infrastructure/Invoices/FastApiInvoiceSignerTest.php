<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Invoices;

use App\Application\Invoices\DTO\SigningBatch;
use App\Application\Invoices\DTO\SigningInvoice;
use App\Application\Invoices\Enums\SigningStatus;
use App\Application\Invoices\Exceptions\PermanentSigningException;
use App\Application\Invoices\Exceptions\RetryableSigningException;
use App\Infrastructure\Invoices\Http\FastApiInvoiceSigner;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class FastApiInvoiceSignerTest extends TestCase
{
    private const BATCH_ID = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_200_maps_each_invoice_status(): void
    {
        Http::fake([
            '*' => Http::response([
                'batch_id' => self::BATCH_ID,
                'results' => [
                    ['invoice_id' => 1, 'status' => 'signed'],
                    ['invoice_id' => 2, 'status' => 'contingency'],
                ],
                'provider_calls' => 1,
                'circuit_state' => 'closed',
            ]),
        ]);

        $result = $this->signer()->sign($this->batch(1, 2));

        self::assertSame([1], $result->invoiceIdsWithStatus(SigningStatus::Signed));
        self::assertSame([2], $result->invoiceIdsWithStatus(SigningStatus::Contingency));

        Http::assertSent(static function (Request $request): bool {
            return $request->url() === 'http://fastapi.test/api/v1/sign-invoice'
                && $request->hasHeader('X-Correlation-Id', self::BATCH_ID)
                && $request['batch_id'] === self::BATCH_ID;
        });
    }

    public function test_202_is_retryable(): void
    {
        Http::fake(['*' => Http::response(['status' => 'processing'], 202)]);

        $this->expectException(RetryableSigningException::class);

        $this->signer()->sign($this->batch(1));
    }

    public function test_429_is_retryable(): void
    {
        Http::fake(['*' => Http::response([], 429)]);

        $this->expectException(RetryableSigningException::class);

        $this->signer()->sign($this->batch(1));
    }

    public function test_503_is_retryable(): void
    {
        Http::fake(['*' => Http::response([], 503)]);

        $this->expectException(RetryableSigningException::class);

        $this->signer()->sign($this->batch(1));
    }

    public function test_connection_failure_is_retryable(): void
    {
        Http::fake(['*' => static fn () => throw new ConnectionException('operation timed out')]);

        $this->expectException(RetryableSigningException::class);

        $this->signer()->sign($this->batch(1));
    }

    public function test_422_is_permanent(): void
    {
        Http::fake(['*' => Http::response([], 422)]);

        $this->expectException(PermanentSigningException::class);

        $this->signer()->sign($this->batch(1));
    }

    public function test_invalid_json_is_retryable(): void
    {
        Http::fake(['*' => Http::response('not-json', 200)]);

        $this->expectException(RetryableSigningException::class);

        $this->signer()->sign($this->batch(1));
    }

    public function test_batch_id_mismatch_is_permanent(): void
    {
        Http::fake([
            '*' => Http::response([
                'batch_id' => '22222222-2222-4222-8222-222222222222',
                'results' => [['invoice_id' => 1, 'status' => 'signed']],
            ]),
        ]);

        $this->expectException(PermanentSigningException::class);

        $this->signer()->sign($this->batch(1));
    }

    public function test_unknown_invoice_id_is_permanent(): void
    {
        Http::fake([
            '*' => Http::response([
                'batch_id' => self::BATCH_ID,
                'results' => [['invoice_id' => 99, 'status' => 'signed']],
            ]),
        ]);

        $this->expectException(PermanentSigningException::class);

        $this->signer()->sign($this->batch(1));
    }

    public function test_missing_results_are_retryable(): void
    {
        Http::fake([
            '*' => Http::response([
                'batch_id' => self::BATCH_ID,
                'results' => [['invoice_id' => 1, 'status' => 'signed']],
            ]),
        ]);

        $this->expectException(RetryableSigningException::class);

        $this->signer()->sign($this->batch(1, 2));
    }

    private function signer(): FastApiInvoiceSigner
    {
        return new FastApiInvoiceSigner('http://fastapi.test');
    }

    private function batch(int ...$invoiceIds): SigningBatch
    {
        $invoices = [];

        foreach ($invoiceIds as $invoiceId) {
            $invoices[] = new SigningInvoice(
                invoiceId: $invoiceId,
                invoiceNumber: sprintf('INV-2026-%09d', $invoiceId),
                customerTaxId: 'NIT-900123456',
                amount: '1500.00',
                currency: 'COP',
                issuedAt: '2026-12-01T00:00:00Z',
            );
        }

        return new SigningBatch(self::BATCH_ID, $invoices);
    }
}
