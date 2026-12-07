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

    public static function nomorSuratTeguranFromId(?int $suratTeguranId): ?string
    {
        $stId = (int) ($suratTeguranId ?? 0);
        if ($stId <= 0 || !Schema::hasTable('surat_teguran_disipliner')) {
            return null;
        }

        $nomor = trim((string) (DB::table('surat_teguran_disipliner')->where('id', $stId)->value('nomor_surat') ?? ''));

        return $nomor !== '' ? $nomor : null;
    }

    public static function nomorSuratPeringatanFromId(?int $suratPeringatanId): ?string
    {
        $spId = (int) ($suratPeringatanId ?? 0);
        if ($spId <= 0 || !Schema::hasTable('surat_peringatan_disipliner')) {
            return null;
        }

        $nomor = trim((string) (DB::table('surat_peringatan_disipliner')->where('id', $spId)->value('nomor_surat') ?? ''));

        return $nomor !== '' ? $nomor : null;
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

    public static function isFromInvestigasi(?object $letter): bool
    {
        if ($letter === null) {
            return false;
        }

        return (string) ($letter->source ?? '') === 'investigasi'
            && (int) ($letter->bak_investigasi_id ?? 0) > 0;
    }

    /**
     * @return list<string>
     */
    public static function nomorSuratTeguranListFromInvestigasi(int $investigasiId): array
    {
        if ($investigasiId <= 0 || !Schema::hasTable('surat_teguran_disipliner')) {
            return [];
        }

        $ids = [];
        if (Schema::hasTable('bak_investigasi_surat_sanksi')) {
            $ids = DB::table('bak_investigasi_surat_sanksi')
                ->where('bak_investigasi_id', $investigasiId)
                ->where('jenis', 'st')
                ->pluck('surat_id')
                ->map(static fn ($id) => (int) $id)
                ->filter(static fn ($id) => $id > 0)
                ->values()
                ->all();
        }

        $query = DB::table('surat_teguran_disipliner')
            ->where('is_active', true)
            ->where('status', '!=', 'void');
        if ($ids !== []) {
            $query->whereIn('id', $ids);
        } elseif (Schema::hasColumn('surat_teguran_disipliner', 'bak_investigasi_id')) {
            $query->where('bak_investigasi_id', $investigasiId);
        } else {
            return [];
        }

        return $query->orderBy('id')
            ->pluck('nomor_surat')
            ->map(static fn ($nomor) => trim((string) $nomor))
            ->filter(static fn ($nomor) => $nomor !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    public static function nomorSuratPeringatanListFromInvestigasi(int $investigasiId): array
    {
        if ($investigasiId <= 0 || !Schema::hasTable('surat_peringatan_disipliner')) {
            return [];
        }

        $ids = [];
        if (Schema::hasTable('bak_investigasi_surat_sanksi')) {
            $ids = DB::table('bak_investigasi_surat_sanksi')
                ->where('bak_investigasi_id', $investigasiId)
                ->where('jenis', 'sp')
                ->pluck('surat_id')
                ->map(static fn ($id) => (int) $id)
                ->filter(static fn ($id) => $id > 0)
                ->values()
                ->all();
        }

        $query = DB::table('surat_peringatan_disipliner')
            ->where('is_active', true)
            ->where('status', '!=', 'void');
        if ($ids !== []) {
            $query->whereIn('id', $ids);
        } elseif (Schema::hasColumn('surat_peringatan_disipliner', 'bak_investigasi_id')) {
            $query->where('bak_investigasi_id', $investigasiId);
        } else {
            return [];
        }

        return $query->orderBy('id')
            ->pluck('nomor_surat')
            ->map(static fn ($nomor) => trim((string) $nomor))
            ->filter(static fn ($nomor) => $nomor !== '')
            ->unique()
            ->values()
            ->all();
    }
}