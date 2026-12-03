<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Case Code (no_document) & referensi investigasi untuk surat ganti rugi.
 */
class SuratGantiRugiReference
{
    public const PERIHAL_OBJEK_ASET = 'Pembayaran Ganti Rugi Aset Perusahaan (tanpa Jaminan)';

    public static function resolvePerihalForPdf(?object $letter): string
    {
        if ($letter === null) {
            return self::PERIHAL_OBJEK_ASET;
        }

        $jenis = strtolower(trim((string) ($letter->jenis_objek_ganti_rugi ?? 'aset')));
        if ($jenis === '' || $jenis === 'aset') {
            return self::PERIHAL_OBJEK_ASET;
        }

        $custom = trim((string) ($letter->perihal ?? ''));

        return $custom !== '' ? $custom : self::PERIHAL_OBJEK_ASET;
    }

    public static function caseCodeFromInvestigasiId(?int $investigasiId): ?string
    {
        $invId = (int) ($investigasiId ?? 0);
        if ($invId <= 0 || !Schema::hasTable('bak_investigasi')) {
            return null;
        }

        $code = trim((string) (DB::table('bak_investigasi')->where('id', $invId)->value('no_document') ?? ''));

        return $code !== '' ? $code : null;
    }

    /** Dokumen ganti rugi hasil ST / SP — tidak menampilkan nomor BAK di PDF. */
    public static function isFromSuratDisipliner(?object $letter): bool
    {
        if ($letter === null) {
            return false;
        }

        if ((int) ($letter->surat_teguran_id ?? 0) > 0) {
            return true;
        }

        if (Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'surat_peringatan_id')) {
            return (int) ($letter->surat_peringatan_id ?? 0) > 0;
        }

        return false;
    }
}