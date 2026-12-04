<?php

/**
 * Render ulang PDF surat teguran (digital + master TTD jika status sudah disahkan).
 *
 * Usage:
 *   php scripts/st-rerender.php --id=127
 *   php scripts/st-rerender.php --nomor=ISL-10-STGR-26XYZ
 */

use App\Models\SuratTeguranDisipliner;
use App\Services\DisiplinerPdfFixingService;
use App\Services\SuratTeguranDocumentService;
use App\Support\SuratTeguranStatus;
use Illuminate\Support\Facades\DB;

$app = require __DIR__ . '/../bootstrap/app.php';
$app->boot();

$opts = getopt('', ['id:', 'nomor:']);
$id = isset($opts['id']) ? (int) $opts['id'] : 0;
$nomor = isset($opts['nomor']) ? trim((string) $opts['nomor']) : '';

$query = SuratTeguranDisipliner::query()->where('is_active', true);
if ($id > 0) {
    $query->where('id', $id);
} elseif ($nomor !== '') {
    $query->where('nomor_surat', $nomor);
} else {
    fwrite(STDERR, "Berikan --id= atau --nomor=\n");
    exit(1);
}

/** @var SuratTeguranDisipliner|null $letter */
$letter = $query->first();
if ($letter === null) {
    fwrite(STDERR, "Surat teguran tidak ditemukan.\n");
    exit(1);
}

try {
    $fix = app(DisiplinerPdfFixingService::class);
    $result = $fix->regenerate(DisiplinerPdfFixingService::JENIS_ST, (int) $letter->id);

    $fresh = SuratTeguranDisipliner::query()->find($letter->id);
    echo json_encode([
        'ok' => true,
        'regenerate' => $result,
        'status' => $fresh->status ?? null,
        'file_path' => $fresh->file_path ?? null,
        'file_path_manual' => $fresh->file_path_manual ?? null,
        'nama_berkas_manual' => $fresh->nama_berkas_manual ?? null,
        'note' => SuratTeguranStatus::isPostPengesahan((string) ($fresh->status ?? ''))
            ? 'PDF digital + master TTD basah di-render ulang.'
            : 'Hanya PDF pratinjau (status belum disahkan — master TTD tidak dibuat).',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
} catch (Throwable $ex) {
    fwrite(STDERR, $ex->getMessage() . "\n");
    exit(1);
}