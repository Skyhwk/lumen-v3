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
            ->get(['id', 'tgl_pembayaran', 'nilai_pembayaran', 'lebih_bayar']);

        $cashPaid = (float) $records->sum(function ($row) {
            return (float) ($row->nilai_pembayaran ?? 0);
        });

        // Data lama bisa punya nilai_pelunasan tanpa record. Jangan dihapus saat sync withdraw.
        if ($recordCount === 0) {
            $cashPaid = (float) $rows->max(function ($row) {
                return (float) ($row->nilai_pelunasan ?? 0);
            });
        }

        $withdrawPaid = (float) Withdraw::where('no_invoice', $noInvoice)->sum('nilai_pembayaran');
        $totalPaid = $cashPaid + $withdrawPaid;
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

        if ($recordCount > 0) {
            self::allocateCashToRows($rows, $cashPaid, $firstCashDate, $opts);
        }

        $wasProforma = $rows->contains(function ($row) {
            return (int) ($row->is_proforma_invoice ?? 0) === 1;
        });
        $hasProformaNo = $rows->contains(function ($row) {
            return !empty($row->no_proforma_invoice);
        });

        $becameFinal = false;
        $becameProforma = false;

        if ($settled && $wasProforma) {
            Invoice::where('no_invoice', $noInvoice)
                ->where('is_active', true)
                ->update(['is_proforma_invoice' => 0]);
            $becameFinal = true;
        } elseif (!$settled && !$wasProforma && $hasProformaNo) {
            Invoice::where('no_invoice', $noInvoice)
                ->where('is_active', true)
                ->update(['is_proforma_invoice' => 1]);
            $becameProforma = true;
        }

        // Tanggal invoice hanya diganti saat lunas, pakai pembayaran aktif paling awal.
        // Belum lunas / batal: kembalikan tanggal invoice asli.
        $dateTarget = $settled ? ($settlementDate ?: $firstCashDate) : null;
        $tglInvoiceLama = InvoiceMetaHistoryService::syncInvoiceDate($noInvoice, $dateTarget);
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
            'cash_paid' => $cashPaid,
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

        if (!empty($sync['became_proforma'])) {
            InvoiceMetaHistoryService::append($noInvoice, InvoiceMetaHistoryService::ACTION_SWITCH_PROFORMA, $by);
        }
    }

    private static function allocateCashToRows($rows, float $cashPaid, $tglPelunasan, array $opts): void
    {
        $remaining = $cashPaid;
        $lastIndex = $rows->count() - 1;
        $lebihBayar = array_key_exists('lebih_bayar', $opts) ? (float) $opts['lebih_bayar'] : null;
        $keterangan = array_key_exists('keterangan', $opts) ? $opts['keterangan'] : null;
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $updatedBy = $opts['updated_by'] ?? null;

        foreach ($rows as $index => $row) {
            $cap = max(0, (float) ($row->nilai_tagihan ?? $row->total_tagihan ?? 0));
            $bayar = $index === $lastIndex ? $remaining : min($remaining, $cap);
            if ($bayar < 0) {
                $bayar = 0;
            }

            $update = [
                'nilai_pelunasan' => $bayar > 0 ? $bayar : null,
                'tgl_pelunasan' => $bayar > 0 ? $tglPelunasan : null,
                'updated_at' => $now,
            ];

            if ($updatedBy) {
                $update['updated_by'] = $updatedBy;
            }

            if ($keterangan !== null) {
                $update['keterangan_pelunasan'] = $keterangan;
            }

            if ($cashPaid <= 0) {
                $update['lebih_bayar'] = null;
            } elseif ($lebihBayar !== null) {
                $update['lebih_bayar'] = $index === $lastIndex && $lebihBayar > 0 ? $lebihBayar : null;
            }

            Invoice::where('id', $row->id)->update($update);
            $remaining -= $bayar;
        }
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
