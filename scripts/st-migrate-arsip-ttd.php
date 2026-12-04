<?php

/**
 * Pindahkan arsip hasil TTD dari folder legacy ke dokumen/disipliner/surat-teguran/{karyawan_id}/.
 *
 * Usage:
 *   php scripts/st-migrate-arsip-ttd.php
 *   php scripts/st-migrate-arsip-ttd.php --apply
 */

use App\Support\SuratTeguranTtdBasahStorage;
use Illuminate\Support\Facades\DB;

$app = require __DIR__ . '/../bootstrap/app.php';
$app->boot();

$apply = array_key_exists('apply', getopt('', ['apply']));

$rows = DB::table('surat_teguran_disipliner')
    ->where('is_active', true)
    ->whereNotNull('arsip_ttd_basah')
    ->where('arsip_ttd_basah', '!=', '')
    ->get(['id', 'karyawan_id', 'nomor_surat', 'arsip_ttd_basah']);

$plan = [];
$wouldMove = 0;

foreach ($rows as $row) {
    $names = SuratTeguranTtdBasahStorage::decodeList($row->arsip_ttd_basah);
    if ($names === []) {
        continue;
    }
    $karyawanId = (int) $row->karyawan_id;
    $nomor = (string) $row->nomor_surat;
    foreach ($names as $name) {
        $newRel = SuratTeguranTtdBasahStorage::toRelativePath($karyawanId, $name);
        $newAbs = public_path(str_replace('/', DIRECTORY_SEPARATOR, $newRel));
        $legacyRel = SuratTeguranTtdBasahStorage::legacyFolderRelative($nomor) . '/' . $name;
        $legacyAbs = public_path(str_replace('/', DIRECTORY_SEPARATOR, $legacyRel));
        if (is_file($newAbs)) {
            continue;
        }
        if (!is_file($legacyAbs)) {
            $plan[] = [
                'id' => $row->id,
                'nomor' => $nomor,
                'file' => $name,
                'action' => 'missing',
            ];
            continue;
        }
        $wouldMove++;
        $plan[] = [
            'id' => $row->id,
            'nomor' => $nomor,
            'file' => $name,
            'from' => $legacyRel,
            'to' => $newRel,
        ];
    }
}

echo 'Record dengan arsip: ' . $rows->count() . "\n";
echo 'File akan dipindah: ' . $wouldMove . "\n\n";
echo json_encode(array_slice($plan, 0, 20), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";

if (!$apply) {
    echo "\nAudit saja. Jalankan --apply untuk memindahkan.\n";
    exit(0);
}

$moved = 0;
foreach ($rows as $row) {
    $names = SuratTeguranTtdBasahStorage::decodeList($row->arsip_ttd_basah);
    $moved += SuratTeguranTtdBasahStorage::migrateFilesToKaryawanFolder(
        (int) $row->karyawan_id,
        (string) $row->nomor_surat,
        $names
    );
}

echo json_encode(['moved' => $moved], JSON_PRETTY_PRINT) . "\n";