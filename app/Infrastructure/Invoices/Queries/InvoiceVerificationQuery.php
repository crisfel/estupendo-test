<?php

declare(strict_types=1);

namespace App\Infrastructure\Invoices\Queries;

use Illuminate\Support\Facades\DB;

/**
 * Consultas de solo lectura para invoices:verify.
 */
final class InvoiceVerificationQuery
{
    /**
     * Fuentes permitidas para el conteo de duplicados. Evita identificadores
     * dinámicos aunque el método sea público para pruebas.
     *
     * @var array<string, list<string>>
     */
    private const DUPLICATE_SOURCES = [
        'invoices' => ['invoice_number'],
        'dispatch_outbox' => ['invoice_id'],
    ];

    /**
     * @return array<string, mixed>
     */
    public function collect(): array
    {
        $byStatus = [];

        foreach (DB::table('invoices')->select('status', DB::raw('COUNT(*) as total'))->groupBy('status')->get() as $row) {
            $byStatus[(string) $row->status] = (int) $row->total;
        }

        return [
            'total' => (int) DB::table('invoices')->count(),
            'by_status' => $byStatus,
            'sum_dispatch_count' => (int) DB::table('invoices')->sum('dispatch_count'),
            'max_dispatch_count' => (int) DB::table('invoices')->max('dispatch_count'),
            'duplicate_invoice_numbers' => $this->duplicateCount('invoices', 'invoice_number'),
            'outbox_total' => (int) DB::table('dispatch_outbox')->count(),
            'outbox_distinct_invoices' => (int) DB::table('dispatch_outbox')->distinct()->count('invoice_id'),
            'outbox_duplicate_invoices' => $this->duplicateCount('dispatch_outbox', 'invoice_id'),
            'signature_signed' => (int) DB::table('signature_requests')->where('status', 'signed')->count(),
            'signature_distinct_invoices' => (int) DB::table('signature_requests')->distinct()->count('invoice_id'),
            'signature_signed_for_invoices' => (int) DB::table('signature_requests as s')
                ->join('invoices as i', 'i.id', '=', 's.invoice_id')
                ->where('s.status', 'signed')
                ->count(),
            'signature_distinct_for_invoices' => (int) DB::table('signature_requests as s')
                ->join('invoices as i', 'i.id', '=', 's.invoice_id')
                ->where('s.status', 'signed')
                ->distinct()
                ->count('s.invoice_id'),
            'contingency_pending' => (int) DB::table('contingency_invoices')->where('status', 'pending')->count(),
            'stale_processing' => (int) DB::table('invoices')
                ->where('status', 'processing')
                ->whereRaw('processing_started_at < NOW(3) - INTERVAL 300 SECOND')
                ->count(),
        ];
    }

    /**
     * Cuenta grupos duplicados en SQL: nunca materializa las filas en PHP.
     *
     * Público para poder verificarlo con un doble de DB sin cargar datos.
     */
    public function duplicateCount(string $table, string $column): int
    {
        if (! isset(self::DUPLICATE_SOURCES[$table])
            || ! in_array($column, self::DUPLICATE_SOURCES[$table], true)
        ) {
            throw new \InvalidArgumentException(sprintf(
                'Unsupported duplicate-count source "%s.%s".',
                $table,
                $column,
            ));
        }

        $row = DB::selectOne(sprintf(
            'SELECT COUNT(*) AS total FROM (SELECT %s FROM %s GROUP BY %s HAVING COUNT(*) > 1) AS duplicates',
            $column,
            $table,
            $column,
        ));

        return (int) ($row->total ?? 0);
    }
}
