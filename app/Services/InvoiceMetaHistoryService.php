<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\RecordPembayaranInvoice;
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
    public const ACTION_PARTIAL_PAYMENT = 'Pembayaran Sebagian';
    public const ACTION_ADDITIONAL_PAYMENT = 'Pembayaran Tambahan';
    public const ACTION_PELUNASAN = 'Pelunasan';
    public const ACTION_HAPUS_PEMBAYARAN = 'Hapus Pembayaran';
    public const ACTION_UPLOAD_FAKTUR = 'Upload Faktur';
    public const ACTION_RELEASE_FAKTUR = 'Release Faktur';
    public const ACTION_KOREKSI_FAKTUR = 'Koreksi Faktur';
    public const ACTION_WHITELIST = 'Whitelist';
    public const ACTION_WITHDRAW = 'Withdraw';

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

    public static function recordPayment(string $noInvoice, ?float $previousBalance, float $balance, $by): bool
    {
        $alreadyPaid = $previousBalance !== null && $previousBalance <= 0;
        if ($alreadyPaid || $balance > 0) {
            self::append($noInvoice, $alreadyPaid ? self::ACTION_ADDITIONAL_PAYMENT : self::ACTION_PARTIAL_PAYMENT, $by);
            return false;
        }

        // Gunakan tanggal pembayaran pertama meskipun transaksi diinput tidak berurutan.
        $firstPayment = RecordPembayaranInvoice::where('no_invoice', $noInvoice)
            ->where('is_active', true)
            ->where('nilai_pembayaran', '>', 0)
            ->min('tgl_pembayaran');

        $oldDate = self::applyInvoiceDateOnPelunasan($noInvoice, $firstPayment);
        self::append($noInvoice, self::ACTION_PELUNASAN, $by, $oldDate ? [
            'tgl_invoice_lama' => $oldDate,
            'tgl_invoice_baru' => Carbon::parse($firstPayment)->toDateString(),
        ] : []);

        return $oldDate !== null;
    }

    public static function applyInvoiceDateOnPelunasan(string $noInvoice, $tglPelunasan): ?string
    {
        $noInvoice = trim($noInvoice);
        if ($noInvoice === '' || empty($tglPelunasan)) {
            return null;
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
        $newDate = Carbon::parse($tglPelunasan)->toDateString();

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
