<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\RecordPembayaranInvoice;
use App\Models\Withdraw;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class InvoiceSettlementService
{
    public const LUNAS_TOLERANCE = 10;

    /**
     * Hitung ulang nilai/tanggal pelunasan, tanggal invoice, dan flag proforma
     * dari record pembayaran aktif + withdraw.
     */
    public static function syncFromPayments(string $noInvoice, $by = null, array $opts = []): array
    {
        $noInvoice = trim($noInvoice);
        $empty = [
            'no_invoice' => $noInvoice,
            'settled' => false,
            'became_final' => false,
            'became_proforma' => false,
            'date_changed' => false,
            'tgl_invoice_lama' => null,
            'tgl_pelunasan' => null,
        ];

        if ($noInvoice === '') {
            return $empty;
        }

        $rows = Invoice::where('no_invoice', $noInvoice)
            ->where('is_active', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($rows->isEmpty()) {
            return $empty;
        }

        $tagihan = (float) $rows->sum(function ($row) {
            return (float) ($row->nilai_tagihan ?? $row->total_tagihan ?? 0);
        });

        $recordCount = RecordPembayaranInvoice::where('no_invoice', $noInvoice)->count();
        $records = RecordPembayaranInvoice::where('no_invoice', $noInvoice)
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['id', 'tgl_pembayaran', 'nilai_pembayaran', 'nilai_pengurangan', 'lebih_bayar']);

        $cashPaid = (float) $records->sum(function ($row) {
            return (float) ($row->nilai_pembayaran ?? 0);
        });
        $recordPengurangan = (float) $records->sum(function ($row) {
            return (float) ($row->nilai_pengurangan ?? 0);
        });

        // Data lama bisa punya nilai_pelunasan tanpa record. Jangan dihapus saat sync withdraw.
        if ($recordCount === 0) {
            $cashPaid = (float) $rows->max(function ($row) {
                return (float) ($row->nilai_pelunasan ?? 0);
            });
        }

        $withdrawPaid = (float) Withdraw::where('no_invoice', $noInvoice)->sum('nilai_pembayaran');
        // Sales-in: pengurangan sudah masuk withdraw. Pelunasan manual: pengurangan nempel di record.
        $adjustPaid = $withdrawPaid > 0 ? $withdrawPaid : $recordPengurangan;
        $allocatePaid = $cashPaid + ($withdrawPaid > 0 ? 0 : $recordPengurangan);
        $totalPaid = $cashPaid + $adjustPaid;
        $settled = $totalPaid > 0 && ($totalPaid + self::LUNAS_TOLERANCE) >= $tagihan && $tagihan > 0;

        $firstCashDate = null;
        if ($recordCount === 0) {
            foreach ($rows as $row) {
                if (empty($row->tgl_pelunasan)) {
                    continue;
                }
                $date = Carbon::parse($row->tgl_pelunasan)->toDateString();
                if ($firstCashDate === null || $date < $firstCashDate) {
                    $firstCashDate = $date;
                }
            }
        } else {
            foreach ($records as $record) {
                if (empty($record->tgl_pembayaran)) {
                    continue;
                }
                $date = Carbon::parse($record->tgl_pembayaran)->toDateString();
                if ($firstCashDate === null || $date < $firstCashDate) {
                    $firstCashDate = $date;
                }
            }
        }

        $firstWithdrawDate = null;
        if ($withdrawPaid > 0) {
            $firstWithdrawAt = Withdraw::where('no_invoice', $noInvoice)->min('created_at');
            if (!empty($firstWithdrawAt)) {
                $firstWithdrawDate = Carbon::parse($firstWithdrawAt)->toDateString();
            }
        }

        $settlementDate = $firstCashDate;
        if ($settled && $firstWithdrawDate && $settlementDate === null) {
            $settlementDate = $firstWithdrawDate;
        }

        // Nilai pelunasan tetap ditulis oleh alur lama di uang masuk / invoice.
        // Service ini hanya mengurus tanggal, proforma, summary, dan PDF.

        $wasProforma = $rows->contains(function ($row) {
            return (int) ($row->is_proforma_invoice ?? 0) === 1;
        });

        $becameFinal = false;
        $becameProforma = false;

        // Lunas → invoice biasa. Penghapusan pelunasan/withdraw tidak mengembalikan ke proforma.
        if ($settled && $wasProforma) {
            Invoice::where('no_invoice', $noInvoice)
                ->where('is_active', true)
                ->update(['is_proforma_invoice' => 0]);
            $becameFinal = true;
        }

        // Tanggal invoice hanya di-update saat lunas, pakai pembayaran aktif paling awal.
        $tglInvoiceLama = null;
        if ($settled) {
            $dateTarget = $settlementDate ?: $firstCashDate;
            $tglInvoiceLama = InvoiceMetaHistoryService::syncInvoiceDate($noInvoice, $dateTarget);
        }
        $dateChanged = $tglInvoiceLama !== null;

        if ($dateChanged || $becameFinal || $becameProforma) {
            (new RenderInvoice())->renderInvoicePair($noInvoice);
        }

        if ($settled) {
            self::syncPortalPdf($noInvoice);
        }

        SummaryInvoiceSync::upsertByNoInvoice($noInvoice);

        return [
            'no_invoice' => $noInvoice,
            'settled' => $settled,
            'became_final' => $becameFinal,
            'became_proforma' => $becameProforma,
            'date_changed' => $dateChanged,
            'tgl_invoice_lama' => $tglInvoiceLama,
            'tgl_pelunasan' => $cashPaid > 0 ? $firstCashDate : ($settled ? $settlementDate : null),
            'cash_paid' => $allocatePaid,
            'withdraw_paid' => $withdrawPaid,
            'tagihan' => $tagihan,
            'by' => $by,
        ];
    }

    public static function firstActivePaymentDate(string $noInvoice): ?string
    {
        $noInvoice = trim($noInvoice);
        if ($noInvoice === '') {
            return null;
        }

        $firstCash = RecordPembayaranInvoice::where('no_invoice', $noInvoice)
            ->where('is_active', true)
            ->whereNotNull('tgl_pembayaran')
            ->min('tgl_pembayaran');

        if (!empty($firstCash)) {
            return Carbon::parse($firstCash)->toDateString();
        }

        $firstWithdraw = Withdraw::where('no_invoice', $noInvoice)->min('created_at');
        return !empty($firstWithdraw) ? Carbon::parse($firstWithdraw)->toDateString() : null;
    }

    public static function appendSwitchHistory(array $sync, $by = null): void
    {
        $noInvoice = $sync['no_invoice'] ?? '';
        if ($noInvoice === '') {
            return;
        }

        if (!empty($sync['became_final'])) {
            InvoiceMetaHistoryService::append($noInvoice, InvoiceMetaHistoryService::ACTION_SWITCH_INVOICE, $by);
        }

    }

    /**
     * Penghapusan pembayaran per sales_in_detail.
     * Mode invoice multi penawaran: FIFO dibalik dari record belakang.
     * Mode QT / nilai sama: kurangi semua record.
     */
    public static function subtractPelunasan(string $noInvoice, float $amount, $by = null, $clearLebihBayar = false, $noPenawaran = null): void
    {
        $noInvoice = trim($noInvoice);
        $amount = (float) $amount;
        if ($noInvoice === '' || $amount <= 0) {
            return;
        }

        $rows = Invoice::where('no_invoice', $noInvoice)
            ->where('is_active', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($rows->isEmpty()) {
            return;
        }

        $now = Carbon::now()->format('Y-m-d H:i:s');
        $fifoInvoiceMode = self::penawaranCount($noPenawaran) > 1;

        if (!$fifoInvoiceMode) {
            $values = $rows->map(function ($row) {
                return round((float) ($row->nilai_pelunasan ?? 0), 2);
            });
            $allSame = $rows->count() > 1
                && $values->unique()->count() === 1
                && (float) $values->first() > 0;

            if ($allSame) {
                $next = max(0, (float) $values->first() - $amount);
                foreach ($rows as $row) {
                    self::writeRowPelunasan($row, $next, $by, $now, $clearLebihBayar);
                }
                return;
            }
        }

        $remain = $amount;
        foreach ($rows->reverse() as $row) {
            if ($remain <= 0) {
                break;
            }
            $current = (float) ($row->nilai_pelunasan ?? 0);
            if ($current <= 0) {
                continue;
            }
            $cut = min($current, $remain);
            self::writeRowPelunasan($row, $current - $cut, $by, $now, $clearLebihBayar);
            $remain -= $cut;
        }
    }

    private static function penawaranCount($noPenawaran): int
    {
        $parts = array_values(array_filter(array_map('trim', explode(',', (string) $noPenawaran)), function ($value) {
            return $value !== '';
        }));

        return count($parts);
    }

    private static function writeRowPelunasan($row, float $amount, $by, string $now, bool $clearLebihBayar): void
    {
        $update = [
            'nilai_pelunasan' => $amount > 0 ? $amount : null,
            'tgl_pelunasan' => $amount > 0 ? $row->tgl_pelunasan : null,
            'updated_at' => $now,
        ];
        if ($by) {
            $update['updated_by'] = $by;
        }
        if ($clearLebihBayar || $amount <= 0) {
            $update['lebih_bayar'] = null;
        }
        if ($amount <= 0) {
            $update['keterangan_pelunasan'] = null;
        }

        Invoice::where('id', $row->id)->update($update);
    }

    private static function syncPortalPdf(string $noInvoice): void
    {
        $finalRow = Invoice::where('no_invoice', $noInvoice)
            ->where('is_active', true)
            ->first(['id_token', 'upload_file', 'filename']);

        $finalPdf = $finalRow
            ? trim((string) ($finalRow->upload_file ?: $finalRow->filename ?: ''))
            : '';

        if ($finalRow && !empty($finalRow->id_token) && $finalPdf !== '') {
            DB::table('generate_link_quotation')
                ->where('id', $finalRow->id_token)
                ->where('quotation_status', 'INVOICE')
                ->update(['fileName_pdf' => $finalPdf]);
        }
    }
}
