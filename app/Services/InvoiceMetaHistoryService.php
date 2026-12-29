<?php

namespace App\Services;

use App\Models\Invoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

class InvoiceMetaHistoryService
{
    public const ACTION_CREATE = 'Create Invoice';
    public const ACTION_EDIT = 'Edit';
    public const ACTION_CUSTOM = 'Switch to Custom';
    public const ACTION_ROLLBACK_CUSTOM = 'Rollback Custom';
    public const ACTION_SWITCH_PROFORMA = 'Switch to pro Invoice';
    public const ACTION_SWITCH_INVOICE = 'Switch to Invoice';
    public const ACTION_GENERATE = 'Generate';
    public const ACTION_EMAIL = 'Send Email';
    public const ACTION_UPLOAD_FILE = 'Upload File';
    public const ACTION_UPLOAD_PPH = 'Upload PPH';
    public const ACTION_CLEAR_FAKTUR = 'Clear Faktur';
    public const ACTION_DELETE_FILE = 'Delete File Upload';
    public const ACTION_APPROVE = 'Approve Manager';
    public const ACTION_DELETE = 'Delete';
    public const ACTION_VOID = 'Void';
    public const ACTION_PELUNASAN = 'Pelunasan';
    public const ACTION_HAPUS_PEMBAYARAN = 'Hapus Pembayaran';
    public const ACTION_UPLOAD_FAKTUR = 'Upload Faktur';
    public const ACTION_RELEASE_FAKTUR = 'Release Faktur';
    public const ACTION_KOREKSI_FAKTUR = 'Koreksi Faktur';
    public const ACTION_WHITELIST = 'Whitelist';
    public const ACTION_WITHDRAW = 'Withdraw';

    /** tgl_invoice hanya boleh berubah saat pelunasan jika lebih besar dari tanggal ini. */
    public const TGL_INVOICE_LOCKED_UNTIL = '2026-12-10';

    public static function parse($raw): array
    {
        if (is_array($raw)) {
            return array_values($raw);
        }

        $history = json_decode($raw ?: '[]', true);
        return is_array($history) ? array_values($history) : [];
    }

    public static function get(string $noInvoice): array
    {
        $noInvoice = trim($noInvoice);
        if ($noInvoice === '' || !self::hasColumn()) {
            return [];
        }

        $raw = Invoice::where('no_invoice', $noInvoice)
            ->orderByDesc('id')
            ->value('meta_history');

        return self::parse($raw);
    }

    public static function append(string $noInvoice, string $action, $by = null, array $extra = [], $at = null): void
    {
        $noInvoice = trim($noInvoice);
        $action = trim($action);
        if ($noInvoice === '' || $action === '' || !self::hasColumn()) {
            return;
        }

        $rows = Invoice::where('no_invoice', $noInvoice)
            ->lockForUpdate()
            ->get(['id', 'meta_history']);

        if ($rows->isEmpty()) {
            return;
        }

        $history = [];
        foreach ($rows as $row) {
            $parsed = self::parse($row->meta_history);
            if (count($parsed) > count($history)) {
                $history = $parsed;
            }
        }

        $entry = [
            'at' => Carbon::parse($at ?: Carbon::now())->toDateTimeString(),
            'action' => $action,
            'by' => self::resolveActor($by),
        ];

        foreach ($extra as $key => $value) {
            if ($key === 'by' || $value === null || $value === '') {
                continue;
            }
            $entry[$key] = $value;
        }

        $history[] = $entry;

        Invoice::where('no_invoice', $noInvoice)->update([
            'meta_history' => json_encode(array_values($history), JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * Saat pelunasan: tgl_invoice diganti ke tanggal pelunasan.
     * Mengembalikan tanggal invoice lama (Y-m-d) jika terjadi perubahan.
     */
    public static function applyInvoiceDateOnPelunasan(string $noInvoice, $tglPelunasan): ?string
    {
        return self::syncInvoiceDate($noInvoice, $tglPelunasan);
    }

    /**
     * Tanggal invoice asli sebelum pelunasan pertama, dari meta_history.
     */
    public static function originalInvoiceDate(string $noInvoice): ?string
    {
        foreach (self::get($noInvoice) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $action = (string) ($entry['action'] ?? '');
            if (!in_array($action, [self::ACTION_PELUNASAN, self::ACTION_WITHDRAW], true)) {
                continue;
            }
            $old = trim((string) ($entry['tgl_invoice_lama'] ?? ''));
            if ($old !== '') {
                return Carbon::parse($old)->toDateString();
            }
        }

        return null;
    }

    /**
     * Samakan tgl_invoice ke tanggal settlement.
     * Hanya untuk invoice bertanggal setelah TGL_INVOICE_LOCKED_UNTIL.
     * $tglTarget kosong = restore tanggal asli jika tersimpan di meta.
     * Mengembalikan tanggal sebelumnya (Y-m-d) jika berubah.
     */
    public static function syncInvoiceDate(string $noInvoice, $tglTarget = null): ?string
    {
        $noInvoice = trim($noInvoice);
        if ($noInvoice === '') {
            return null;
        }

        if (empty($tglTarget)) {
            $tglTarget = self::originalInvoiceDate($noInvoice);
            if (empty($tglTarget)) {
                return null;
            }
        }

        $row = Invoice::where('no_invoice', $noInvoice)
            ->where('is_active', true)
            ->lockForUpdate()
            ->orderBy('id')
            ->first(['tgl_invoice']);

        if (!$row || empty($row->tgl_invoice)) {
            return null;
        }

        $oldRaw = (string) $row->tgl_invoice;
        $oldDate = Carbon::parse($oldRaw)->toDateString();
        $newDate = Carbon::parse($tglTarget)->toDateString();

        // Invoice sampai dengan batas ini tanggalnya dikunci, tidak ikut tanggal pelunasan.
        if ($oldDate <= self::TGL_INVOICE_LOCKED_UNTIL) {
            return null;
        }

        if ($oldDate === $newDate) {
            return null;
        }

        $newValue = strlen($oldRaw) > 10
            ? Carbon::parse($newDate)->startOfDay()->format('Y-m-d H:i:s')
            : $newDate;

        Invoice::where('no_invoice', $noInvoice)
            ->where('is_active', true)
            ->update(['tgl_invoice' => $newValue]);

        return $oldDate;
    }

    public static function appendMany(array $noInvoices, string $action, $by = null): void
    {
        $unique = [];
        foreach ($noInvoices as $noInvoice) {
            $key = trim((string) $noInvoice);
            if ($key !== '') {
                $unique[$key] = true;
            }
        }

        foreach (array_keys($unique) as $noInvoice) {
            self::append($noInvoice, $action, $by);
        }
    }

    public static function appendByQuotationLike(string $baseQuotation, string $action, $by = null): void
    {
        $baseQuotation = trim($baseQuotation);
        if ($baseQuotation === '' || !self::hasColumn()) {
            return;
        }

        $noInvoices = Invoice::where('no_quotation', 'like', '%' . $baseQuotation . '%')
            ->where('is_active', true)
            ->distinct()
            ->pluck('no_invoice')
            ->all();

        self::appendMany($noInvoices, $action, $by);
    }

    private static function resolveActor($by = null): string
    {
        $explicit = trim((string) ($by ?? ''));
        return $explicit !== '' ? $explicit : 'System';
    }

    private static function hasColumn(): bool
    {
        static $hasColumn = null;
        if ($hasColumn === null) {
            $hasColumn = Schema::hasColumn('invoice', 'meta_history');
        }

        return $hasColumn;
    }
}
