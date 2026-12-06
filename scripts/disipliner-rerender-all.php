<?php

/**
 * Render ulang PDF disipliner (SP + ST) yang sudah punya file_path.
 *
 * Usage: php scripts/disipliner-rerender-all.php
 *        php scripts/disipliner-rerender-all.php --jenis=sp
 *        php scripts/disipliner-rerender-all.php --jenis=st
 */

use App\Models\SuratPeringatanDisipliner;
use App\Models\SuratTeguranDisipliner;
use App\Services\SuratPeringatanDocumentService;
use App\Services\SuratTeguranDocumentService;
use App\Support\SuratPeringatanStatus;
use Illuminate\Support\Facades\DB;

$app = require __DIR__ . '/../bootstrap/app.php';
$app->boot();

$opts = getopt('', ['jenis::']);
$jenisFilter = isset($opts['jenis']) ? strtolower(trim((string) $opts['jenis'])) : 'all';

$skipSp = [SuratPeringatanStatus::CANCELLED, SuratPeringatanStatus::VOID, SuratPeringatanStatus::TODO];
$skipSt = ['cancelled', 'void', 'todo'];

$spDoc = app(SuratPeringatanDocumentService::class);
$stDoc = app(SuratTeguranDocumentService::class);
$ok = 0;
$fail = [];

if ($jenisFilter === 'all' || $jenisFilter === 'sp') {
    $spIds = SuratPeringatanDisipliner::query()
        ->where('is_active', true)
        ->whereNotNull('file_path')
        ->where('file_path', '!=', '')
        ->whereNotIn('status', $skipSp)
        ->orderBy('id')
        ->pluck('id');

    foreach ($spIds as $id) {
        try {
            $detail = DB::table('surat_peringatan_disipliner as spd')
                ->leftJoin('master_karyawan as mk', 'spd.karyawan_id', '=', 'mk.id')
                ->leftJoin('master_divisi as md', 'mk.id_department', '=', 'md.id')
                ->where('spd.id', $id)
                ->where('spd.is_active', true)
                ->select(
                    'spd.*',
                    'mk.nik_karyawan',
                    'mk.nama_lengkap',
                    'mk.department',
                    'mk.jabatan',
                    'md.nama_divisi'
                )
                ->first();

            if ($detail === null) {
                throw new RuntimeException('Detail surat peringatan tidak ditemukan.');
            }

            $letter = SuratPeringatanDisipliner::query()->find($id);
            if ($letter === null) {
                throw new RuntimeException('Record surat peringatan tidak ditemukan.');
            }

            $spDoc->regenerateStoredPdf($letter, $detail);
            $ok++;
        } catch (Throwable $ex) {
            $fail[] = ['jenis' => 'sp', 'id' => (int) $id, 'error' => $ex->getMessage()];
        }
    }
}

if ($jenisFilter === 'all' || $jenisFilter === 'st') {
    $stIds = SuratTeguranDisipliner::query()
        ->where('is_active', true)
        ->whereNotNull('file_path')
        ->where('file_path', '!=', '')
        ->whereNotIn('status', $skipSt)
        ->orderBy('id')
        ->pluck('id');

    foreach ($stIds as $id) {
        try {
            $detail = DB::table('surat_teguran_disipliner as std')
                ->leftJoin('master_karyawan as mk', 'std.karyawan_id', '=', 'mk.id')
                ->leftJoin('master_divisi as md', 'mk.id_department', '=', 'md.id')
                ->where('std.id', $id)
                ->where('std.is_active', true)
                ->select(
                    'std.*',
                    'mk.nik_karyawan',
                    'mk.nama_lengkap',
                    'mk.department',
                    'mk.jabatan',
                    'md.nama_divisi'
                )
                ->first();

            if ($detail === null) {
                throw new RuntimeException('Detail surat teguran tidak ditemukan.');
            }

            $letter = SuratTeguranDisipliner::query()->find($id);
            if ($letter === null) {
                throw new RuntimeException('Record surat teguran tidak ditemukan.');
            }

            $stDoc->regenerateStoredPdf($letter, $detail);
            $ok++;
        } catch (Throwable $ex) {
            $fail[] = ['jenis' => 'st', 'id' => (int) $id, 'error' => $ex->getMessage()];
        }
    }
}

$spTotal = ($jenisFilter === 'all' || $jenisFilter === 'sp')
    ? (int) SuratPeringatanDisipliner::query()
        ->where('is_active', true)
        ->whereNotNull('file_path')
        ->where('file_path', '!=', '')
        ->whereNotIn('status', $skipSp)
        ->count()
    : 0;

$stTotal = ($jenisFilter === 'all' || $jenisFilter === 'st')
    ? (int) SuratTeguranDisipliner::query()
        ->where('is_active', true)
        ->whereNotNull('file_path')
        ->where('file_path', '!=', '')
        ->whereNotIn('status', $skipSt)
        ->count()
    : 0;

echo json_encode([
    'jenis' => $jenisFilter,
    'sp_total' => $spTotal,
    'st_total' => $stTotal,
    'ok' => $ok,
    'failed_count' => count($fail),
    'failed' => $fail,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

exit(count($fail) > 0 ? 1 : 0);