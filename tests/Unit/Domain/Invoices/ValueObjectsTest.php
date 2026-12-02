<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Invoices;

use App\Domain\Invoices\ValueObjects\BatchSize;
use App\Domain\Invoices\ValueObjects\ClaimToken;
use App\Domain\Invoices\ValueObjects\InvoiceId;
use App\Domain\Invoices\ValueObjects\ProcessingTimeout;
use PHPUnit\Framework\TestCase;

final class ValueObjectsTest extends TestCase
{
    public function test_invoice_id_rejects_non_positive_values(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        InvoiceId::fromInt(0);
    }

    public function test_batch_size_accepts_contract_boundaries(): void
    {
        self::assertSame(1, BatchSize::fromInt(1)->value());
        self::assertSame(1000, BatchSize::fromInt(1000)->value());
    }

    public function test_batch_size_rejects_out_of_range_values(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        BatchSize::fromInt(1001);
    }

    public function test_claim_token_generates_uuid_v4(): void
    {
        $token = ClaimToken::generate();

        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $token->value(),
        );
    }

    public function test_claim_token_rejects_invalid_value(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ClaimToken::fromString('not-a-uuid');
    }

    public function test_processing_timeout_allows_zero_and_rejects_negative(): void
    {
        self::assertSame(0, ProcessingTimeout::fromSeconds(0)->seconds());
        self::assertSame(300, ProcessingTimeout::fromSeconds(300)->seconds());

        $this->expectException(\InvalidArgumentException::class);

        ProcessingTimeout::fromSeconds(-1);
    }
}
