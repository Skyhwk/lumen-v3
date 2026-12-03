<?php

namespace App\Services;

use App\Models\SuratPernyataanGantiRugiDisipliner;

class GenerateQrDocumentSuratGantiRugi
{
    public const TYPE_DOCUMENT = GenerateQrDocumentDisipliner::TYPE_SURAT_GANTI_RUGI;

    public function sync(SuratPernyataanGantiRugiDisipliner $letter, object $detailRow, $generatedBy): string
    {
        return app(GenerateQrDocumentDisipliner::class)->sync(
            self::TYPE_DOCUMENT,
            $letter,
            $detailRow,
            $generatedBy
        );
    }

    public static function ensurePublicSvgForFile(string $fileBase): bool
    {
        return GenerateQrDocumentDisipliner::ensurePublicSvgForFile($fileBase);
    }
}