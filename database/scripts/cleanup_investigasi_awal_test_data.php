<?php

/**
 * Bersihkan data transaksi tes modul Investigasi Awal (F1).
 *
 * Usage:
 *   php database/scripts/cleanup_investigasi_awal_test_data.php          # preview
 *   php database/scripts/cleanup_investigasi_awal_test_data.php --run    # eksekusi
 */

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->boot();

use App\Services\BakLaporanService;
use App\Support\InvestigasiBuktiPendukungStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$execute = in_array('--run', $argv, true);

$invTables = [
    'bak_investigasi_surat_sanksi',
    'bak_investigasi_status_logs',
    'bak_investigasi_berita_acara',
    'bak_investigasi_pengesahan',
    'bak_investigasi_tindak_lanjut',
    'bak_investigasi_pihak',
    'bak_investigasi',
];

echo $execute ? "=== EKSEKUSI PEMBERSIHAN INVESTIGASI AWAL ===\n" : "=== PREVIEW (tambahkan --run untuk eksekusi) ===\n\n";

foreach ($invTables as $table) {
    if (!Schema::hasTable($table)) {
        echo "{$table}: (tabel tidak ada)\n";
        continue;
    }
    echo "{$table}: " . DB::table($table)->count() . " baris\n";
}

$spawnCounts = [];
foreach (
    [
        'surat_teguran_disipliner' => 'st_spawn',
        'surat_peringatan_disipliner' => 'sp_spawn',
        'surat_pernyataan_ganti_rugi_disipliner' => 'gr_spawn',
    ] as $table => $label
) {
    if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'bak_investigasi_id')) {
        continue;
    }
    $spawnCounts[$label] = (int) DB::table($table)->where('bak_investigasi_id', '>', 0)->count();
    echo "{$label} ({$table}.bak_investigasi_id): {$spawnCounts[$label]} baris\n";
}

$investigasi = Schema::hasTable('bak_investigasi')
    ? DB::table('bak_investigasi')->select('id', 'no_document', 'status', 'file_path')->orderBy('id')->get()
    : collect();

echo "\nInvestigasi (" . $investigasi->count() . "):\n";
foreach ($investigasi as $row) {
    echo "  #{$row->id} {$row->no_document} | {$row->status}\n";
}

$buktiRoot = public_path(str_replace('/', DIRECTORY_SEPARATOR, InvestigasiBuktiPendukungStorage::PREFIX));
$buktiDirs = is_dir($buktiRoot) ? count(glob($buktiRoot . '/*', GLOB_ONLYDIR) ?: []) : 0;
echo "\nFolder bukti " . InvestigasiBuktiPendukungStorage::PREFIX . ": {$buktiDirs} subfolder\n";

if (!$execute) {
    echo "\nJalankan dengan --run untuk menghapus data di atas.\n";
    exit(0);
}

if ($investigasi->isEmpty()) {
    echo "\nTidak ada data investigasi yang perlu dibersihkan.\n";
    exit(0);
}

$investigasiIds = $investigasi->pluck('id')->map(static fn ($id) => (int) $id)->all();
$beritaAcaraIds = [];
if (Schema::hasTable('bak_investigasi_berita_acara')) {
    $beritaAcaraIds = DB::table('bak_investigasi_berita_acara')
        ->whereIn('bak_investigasi_id', $investigasiIds)
        ->pluck('berita_acara_id')
        ->map(static fn ($id) => (int) $id)
        ->filter(static fn ($id) => $id > 0)
        ->unique()
        ->values()
        ->all();
}

$pdfPaths = $investigasi
    ->map(static fn ($row) => (string) ($row->file_path ?? ''))
    ->filter(static fn ($p) => $p !== '')
    ->all();

DB::transaction(function () use ($investigasiIds, $invTables) {
    $deleteSpawn = static function (string $table) use ($investigasiIds): int {
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, 'bak_investigasi_id')) {
            return 0;
        }

        return DB::table($table)->whereIn('bak_investigasi_id', $investigasiIds)->delete();
    };

    // Urutan: dokumen turunan (GR → SP → ST) lalu pivot/log investigasi, terakhir header.
    if (Schema::hasTable('surat_pernyataan_ganti_rugi_disipliner')) {
        $grIds = DB::table('surat_pernyataan_ganti_rugi_disipliner')
            ->whereIn('bak_investigasi_id', $investigasiIds)
            ->pluck('id')
            ->map(static fn ($id) => (int) $id)
            ->all();
        if ($grIds !== [] && Schema::hasTable('denda_karyawan_disipliner')
            && Schema::hasColumn('denda_karyawan_disipliner', 'surat_ganti_rugi_id')
        ) {
            DB::table('denda_karyawan_disipliner')->whereIn('surat_ganti_rugi_id', $grIds)->delete();
        }
    }

    $deletedGr = $deleteSpawn('surat_pernyataan_ganti_rugi_disipliner');
    echo "gr_deleted: {$deletedGr}\n";

    if (Schema::hasTable('surat_teguran_disipliner') && Schema::hasColumn('surat_teguran_disipliner', 'surat_ganti_rugi_id')) {
        DB::table('surat_teguran_disipliner')
            ->whereIn('bak_investigasi_id', $investigasiIds)
            ->update(['surat_ganti_rugi_id' => null]);
    }

    $deletedSp = $deleteSpawn('surat_peringatan_disipliner');
    echo "sp_deleted: {$deletedSp}\n";

    $deletedSt = $deleteSpawn('surat_teguran_disipliner');
    echo "st_deleted: {$deletedSt}\n";

    foreach ($invTables as $table) {
        if (!Schema::hasTable($table)) {
            continue;
        }
        if ($table === 'bak_investigasi') {
            DB::table($table)->delete();
            echo "{$table}: dikosongkan\n";
            continue;
        }
        $n = DB::table($table)->delete();
        echo "{$table}: {$n} baris dihapus\n";
    }
});

if ($beritaAcaraIds !== []) {
    BakLaporanService::syncBeritaAcaraProsesFromInvestigasiIds($beritaAcaraIds);
    echo 'BAK diproses ulang: ' . count($beritaAcaraIds) . " nomor\n";
}

foreach ($pdfPaths as $relative) {
    $full = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($relative, '/')));
    if (is_file($full)) {
        @unlink($full);
    }
}

if (is_dir($buktiRoot)) {
    foreach (glob($buktiRoot . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
        foreach (glob($dir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        @rmdir($dir);
    }
}

echo "\nVerifikasi:\n";
foreach ($invTables as $table) {
    if (Schema::hasTable($table)) {
        echo "  {$table}: " . DB::table($table)->count() . " baris\n";
    }
}

echo "\nSelesai — Investigasi Awal siap untuk tes baru.\n";