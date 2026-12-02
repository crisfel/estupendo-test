<?php

declare(strict_types=1);

namespace App\Application\Invoices\DTO;

final readonly class ReconcileReport
{
    public function __construct(
        public int $recovered,
        public int $signed,
        public int $outboxDone,
        public int $republished,
        public int $outboxFailed,
    ) {
    }

    /**
     * @return array<string, int>
     */
    public function toArray(): array
    {
        return [
            'recovered' => $this->recovered,
            'signed' => $this->signed,
            'outbox_done' => $this->outboxDone,
            'republished' => $this->republished,
            'outbox_failed' => $this->outboxFailed,
        ];
    }
}
