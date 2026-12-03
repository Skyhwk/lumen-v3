<?php

/**
 * Normalisasi kolom uraian_pelanggaran ke JSON array (format baru).
 *
 * Usage:
 *   php scripts/st-migrate-uraian.php
 *   php scripts/st-migrate-uraian.php --apply
 *   php scripts/st-migrate-uraian.php --apply --rerender
 */

use App\Models\SuratTeguranDisipliner;
use App\Services\DisiplinerPdfFixingService;
use App\Support\SuratTeguranListField;
use App\Support\SuratTeguranStatus;
use Illuminate\Support\Facades\DB;

$app = require __DIR__ . '/../bootstrap/app.php';
$app->boot();

$opts = getopt('', ['apply', 'rerender']);
$apply = array_key_exists('apply', $opts);
$rerender = array_key_exists('rerender', $opts);

function isStoredJsonArray(string $raw): bool
{
    $raw = trim($raw);
    if ($raw === '' || $raw[0] !== '[') {
        return false;
    }
    $decoded = json_decode($raw, true);

    return json_last_error() === JSON_ERROR_NONE && is_array($decoded);
}

$rows = DB::table('surat_teguran_disipliner')
    ->where('is_active', true)
    ->whereNotNull('uraian_pelanggaran')
    ->where('uraian_pelanggaran', '!=', '')
    ->orderBy('id')
    ->get(['id', 'nomor_surat', 'status', 'uraian_pelanggaran']);

$needs = [];
foreach ($rows as $row) {
    $raw = (string) $row->uraian_pelanggaran;
    $encoded = SuratTeguranListField::encode($raw);
    if ($encoded === '' && trim($raw) === '') {
        continue;
    }
    if (isStoredJsonArray($raw)) {
        $sameItems = SuratTeguranListField::decode($raw) === SuratTeguranListField::decode($encoded);
        if ($sameItems && $encoded !== '') {
            continue;
        }
    }
    if ($encoded !== $raw) {
    $items = SuratTeguranListField::decode($raw);
    $needs[] = [
      'id' => (int) $row->id,
      'nomor' => $row->nomor_surat,
      'status' => $row->status,
      'before_len' => strlen($raw),
      'item_count' => count($items),
      'preview' => mb_substr(SuratTeguranListField::display($raw), 0, 80),
    ];
  }
}

echo 'Total aktif dengan uraian: ' . $rows->count() . "\n";
echo 'Perlu dinormalisasi ke JSON: ' . count($needs) . "\n\n";
echo json_encode(array_slice($needs, 0, 15), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

if (!$apply) {
    echo "\nMode audit. Jalankan --apply untuk update DB";
    if ($rerender) {
        echo ', --rerender untuk PDF post-pengesahan';
    }
    echo ".\n";
    exit(0);
}

$updated = 0;
$rendered = 0;
$failed = [];
$post = SuratTeguranStatus::postPengesahanStatuses();
/** @var DisiplinerPdfFixingService $fix */
$fix = app(DisiplinerPdfFixingService::class);

foreach ($needs as $meta) {
    try {
        $row = DB::table('surat_teguran_disipliner')->where('id', $meta['id'])->first(['uraian_pelanggaran', 'status']);
        if ($row === null) {
            continue;
        }
        $raw = (string) $row->uraian_pelanggaran;
        $encoded = SuratTeguranListField::encode($raw);
        if ($encoded === $raw) {
            continue;
        }
        DB::table('surat_teguran_disipliner')
            ->where('id', $meta['id'])
            ->update(['uraian_pelanggaran' => $encoded !== '' ? $encoded : null]);
        $updated++;

        if ($rerender && in_array((string) $row->status, $post, true)) {
            $fix->regenerate(DisiplinerPdfFixingService::JENIS_ST, $meta['id']);
            $rendered++;
        }
    } catch (Throwable $ex) {
        $failed[] = ['id' => $meta['id'], 'nomor' => $meta['nomor'], 'error' => $ex->getMessage()];
    }
}

echo json_encode([
    'updated' => $updated,
    'rerendered' => $rendered,
    'failed' => $failed,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";