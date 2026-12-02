<?php

declare(strict_types=1);

namespace App\Application\Invoices\DTO;

final readonly class SigningBatch
{
    public const MAX_INVOICES = 100;

    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    /**
     * @param list<SigningInvoice> $invoices
     */
    public function __construct(
        public string $batchId,
        public array $invoices,
    ) {
        if (preg_match(self::UUID_PATTERN, $batchId) !== 1) {
            throw new \InvalidArgumentException(sprintf('batch_id must be a UUID, got "%s".', $batchId));
        }

        $count = count($invoices);

        if ($count < 1 || $count > self::MAX_INVOICES) {
            throw new \InvalidArgumentException(sprintf(
                'A signing batch must contain between 1 and %d invoices, got %d.',
                self::MAX_INVOICES,
                $count,
            ));
        }
    }

    /**
     * @return array{batch_id: string, invoices: list<array<string, int|string>>}
     */
    public function toPayload(): array
    {
        return [
            'batch_id' => $this->batchId,
            'invoices' => array_map(
                static fn (SigningInvoice $invoice): array => $invoice->toArray(),
                $this->invoices,
            ),
        ];
    }
}
