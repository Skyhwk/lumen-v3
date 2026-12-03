<?php

namespace App\Services;

use App\Models\MasterKaryawan;
use App\Models\QrDocument;
use App\Models\SuratTeguranDisipliner;
use App\Support\DisiplinerHonorific;
use App\Support\SuratTeguranListField;
use App\Support\SuratTeguranStatus;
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

class SuratTeguranDocumentService
{
    private const STORAGE_DIR = 'dokumen/disipliner/surat-teguran';

    private const PAGE_BACKGROUND = 'images/dokumen-karyawan-page-background.png';

    public function hasStoredPdf(SuratTeguranDisipliner $letter): bool
    {
        $relativePath = trim((string) ($letter->file_path ?? ''));
        if ($relativePath === '') {
            return false;
        }

        $fullPath = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath));

        return is_file($fullPath) && filesize($fullPath) > 0;
    }

    public function invalidateStoredPdf(SuratTeguranDisipliner $letter): void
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
        if (Schema::hasColumn('surat_teguran_disipliner', 'file_path_manual')) {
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

    public function resolvePdfBinary(SuratTeguranDisipliner $letter, object $detailRow): string
    {
        if ($this->hasStoredPdf($letter)) {
            return $this->readPdfBinary($letter);
        }

        $this->generateAndStorePdf($letter, $detailRow);

        return $this->readPdfBinary($letter->fresh());
    }

    public function regenerateStoredPdf(SuratTeguranDisipliner $letter, object $detailRow): SuratTeguranDisipliner
    {
        $linkedQr = trim((string) ($letter->file_qr ?? ''));
        if ($linkedQr !== '') {
            GenerateQrDocumentDisipliner::ensurePublicSvgForFile($linkedQr);
        }

        return $this->generateAndStorePdf($letter, $detailRow);
    }

    public function generateAndStorePdf(SuratTeguranDisipliner $letter, object $detailRow): SuratTeguranDisipliner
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
            SuratTeguranStatus::isPostPengesahan((string) $letter->status)
            && Schema::hasColumn('surat_teguran_disipliner', 'file_path_manual')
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

    public function hasStoredManualPdf(SuratTeguranDisipliner $letter): bool
    {
        $relativePath = trim((string) ($letter->file_path_manual ?? ''));
        if ($relativePath === '') {
            return false;
        }
        $fullPath = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath));

        return is_file($fullPath) && filesize($fullPath) > 0;
    }

    public function resolveManualPdfBinary(SuratTeguranDisipliner $letter, object $detailRow): string
    {
        if (!SuratTeguranStatus::isPostPengesahan((string) $letter->status)) {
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

    public function readPdfBinary(SuratTeguranDisipliner $letter): string
    {
        if (!$this->hasStoredPdf($letter)) {
            throw new RuntimeException('File surat teguran belum tersedia di server.');
        }

        return $this->readPdfAtPath((string) $letter->file_path);
    }

    public function renderPdf(SuratTeguranDisipliner $letter, object $detailRow, bool $wetSignature = false): string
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
        $perihal = SuratTeguranListField::displayPerihal($letter->perihal ?? '') ?: '-';
        $tanggalKejadian = $this->formatDateOnly($letter->tanggal_kejadian);
        $violationHtml = $this->buildViolationHtml(
            (string) $letter->uraian_pelanggaran,
            $tanggalKejadian,
            $honorific
        );

        $refNumber = trim((string) $letter->nomor_surat);
        $headerTitle = 'SURAT TEGURAN';
        $headerRef = 'No. : ' . $refNumber;

        $qrImagePath = $wetSignature
            ? null
            : $this->resolveQrImageForPdf(trim((string) ($letter->file_qr ?? '')));

        $signatoryName = trim((string) ($letter->nama_penandatangan ?? ''));
        $signatoryTitle = trim((string) ($letter->jabatan_penandatangan ?? ''));
        $knowing = $wetSignature ? $this->resolveRecipientKnowingParty($employeeRow) : ['nama' => '', 'jabatan' => ''];

        $denganSanksi = (bool) ($letter->dengan_sanksi ?? false);
        $jenisSanksi = strtolower(trim((string) ($letter->jenis_sanksi ?? '')));
        $sanksiHtml = '';
        if ($denganSanksi && $jenisSanksi === 'ganti_rugi') {
            $nominal = (float) ($letter->nominal_ganti_rugi ?? 0);
            $sanksiHtml = $honorific
                . ' diwajibkan untuk mengganti kerugian atas biaya yang timbul akibat kelalaian tersebut yaitu sebesar '
                . Terbilang::formatRp($nominal)
                . ' (' . Terbilang::rupiah($nominal) . ').';
        } elseif ($denganSanksi && $jenisSanksi === 'lainnya') {
            $sanksiHtml = htmlspecialchars(trim((string) ($letter->sanksi_lainnya_text ?? '')), ENT_QUOTES, 'UTF-8');
        }

        $html = view('disipliner.surat-teguran', [
            'perihal' => $perihal,
            'employeeNameNik' => $employeeNameNik,
            'employeeName' => $nama,
            'divisionName' => $divisionName,
            'positionName' => $positionName,
            'placementName' => $placement,
            'violationHtml' => $violationHtml,
            'honorific' => $honorific,
            'denganSanksi' => $denganSanksi,
            'sanksiHtml' => $sanksiHtml,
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
     * Poin 1 di PDF diawali "Pada tanggal {tanggal kejadian}, {Saudara/Saudari} …"
     * jika tanggal kejadian diisi dan poin 1 belum memuat kalimat tersebut.
     */
    private function buildViolationHtml(string $html, ?string $tanggalKejadian, string $honorific): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }

        $items = $this->extractViolationItems($html);
        if ($items === []) {
            return '<p>-</p>';
        }

        $tanggalKejadian = trim((string) $tanggalKejadian);
        $first = preg_replace('/^-\s*/', '', trim($items[0]));
        if ($tanggalKejadian !== '' && !preg_match('/^Pada tanggal\s/i', $first)) {
            $dateLong = $this->parseDateOnlyCarbon($tanggalKejadian)->locale('id')->translatedFormat('d F Y');
            $first = preg_replace('/^(Saudara|Saudari)\s+/iu', '', $first);
            $items[0] = "Pada tanggal {$dateLong}, {$honorific} {$first}";
        } else {
            $items[0] = $first;
        }

        $out = '';
        foreach ($items as $line) {
            $line = preg_replace('/^-\s*/', '', trim($line));
            $bodyHtml = $this->formatViolationItemBodyHtml($line);
            $out .= '<table class="dash-item" width="100%" cellpadding="0" cellspacing="0">'
                . '<tr>'
                . '<td class="dash-mark">-</td>'
                . '<td class="dash-text">' . $bodyHtml . '</td>'
                . '</tr>'
                . '</table>';
        }

        return $out;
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

        $html = '';
        if ($intro !== []) {
            $html .= '<p class="dash-intro">'
                . htmlspecialchars(implode(' ', $intro), ENT_QUOTES, 'UTF-8')
                . '</p>';
        }

        $html .= '<table class="dash-sublist" width="100%" cellpadding="0" cellspacing="0">';
        foreach ($bullets as $bulletText) {
            $safe = htmlspecialchars($bulletText, ENT_QUOTES, 'UTF-8');
            $html .= '<tr>'
                . '<td class="dash-sub-mark">•</td>'
                . '<td class="dash-sub-text">' . $safe . '</td>'
                . '</tr>';
        }
        $html .= '</table>';

        return $html;
    }

    /** @return list<string> */
    private function extractViolationItems(string $html): array
    {
        $fromJson = SuratTeguranListField::decode($html);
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
    private function resolveSignatureDate(SuratTeguranDisipliner $letter): Carbon
    {
        $tz = 'Asia/Jakarta';
        $terbit = $this->formatDateOnly($letter->tanggal_terbit);
        if ($terbit) {
            return $this->parseDateOnlyCarbon($terbit)->locale('id');
        }

        if (
            SuratTeguranStatus::isPostPengesahan((string) $letter->status)
            && !empty($letter->updated_at)
        ) {
            return Carbon::parse($letter->updated_at)->timezone($tz)->locale('id');
        }

        return Carbon::now($tz)->locale('id');
    }

    /**
     * @return array{fileName: string, relativePath: string, size: int|null}
     */
    private function writePdfVariant(SuratTeguranDisipliner $letter, string $pdfBinary, bool $manual): array
    {
        $directory = public_path(self::STORAGE_DIR . '/' . $letter->karyawan_id);
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Folder arsip surat teguran gagal dibuat.');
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
            throw new RuntimeException('Gagal menyimpan file PDF surat teguran.');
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
            throw new RuntimeException('File surat teguran tidak dapat dibaca.');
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
            ->where('type_document', GenerateQrDocumentDisipliner::TYPE_SURAT_TEGURAN)
            ->first();

        if ($qrRecord && !empty($qrRecord->kode_qr)) {
            $tempDir = storage_path('app/tmp-st-qr');
            if (!is_dir($tempDir)) {
                mkdir($tempDir, 0755, true);
            }

            $pngPath = $tempDir . DIRECTORY_SEPARATOR . uniqid('st_qr_', true) . '.png';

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

}
