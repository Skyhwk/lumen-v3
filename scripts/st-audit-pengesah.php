<?php

/**
 * Audit / backfill pengesah surat teguran (Manager Legal & Disciplinary dari master karyawan).
 *
 * Usage:
 *   php scripts/st-audit-pengesah.php
 *   php scripts/st-audit-pengesah.php --apply --rerender
 *   php scripts/st-audit-pengesah.php --apply --rerender --dry-run
 */

use App\Services\DisiplinerPdfFixingService;
use App\Models\SuratTeguranDisipliner;
use App\Support\SuratTeguranDefaultSigner;
use App\Support\SuratTeguranStatus;
use Illuminate\Support\Facades\DB;

$app = require __DIR__ . '/../bootstrap/app.php';
$app->boot();

$opts = getopt('', ['apply', 'rerender', 'dry-run']);
$apply = array_key_exists('apply', $opts);
$rerender = array_key_exists('rerender', $opts);
$dryRun = array_key_exists('dry-run', $opts);

$signer = SuratTeguranDefaultSigner::resolve();
if ($signer['nama'] === '') {
    fwrite(STDERR, "Pengesah default tidak ditemukan di master_karyawan.\n");
    exit(1);
}

echo "Signer target: {$signer['nama']} (id={$signer['karyawan_id']}, jabatan={$signer['jabatan']})\n";

$postStatuses = SuratTeguranStatus::postPengesahanStatuses();
$needle = mb_strtolower($signer['nama'], 'UTF-8');

$query = SuratTeguranDisipliner::query()
    ->where('is_active', true)
    ->whereIn('status', $postStatuses)
    ->where(function ($q) use ($needle) {
        $q->whereNull('nama_penandatangan')
            ->orWhere('nama_penandatangan', '')
            ->orWhereRaw('LOWER(nama_penandatangan) NOT LIKE ?', ['%stephanie%']);
    })
    ->orderBy('id');

$letters = $query->get(['id', 'nomor_surat', 'status', 'nama_penandatangan', 'jabatan_penandatangan', 'published_by']);

echo 'Dokumen perlu disesuaikan: ' . $letters->count() . "\n\n";

$preview = $letters->take(25)->map(static fn ($r) => [
    'id' => $r->id,
    'nomor' => $r->nomor_surat,
    'status' => $r->status,
    'nama_penandatangan' => $r->nama_penandatangan,
    'jabatan_penandatangan' => $r->jabatan_penandatangan,
    'published_by' => $r->published_by,
])->values();

echo json_encode($preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

if (!$apply) {
    echo "\nMode baca saja. Jalankan dengan --apply untuk update DB";
    if ($rerender) {
        echo ' dan --rerender untuk PDF';
    }
    echo ".\n";
    exit(0);
}

$updated = 0;
$rendered = 0;
$failed = [];

/** @var DisiplinerPdfFixingService $fix */
$fix = app(DisiplinerPdfFixingService::class);

foreach ($letters as $letter) {
    try {
        if (!$dryRun) {
            DB::table('surat_teguran_disipliner')
                ->where('id', $letter->id)
                ->update([
                    'nama_penandatangan' => $signer['nama'] ?: null,
                    'jabatan_penandatangan' => $signer['jabatan'] ?: null,
                    'published_by' => $signer['published_by'] ?: $letter->published_by,
                ]);
        }
        $updated++;

        if ($rerender && !$dryRun) {
            $fix->regenerate(DisiplinerPdfFixingService::JENIS_ST, (int) $letter->id);
            $rendered++;
        }
    } catch (Throwable $ex) {
        $failed[] = [
            'id' => $letter->id,
            'nomor' => $letter->nomor_surat,
            'error' => $ex->getMessage(),
        ];
    }
}

echo json_encode([
    'dry_run' => $dryRun,
    'signer' => $signer,
    'updated' => $updated,
    'rerendered' => $rendered,
    'failed' => $failed,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";