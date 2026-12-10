<?php

namespace App\Services;

use App\Models\Invoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class InvoiceNumber
{
    public static function next(string $account, string $accountType, string $year): string
    {
        $shortYear = substr($year, -2);
        $prefix = $accountType === 'ppn' ? 'INV' : 'IV';

        $lastInvoice = Invoice::where('rekening', $account)
            ->whereYear('tgl_invoice', $year)
            ->where('no_invoice', 'like', "ISL/{$prefix}/{$shortYear}%")
            ->orderBy('no_invoice', 'desc')
            ->value('no_invoice');

        $firstSequence = $year === '2024'
            ? ($accountType === 'ppn' ? '06767' : '00531')
            : '00001';
        $sequence = $lastInvoice
            ? str_pad((int) substr($lastInvoice, -5) + 1, 5, '0', STR_PAD_LEFT)
            : $firstSequence;

        return "ISL/{$prefix}/{$shortYear}{$sequence}";
    }

    public static function proformaFields(string $number): array
    {
        $proforma = self::proforma($number);

        return [
            'no_proforma_invoice' => $proforma,
            'is_proforma_invoice' => $proforma !== null ? 1 : 0,
        ];
    }

    public static function proforma(string $number): ?string
    {
        $parts = explode('/', $number);
        if (count($parts) < 3 || !in_array($parts[1], ['INV', 'IV'], true)) {
            return null;
        }

        $parts[1] = 'PRO-' . $parts[1];

        return implode('/', $parts);
    }

    public static function acquireCreationLock(): string
    {
        $name = 'invoice-create-' . Carbon::now()->format('Y');
        $result = DB::select('SELECT GET_LOCK(?, 30) AS acquired', [$name], false);
        if ((int) ($result[0]->acquired ?? 0) !== 1) {
            throw new \RuntimeException('Gagal mendapatkan lock create invoice: ' . $name);
        }

        return $name;
    }

    public static function releaseCreationLock(string $name): void
    {
        DB::select('SELECT RELEASE_LOCK(?)', [$name], false);
    }
}
