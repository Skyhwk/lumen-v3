<?php

namespace App\Services;

use App\Models\MasterKaryawan;
use App\Models\QrDocument;
use App\Models\SuratPeringatanDisipliner;
use App\Support\DisiplinerHonorific;
use App\Support\DisiplinerSanksiJenis;
use App\Support\SuratPeringatanListField;
use App\Support\SuratPeringatanStatus;
use App\Support\Terbilang;
use App\Support\DisiplinerPdfHeader;
use App\Support\DisiplinerPdfLayout;
use App\Support\DokumenPageBackgroundWithNote;
use App\Services\Greatday\DynamicApprovalChainService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class SuratPeringatanDocumentService
{
    private const STORAGE_DIR = 'dokumen/disipliner/surat-peringatan';

    private const PAGE_BACKGROUND = 'images/dokumen-karyawan-page-background.png';

    public const DEFAULT_MASA_BERLAKU_BULAN = 6;

    public function hasStoredPdf(SuratPeringatanDisipliner $letter): bool
    {
        $relativePath = trim((string) ($letter->file_path ?? ''));
        if ($relativePath === '') {
            return false;
        }

        $fullPath = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath));

        return is_file($fullPath) && filesize($fullPath) > 0;
    }

    public function invalidateStoredPdf(SuratPeringatanDisipliner $letter): void
    {
        $this->unlinkPublicPdf($letter->file_path ?? '');
        $this->unlinkPublicPdf($letter->file_path_manual ?? '');

        $dirty = false;
        if ($letter->file_path || $letter->nama_berkas || $letter->file_size) {
            $letter->nama_berkas = null;
            $letter->file_path = null;
            $letter->file_size = null;
            $dirty = true;
        }
        if (Schema::hasColumn('surat_peringatan_disipliner', 'file_path_manual')) {
            if ($letter->file_path_manual || $letter->nama_berkas_manual) {
                $letter->file_path_manual = null;
                $letter->nama_berkas_manual = null;
                $dirty = true;
            }
        }
        if ($dirty) {
            $letter->timestamps = false;
            $letter->save();
            $letter->timestamps = true;
        }
    }

    public function resolvePdfBinary(SuratPeringatanDisipliner $letter, object $detailRow): string
    {
        if ($this->hasStoredPdf($letter)) {
            return $this->readPdfBinary($letter);
        }

        $this->generateAndStorePdf($letter, $detailRow);

        return $this->readPdfBinary($letter->fresh());
    }

    public function regenerateStoredPdf(SuratPeringatanDisipliner $letter, object $detailRow): SuratPeringatanDisipliner
    {
        $linkedQr = trim((string) ($letter->file_qr ?? ''));
        if ($linkedQr !== '') {
            GenerateQrDocumentDisipliner::ensurePublicSvgForFile($linkedQr);
        }

        return $this->generateAndStorePdf($letter, $detailRow);
    }

    public function generateAndStorePdf(SuratPeringatanDisipliner $letter, object $detailRow): SuratPeringatanDisipliner
    {
        $digital = $this->writePdfVariant(
            $letter,
            $this->renderPdf($letter, $detailRow, false),
            false
        );
        $letter->nama_berkas = $digital['fileName'];
        $letter->file_path = $digital['relativePath'];
        $letter->file_size = $digital['size'];

        if (
            SuratPeringatanStatus::isPostPengesahan((string) $letter->status)
            && Schema::hasColumn('surat_peringatan_disipliner', 'file_path_manual')
        ) {
            $manual = $this->writePdfVariant(
                $letter,
                $this->renderPdf($letter, $detailRow, true),
                true
            );
            $letter->nama_berkas_manual = $manual['fileName'];
            $letter->file_path_manual = $manual['relativePath'];
        }

        $letter->timestamps = false;
        $letter->save();
        $letter->timestamps = true;

        return $letter->fresh();
    }

    public function hasStoredManualPdf(SuratPeringatanDisipliner $letter): bool
    {
        $relativePath = trim((string) ($letter->file_path_manual ?? ''));
        if ($relativePath === '') {
            return false;
        }
        $fullPath = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath));

        return is_file($fullPath) && filesize($fullPath) > 0;
    }

    public function resolveManualPdfBinary(SuratPeringatanDisipliner $letter, object $detailRow): string
    {
        if (!SuratPeringatanStatus::isPostPengesahan((string) $letter->status)) {
            throw new RuntimeException('Versi TTD basah hanya tersedia setelah dokumen disahkan.');
        }
        if ($this->hasStoredManualPdf($letter)) {
            return $this->readPdfAtPath((string) $letter->file_path_manual);
        }

        $this->generateAndStorePdf($letter, $detailRow);
        $fresh = $letter->fresh();
        if (!$this->hasStoredManualPdf($fresh)) {
            throw new RuntimeException('File versi TTD basah gagal dibuat.');
        }

        return $this->readPdfAtPath((string) $fresh->file_path_manual);
    }

    public function readPdfBinary(SuratPeringatanDisipliner $letter): string
    {
        if (!$this->hasStoredPdf($letter)) {
            throw new RuntimeException('File surat peringatan belum tersedia di server.');
        }

        return $this->readPdfAtPath((string) $letter->file_path);
    }

    public function renderPdf(SuratPeringatanDisipliner $letter, object $detailRow, bool $wetSignature = false): string
    {
        Carbon::setLocale('id');

        $issueDate = $this->resolveSignatureDate($letter);

        $employeeRow = MasterKaryawan::query()
            ->with('cabang')
            ->find($letter->karyawan_id);

        $honorific = DisiplinerHonorific::fromJenisKelamin($employeeRow ? $employeeRow->jenis_kelamin : null);
        $placement = '-';
        if ($employeeRow && $employeeRow->cabang) {
            $placement = trim((string) $employeeRow->cabang->nama_cabang) ?: '-';
        }

        $namaRaw = trim((string) ($detailRow->nama_lengkap ?? ''));
        $nama = $namaRaw !== '' ? Str::title(mb_strtolower($namaRaw, 'UTF-8')) : '-';
        $nik = trim((string) ($detailRow->nik_karyawan ?? ''));
        $employeeNameNik = $nik !== '' ? $nama . ' / ' . $nik : $nama;

        $divisi = trim((string) ($detailRow->nama_divisi ?? ''));
        if ($divisi === '') {
            $divisi = trim((string) ($detailRow->department ?? '')) ?: '-';
        }
        $posisi = trim((string) ($detailRow->department ?? ''));
        $divisionName = ($posisi !== '' && $posisi !== $divisi)
            ? $divisi . ' / ' . $posisi
            : $divisi;

        $positionName = trim((string) ($detailRow->jabatan ?? '')) ?: '-';
        $spMeta = $this->resolveSpMeta((string) ($letter->jenis_peringatan ?? 'SP1'));
        $rawDasar = trim((string) ($letter->dasar_penerbitan ?? ''));
        if ($rawDasar === '') {
            $rawDasar = trim((string) ($letter->jenis_pelanggaran ?? ''));
        }
        $dasarHtml = $this->buildNumberedListHtml($rawDasar);
        $violationHtml = $this->buildNumberedListHtml((string) ($letter->uraian_pelanggaran ?? ''));
        $catatanHtml = $this->buildCatatanHtml((string) ($letter->catatan_hrd ?? ''), $honorific);

        $validityMonths = (int) ($letter->masa_berlaku_bulan ?: self::DEFAULT_MASA_BERLAKU_BULAN);
        $validity = self::computeValidityRange(
            $this->formatDateOnly($letter->tanggal_terbit) ?: $issueDate->format('Y-m-d'),
            $validityMonths
        );
        $validityStartLabel = $validity['mulai']
            ? $this->parseDateOnlyCarbon($validity['mulai'])->locale('id')->translatedFormat('d F Y')
            : '-';
        $validityEndLabel = $validity['selesai']
            ? $this->parseDateOnlyCarbon($validity['selesai'])->locale('id')->translatedFormat('d F Y')
            : '-';

        $refNumber = trim((string) $letter->nomor_surat);
        $headerTitle = 'SURAT PERINGATAN ' . $spMeta['number'] . ' (SP-' . $spMeta['number'] . ')';
        $headerRef = 'Ref : ' . $refNumber;

        $qrImagePath = $wetSignature
            ? null
            : $this->resolveQrImageForPdf(trim((string) ($letter->file_qr ?? '')));

        $signatoryName = trim((string) ($letter->nama_penandatangan ?? ''));
        $signatoryTitle = trim((string) ($letter->jabatan_penandatangan ?? ''));
        $knowing = $wetSignature ? $this->resolveRecipientKnowingParty($employeeRow) : ['nama' => '', 'jabatan' => ''];

        $denganSanksi = (bool) ($letter->dengan_sanksi ?? false);
        $sanksiParts = [];
        if ($denganSanksi && DisiplinerSanksiJenis::hasGantiRugi($letter->jenis_sanksi ?? '')) {
            $nominal = (float) ($letter->nominal_ganti_rugi ?? 0);
            $sanksiParts[] = $honorific
                . ' diwajibkan untuk mengganti kerugian atas biaya yang timbul akibat kelalaian tersebut yaitu sebesar '
                . Terbilang::formatRp($nominal)
                . ' (' . Terbilang::rupiah($nominal) . ').';
        }
        if ($denganSanksi && DisiplinerSanksiJenis::hasLainnya($letter->jenis_sanksi ?? '')) {
            $lainnya = trim((string) ($letter->sanksi_lainnya_text ?? ''));
            if ($lainnya !== '') {
                $sanksiParts[] = nl2br(htmlspecialchars($lainnya, ENT_QUOTES, 'UTF-8'), false);
            }
        }
        if ($sanksiParts === [] && !$denganSanksi && trim((string) ($letter->bentuk_sanksi ?? '')) !== '') {
            $legacy = trim((string) $letter->bentuk_sanksi);
            $sanksiParts[] = nl2br(htmlspecialchars($legacy, ENT_QUOTES, 'UTF-8'), false);
            $denganSanksi = true;
        }
        $sanksiHtml = '';
        foreach ($sanksiParts as $idx => $part) {
            $sanksiHtml .= $this->numberedItemHtml(($idx + 1) . '.', $part, true);
        }

        $html = view('disipliner.surat-peringatan', [
            'employeeNameNik' => $employeeNameNik,
            'employeeName' => $nama,
            'divisionName' => $divisionName,
            'positionName' => $positionName,
            'placementName' => $placement,
            'dasarHtml' => $dasarHtml,
            'violationHtml' => $violationHtml,
            'catatanHtml' => $catatanHtml,
            'honorific' => $honorific,
            'denganSanksi' => $denganSanksi,
            'sanksiHtml' => $sanksiHtml,
            'validityMonths' => $validityMonths,
            'validityMonthsTerbilang' => $this->terbilang($validityMonths),
            'validityStartLabel' => $validityStartLabel,
            'validityEndLabel' => $validityEndLabel,
            'spLevelNumber' => $spMeta['number'],
            'spLevelRoman' => $spMeta['roman'],
            'nextSpLabel' => $spMeta['next_label'],
            'isSp3' => $spMeta['type'] === SuratPeringatanDisipliner::TYPE_SP3,
            'issueDateLong' => $issueDate->translatedFormat('d F Y'),
            'qrImagePath' => $qrImagePath,
            'wetSignature' => $wetSignature,
            'signerName' => $signatoryName,
            'signerTitle' => $signatoryTitle,
            'recipientName' => $nama,
            'recipientTitle' => $positionName !== '-' ? $positionName : '',
            'knowingName' => $knowing['nama'],
            'knowingTitle' => $knowing['jabatan'],
            'signatoryName' => $signatoryName,
            'signatoryTitle' => $signatoryTitle,
        ])->render();

        $fontDirs = (new \Mpdf\Config\ConfigVariables())->getDefaults()['fontDir'];
        $fontData = (new \Mpdf\Config\FontVariables())->getDefaults()['fontdata'];

        $pdf = new MpdfService(DisiplinerPdfLayout::mpdfPageConfig([
            'fontDir' => array_merge($fontDirs, [resource_path('fonts/Calibri')]),
            'fontdata' => $fontData + [
                'calibri' => [
                    'R' => 'calibri.ttf',
                    'B' => 'calibrib.ttf',
                    'I' => 'calibrii.ttf',
                    'BI' => 'calibriz.ttf',
                ],
            ],
            'default_font' => 'calibri',
        ]));

        $headerHtml = DisiplinerPdfHeader::build(
            DisiplinerPdfHeader::resolveLogoPath(),
            $headerTitle,
            $headerRef,
            true
        );
        $pdf->SetHTMLHeader($headerHtml);
        $pdf->SetHTMLHeader($headerHtml, 'E');

        $footerHtml =
            '<table width="100%" style="font-family:calibri,sans-serif; border-collapse:collapse; border-top:0.4px solid #9a9a9a;">'
            . '<tr><td style="text-align:center; font-size:9.5pt; line-height:1.3; padding-top:2mm;">'
            . 'Ruko Icon Business Park blok O no. 5 – 6<br>'
            . 'Jl. Raya Cisauk, Sampora, Cisauk, Kab. Tangerang – 15345<br>'
            . 'P : 021-5089-8988/89 - www.intilab.com - contact@intilab.com'
            . '</td></tr></table>';

        $pdf->SetHTMLFooter($footerHtml);
        $pdf->SetHTMLFooter($footerHtml, 'E');

        $backgroundSource = resource_path(self::PAGE_BACKGROUND);
        $background = $backgroundSource;
        if (is_file($backgroundSource)) {
            $background = DokumenPageBackgroundWithNote::withSystemNote(
                $backgroundSource,
                Carbon::now()->format('YmdGi')
            );
            $pdf->SetWatermarkImage($background, 1, [210, 297], [0, 0]);
            $pdf->showWatermarkImage = true;
        }

        $pdf->WriteHTML($html);

        $output = $pdf->Output('', 'S');
        DokumenPageBackgroundWithNote::deleteIfTemporary($background, $backgroundSource);

        return $output;
    }

    /**
     * Catatan mengikuti template master:
     * 1. Perusahaan berharap {Saudara/i} dapat {isian improvement plan}.
     * 2. Evaluasi akan dilakukan secara berkala setiap bulan selama masa berlaku Surat Peringatan ini.
     */
    private function buildCatatanHtml(string $raw, string $honorific): string
    {
        $point1 = $this->formatCatatanPoint1($raw, $honorific);
        $point2 = 'Evaluasi akan dilakukan secara berkala setiap bulan selama masa berlaku Surat Peringatan ini.';

        return $this->numberedItemHtml('1.', $point1)
            . $this->numberedItemHtml('2.', $point2);
    }

    private function formatCatatanPoint1(string $raw, string $honorific): string
    {
        $plain = trim(html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $plain = preg_replace('/[ \t]+/u', ' ', $plain) ?? $plain;
        $plain = preg_replace('/\s*\n\s*/u', ' ', $plain) ?? $plain;
        $plain = trim((string) $plain);

        $plain = preg_replace('/\s*2\.\s*Evaluasi akan dilakukan.*$/iu', '', $plain) ?? $plain;
        $plain = preg_replace('/^\s*1\.\s*/u', '', $plain) ?? $plain;
        $plain = trim((string) $plain);

        $honorific = trim($honorific) !== '' ? trim($honorific) : 'Saudara/i';
        $defaultPlan = 'memperbaiki kinerja dan tidak mengulangi pelanggaran yang sama';

        if ($plain === '') {
            $plain = $defaultPlan;
        }

        if (preg_match('/^Perusahaan berharap\b/iu', $plain) === 1) {
            return $plain;
        }

        if (preg_match('/^dapat\s+/iu', $plain) === 1) {
            return 'Perusahaan berharap ' . $honorific . ' ' . $plain;
        }

        return 'Perusahaan berharap ' . $honorific . ' dapat ' . $plain;
    }

    private function numberedItemHtml(string $mark, string $text, bool $alreadyHtml = false): string
    {
        $body = $alreadyHtml ? $text : htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

        return '<p class="num-line">'
            . htmlspecialchars($mark, ENT_QUOTES, 'UTF-8')
            . '&nbsp;'
            . $body
            . '</p>';
    }

    private function buildNumberedListHtml(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return $this->numberedItemHtml('1.', '-');
        }

        $items = $this->extractViolationItems($raw);
        if ($items === []) {
            return $this->numberedItemHtml('1.', '-');
        }

        $out = '';
        $n = 1;
        foreach ($items as $line) {
            $line = preg_replace('/^-\s*/', '', trim($line));
            $line = preg_replace('/^\d+\.\s*/', '', (string) $line);
            $bodyHtml = $this->formatViolationItemBodyHtml($line);
            if ($bodyHtml === '') {
                continue;
            }
            $out .= $this->numberedItemHtml($n . '.', $bodyHtml, true);
            $n++;
        }

        return $out !== '' ? $out : $this->numberedItemHtml('1.', '-');
    }

    /**
     * Satu poin dasar: baris pembuka + sub-poin • (tabel agar wrap & indent rapi di mPDF).
     */
    private function formatViolationItemBodyHtml(string $line): string
    {
        $line = trim($line);
        if ($line === '') {
            return '';
        }

        $parts = preg_split('/\r\n|\r|\n/', $line);
        $intro = [];
        $bullets = [];

        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            if (preg_match('/^(?:[•\x{2022}\x{00B7}]|-|–)\s*(.*)$/u', $part, $m)) {
                $text = trim((string) ($m[1] ?? ''));
                if ($text !== '') {
                    $bullets[] = $text;
                }
                continue;
            }

            if ($bullets === []) {
                $intro[] = $part;
            } elseif ($bullets !== []) {
                $bullets[count($bullets) - 1] .= ' ' . $part;
            }
        }

        if ($bullets === []) {
            return nl2br(htmlspecialchars($line, ENT_QUOTES, 'UTF-8'), false);
        }

        $chunks = [];
        if ($intro !== []) {
            $chunks[] = htmlspecialchars(implode(' ', $intro), ENT_QUOTES, 'UTF-8');
        }
        foreach ($bullets as $bulletText) {
            $chunks[] = '•&nbsp;' . htmlspecialchars($bulletText, ENT_QUOTES, 'UTF-8');
        }

        return implode('<br>', $chunks);
    }

    /** @return list<string> */
    private function extractViolationItems(string $html): array
    {
        $fromJson = SuratPeringatanListField::decode($html);
        if ($fromJson !== []) {
            return $fromJson;
        }

        if (preg_match_all('/<li[^>]*>(.*?)<\/li>/is', $html, $matches) && !empty($matches[1])) {
            $items = [];
            foreach ($matches[1] as $chunk) {
                $text = trim(html_entity_decode(strip_tags($chunk), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($text !== '') {
                    $items[] = $text;
                }
            }

            if ($items !== []) {
                return $items;
            }
        }

        if (preg_match_all('/<p[^>]*>(.*?)<\/p>/is', $html, $matches) && !empty($matches[1])) {
            $items = [];
            foreach ($matches[1] as $chunk) {
                $text = trim(html_entity_decode(strip_tags($chunk), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if ($text !== '') {
                    $items[] = $text;
                }
            }

            if ($items !== []) {
                return $items;
            }
        }

        $lines = preg_split('/\r\n|\r|\n/', strip_tags($html));
        $items = array_values(array_filter(array_map('trim', $lines), static fn ($line) => $line !== ''));

        return $items;
    }

    /** Tanggal di blok tanda tangan: tanggal terbit yang dipilih saat pengesahan, atau hari ini. */
    private function resolveSignatureDate(SuratPeringatanDisipliner $letter): Carbon
    {
        $tz = 'Asia/Jakarta';
        $terbit = $this->formatDateOnly($letter->tanggal_terbit);
        if ($terbit) {
            return $this->parseDateOnlyCarbon($terbit)->locale('id');
        }

        if (
            SuratPeringatanStatus::isPostPengesahan((string) $letter->status)
            && !empty($letter->updated_at)
        ) {
            return Carbon::parse($letter->updated_at)->timezone($tz)->locale('id');
        }

        return Carbon::now($tz)->locale('id');
    }

    /**
     * @return array{fileName: string, relativePath: string, size: int|null}
     */
    private function writePdfVariant(SuratPeringatanDisipliner $letter, string $pdfBinary, bool $manual): array
    {
        $directory = public_path(self::STORAGE_DIR . '/' . $letter->karyawan_id);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Folder arsip surat peringatan gagal dibuat.');
        }

        $safeNumber = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) $letter->nomor_surat);
        $fileName = $manual ? $safeNumber . '-TTD-BASAH.pdf' : $safeNumber . '.pdf';
        $fullPath = $directory . DIRECTORY_SEPARATOR . $fileName;
        $relativePath = self::STORAGE_DIR . '/' . $letter->karyawan_id . '/' . $fileName;

        $previous = trim((string) ($manual ? ($letter->file_path_manual ?? '') : ($letter->file_path ?? '')));
        if ($previous !== '' && $previous !== $relativePath) {
            $this->unlinkPublicPdf($previous);
        }

        if (file_put_contents($fullPath, $pdfBinary) === false) {
            throw new RuntimeException('Gagal menyimpan file PDF surat peringatan.');
        }

        return [
            'fileName' => $fileName,
            'relativePath' => $relativePath,
            'size' => filesize($fullPath) ?: null,
        ];
    }

    private function unlinkPublicPdf($relativePath): void
    {
        $relativePath = trim((string) $relativePath);
        if ($relativePath === '') {
            return;
        }
        $fullPath = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath));
        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }

    private function readPdfAtPath(string $relativePath): string
    {
        $fullPath = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath));
        $binary = is_file($fullPath) ? file_get_contents($fullPath) : false;
        if ($binary === false || $binary === '') {
            throw new RuntimeException('File surat peringatan tidak dapat dibaca.');
        }

        return $binary;
    }

    /** @return array{nama: string, jabatan: string} */
    private function resolveRecipientKnowingParty(?MasterKaryawan $employee): array
    {
        if ($employee === null) {
            return ['nama' => '', 'jabatan' => ''];
        }

        $ids = app(DynamicApprovalChainService::class)->orderedApproverIds($employee);
        $picked = null;
        foreach ($ids as $id) {
            $person = MasterKaryawan::query()->where('id', (int) $id)->where('is_active', true)->first();
            if ($person === null) {
                continue;
            }
            $grade = strtoupper(str_replace('_', ' ', trim((string) ($person->grade ?? ''))));
            if (in_array($grade, ['MANAGER', 'SENIOR MANAGER', 'DIRECTOR'], true)) {
                $picked = $person;
                break;
            }
            if ($picked === null) {
                $picked = $person;
            }
        }

        if ($picked === null) {
            return ['nama' => '', 'jabatan' => ''];
        }

        $namaRaw = trim((string) ($picked->nama_lengkap ?? ''));

        return [
            'nama' => $namaRaw !== '' ? Str::title(mb_strtolower($namaRaw, 'UTF-8')) : '',
            'jabatan' => trim((string) ($picked->jabatan ?? '')),
        ];
    }

    private function formatDateOnly($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value->timezone('Asia/Jakarta')->format('Y-m-d');
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $raw, $m)) {
            return $m[1];
        }

        return Carbon::parse($raw)->timezone('Asia/Jakarta')->format('Y-m-d');
    }

    private function parseDateOnlyCarbon(string $ymd): Carbon
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $ymd, $m)) {
            $ymd = $m[1];
        }

        return Carbon::createFromFormat('Y-m-d', $ymd, 'Asia/Jakarta')->startOfDay();
    }

    private function resolveQrImageForPdf(?string $qrFile): ?string
    {
        if ($qrFile === null || $qrFile === '') {
            return null;
        }

        $qrRecord = QrDocument::query()
            ->where('file', $qrFile)
            ->where('type_document', GenerateQrDocumentDisipliner::TYPE_SURAT_PERINGATAN)
            ->first();

        if ($qrRecord && !empty($qrRecord->kode_qr)) {
            $tempDir = storage_path('app/tmp-sp-qr');
            if (!is_dir($tempDir)) {
                mkdir($tempDir, 0755, true);
            }

            $pngPath = $tempDir . DIRECTORY_SEPARATOR . uniqid('sp_qr_', true) . '.png';

            try {
                QrCode::format('png')
                    ->size(120)
                    ->margin(0)
                    ->generate('https://www.intilab.com/validation/' . $qrRecord->kode_qr, $pngPath);

                if (is_file($pngPath)) {
                    return str_replace('\\', '/', $pngPath);
                }
            } catch (\Throwable $th) {
                // fallback SVG
            }
        }

        try {
            $svgPath = \App\Support\QrDocumentsStorage::svgPath($qrFile);
        } catch (\InvalidArgumentException $e) {
            return null;
        }

        return is_file($svgPath) ? str_replace('\\', '/', $svgPath) : null;
    }

    /**
     * @return array{mulai: ?string, selesai: ?string}
     */
    public static function computeValidityRange(?string $tanggalTerbit, int $bulan): array
    {
        $bulan = max(1, $bulan);
        $startYmd = $tanggalTerbit ? substr($tanggalTerbit, 0, 10) : '';
        if ($startYmd === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startYmd)) {
            return ['mulai' => null, 'selesai' => null];
        }

        $start = Carbon::createFromFormat('Y-m-d', $startYmd, 'Asia/Jakarta')->startOfDay();
        $end = $start->copy()->addMonthsNoOverflow($bulan)->subDay();

        return [
            'mulai' => $start->format('Y-m-d'),
            'selesai' => $end->format('Y-m-d'),
        ];
    }

    public function assertCanIssue(string $jenisPeringatan, int $karyawanId, ?int $excludeId = null): void
    {
        $jenisPeringatan = strtoupper(trim($jenisPeringatan));

        if ($jenisPeringatan === SuratPeringatanDisipliner::TYPE_SP1) {
            return;
        }

        if ($jenisPeringatan === SuratPeringatanDisipliner::TYPE_SP2) {
            if (!$this->hasIssuedType($karyawanId, SuratPeringatanDisipliner::TYPE_SP1, $excludeId)) {
                throw new RuntimeException('SP2 hanya dapat diterbitkan jika karyawan sudah memiliki SP1 yang aktif.');
            }

            return;
        }

        if ($jenisPeringatan === SuratPeringatanDisipliner::TYPE_SP3) {
            // SP3 boleh langsung tanpa SP1/SP2; rantai ke surat sebelumnya diisi jika SP2 pernah terbit.
            return;
        }

        throw new RuntimeException('Jenis surat peringatan tidak valid.');
    }

    public function suggestJenisPeringatan(int $karyawanId): string
    {
        if (!$this->hasIssuedType($karyawanId, SuratPeringatanDisipliner::TYPE_SP1)) {
            return SuratPeringatanDisipliner::TYPE_SP1;
        }

        if (!$this->hasIssuedType($karyawanId, SuratPeringatanDisipliner::TYPE_SP2)) {
            return SuratPeringatanDisipliner::TYPE_SP2;
        }

        return SuratPeringatanDisipliner::TYPE_SP3;
    }

    public function resolveIdSuratSebelumnya(int $karyawanId, string $jenisPeringatan): ?int
    {
        $jenisPeringatan = strtoupper(trim($jenisPeringatan));
        $lookupType = null;

        if ($jenisPeringatan === SuratPeringatanDisipliner::TYPE_SP2) {
            $lookupType = SuratPeringatanDisipliner::TYPE_SP1;
        } elseif ($jenisPeringatan === SuratPeringatanDisipliner::TYPE_SP3) {
            $lookupType = SuratPeringatanDisipliner::TYPE_SP2;
        }

        if ($lookupType === null) {
            return null;
        }

        $previous = SuratPeringatanDisipliner::query()
            ->where('karyawan_id', $karyawanId)
            ->where('jenis_peringatan', $lookupType)
            ->whereIn('status', SuratPeringatanStatus::postPengesahanStatuses())
            ->where('is_active', true)
            ->orderByDesc('tanggal_terbit')
            ->orderByDesc('id')
            ->first();

        return $previous ? (int) $previous->id : null;
    }

    private function hasIssuedType(int $karyawanId, string $type, ?int $excludeId = null): bool
    {
        $query = SuratPeringatanDisipliner::query()
            ->where('karyawan_id', $karyawanId)
            ->where('jenis_peringatan', $type)
            ->whereIn('status', SuratPeringatanStatus::postPengesahanStatuses())
            ->where('is_active', true);

        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }

        return $query->exists();
    }

    private function resolveSpMeta(string $jenisPeringatan): array
    {
        $type = strtoupper(trim($jenisPeringatan));
        $map = [
            SuratPeringatanDisipliner::TYPE_SP1 => ['number' => 1, 'roman' => 'I', 'next_label' => '2 (SP-2)'],
            SuratPeringatanDisipliner::TYPE_SP2 => ['number' => 2, 'roman' => 'II', 'next_label' => '3 (SP-3)'],
            SuratPeringatanDisipliner::TYPE_SP3 => ['number' => 3, 'roman' => 'III', 'next_label' => '3 (SP-3)'],
        ];

        $meta = $map[$type] ?? $map[SuratPeringatanDisipliner::TYPE_SP1];

        return [
            'type' => $type ?: SuratPeringatanDisipliner::TYPE_SP1,
            'number' => $meta['number'],
            'roman' => $meta['roman'],
            'next_label' => $meta['next_label'],
        ];
    }

    private function terbilang(int $number): string
    {
        $words = [
            '', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam',
            'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas',
        ];

        if ($number < 12) {
            return $words[$number];
        }
        if ($number < 20) {
            return trim($this->terbilang($number - 10) . ' belas');
        }
        if ($number < 100) {
            return trim($this->terbilang(intdiv($number, 10)) . ' puluh ' . $this->terbilang($number % 10));
        }

        return (string) $number;
    }

}
