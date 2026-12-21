<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backfill no_proforma_invoice untuk invoice tahun 2026 yang masih kosong.
 * - ISL/INV/xxxxx → ISL/PRO-INV/xxxxx
 * - ISL/IV/xxxxx  → ISL/PRO-IV/xxxxx
 * is_proforma_invoice TIDAK diubah (tetap default/nilai existing).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('invoice', 'no_proforma_invoice')) {
            return;
        }

        DB::table('invoice')
            ->select(['id', 'no_invoice', 'no_proforma_invoice'])
            ->where('tgl_invoice', '>=', '2026-01-01')
            ->where('tgl_invoice', '<', '2027-01-01')
            ->where(function ($q) {
                $q->whereNull('no_proforma_invoice')
                    ->orWhere('no_proforma_invoice', '');
            })
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $proforma = $this->deriveProformaInvoiceNumber((string) $row->no_invoice);
                    if ($proforma === null) {
                        continue;
                    }

                    // Hanya isi no_proforma_invoice — jangan sentuh is_proforma_invoice.
                    DB::table('invoice')
                        ->where('id', $row->id)
                        ->update(['no_proforma_invoice' => $proforma]);
                }
            });
    }

    public function down(): void
    {
        // Data backfill tidak di-rollback otomatis (aman untuk production).
    }

    private function deriveProformaInvoiceNumber(string $noInvoice): ?string
    {
        $parts = explode('/', $noInvoice);
        if (count($parts) < 3) {
            return null;
        }

        if ($parts[1] === 'INV') {
            $parts[1] = 'PRO-INV';
        } elseif ($parts[1] === 'IV') {
            $parts[1] = 'PRO-IV';
        } else {
            return null;
        }

        return implode('/', $parts);
    }
};
