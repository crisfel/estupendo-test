<?php

declare(strict_types=1);

namespace App\Domain\Invoices;

use App\Domain\Invoices\Exceptions\InvalidInvoiceTransition;

/**
 * Estado de una factura y transiciones admitidas por el contrato aprobado.
 *
 * Las únicas transiciones habilitadas son las que producen los comandos y el
 * job implementados en TECH-250K-001:
 *
 *  - pending    -> queued     invoices:dispatch
 *  - queued     -> processing SignInvoiceBatchJob (reclamo)
 *  - processing -> queued     invoices:recover-stale / recuperación de invoices:dispatch
 *  - processing -> signed     SignInvoiceBatchJob (resultado signed)
 *  - processing -> failed     SignInvoiceBatchJob (failed, contingency o error 4xx)
 *  - failed     -> signed     invoices:reconcile (la firma llegó después)
 *
 * `dead_letter` existe en el enum MySQL, pero ningún comando del contrato
 * aprobado lo produce. Se trata como estado terminal reservado: cualquier
 * transición hacia él es inválida para no inventar reglas de negocio.
 */
enum InvoiceStatus: string
{
    case Pending = 'pending';
    case Queued = 'queued';
    case Processing = 'processing';
    case Signed = 'signed';
    case Failed = 'failed';
    case DeadLetter = 'dead_letter';

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Pending => [self::Queued],
            self::Queued => [self::Processing],
            self::Processing => [self::Queued, self::Signed, self::Failed],
            self::Failed => [self::Signed],
            self::Signed, self::DeadLetter => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    /**
     * @throws InvalidInvoiceTransition
     */
    public function transitionTo(self $target): self
    {
        if (! $this->canTransitionTo($target)) {
            throw InvalidInvoiceTransition::between($this, $target);
        }

        return $target;
    }

    public function isTerminal(): bool
    {
        return $this->allowedTransitions() === [];
    }

    public static function fromDatabase(string $value): self
    {
        return self::tryFrom($value)
            ?? throw new \InvalidArgumentException(sprintf('Unknown invoice status "%s".', $value));
    }
}
