<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * QR dokumen invoice final + proforma (file terpisah per nomor dokumen).
 */
class GenerateQrInvoiceDocument
{
    public static function ensureForInvoice(string $noInvoice, ?string $noProforma, array $meta): void
    {
        self::ensure($noInvoice, $meta, false);

        $proforma = $noProforma !== null ? trim($noProforma) : '';
        if ($proforma !== '') {
            self::ensure($proforma, $meta, true);
        }
    }

    /**
     * @param  array{nama_customer?:string,nama_perusahaan?:string,tgl_invoice?:mixed,nama_pj?:string,jabatan_pj?:string,created_by?:string}  $meta
     */
    public static function ensure(string $noDocument, array $meta, bool $isProforma = false): void
    {
        $noDocument = trim($noDocument);
        if ($noDocument === '') {
            return;
        }

        if (($GLOBALS['APP_ENV'] ?? $_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: null) === 'testing') {
            return;
        }

        $filename = str_replace('/', '_', $noDocument);
        $dir = public_path('qr_documents');
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        $path = $dir . DIRECTORY_SEPARATOR . $filename . '.svg';
        $existingQr = DB::table('qr_documents')
            ->where('file', $filename)
            ->where('type_document', 'invoice')
            ->first(['kode_qr']);

        if ($existingQr && is_file($path)) {
            return;
        }

        $link = 'https://www.intilab.com/validation/';
        $code = $existingQr->kode_qr ?? ('isldc' . (int) floor(microtime(true) * 1000)
            . ($isProforma ? 'p' : 'i')
            . substr(str_replace('.', '', uniqid('', true)), -6));

        $svg = (string) QrCode::size(200)->generate($link . $code);
        if (file_put_contents($path, $svg) !== strlen($svg)) {
            throw new \RuntimeException("Gagal membuat QR untuk dokumen {$noDocument}.");
        }

        if ($existingQr) {
            return;
        }

        $customer = $meta['nama_customer']
            ?? $meta['nama_perusahaan']
            ?? null;

        $tgl = $meta['tgl_invoice'] ?? null;
        $tanggalPengesahan = $tgl
            ? Carbon::parse($tgl)->locale('id')->isoFormat('DD MMMM YYYY')
            : Carbon::now()->locale('id')->isoFormat('DD MMMM YYYY');

        DB::table('qr_documents')->insert([
            'type_document' => 'invoice',
            'kode_qr' => $code,
            'file' => $filename,
            'data' => json_encode([
                'no_document' => $noDocument,
                'nama_customer' => $customer,
                'type_document' => $isProforma ? 'proforma invoice' : 'invoice',
                'Tanggal_Pengesahan' => $tanggalPengesahan,
                'Disahkan_Oleh' => $meta['nama_pj'] ?? null,
                'Jabatan' => $meta['jabatan_pj'] ?? null,
            ]),
            'created_at' => Carbon::now(),
            'created_by' => $meta['created_by'] ?? 'System',
        ]);
    }
}
