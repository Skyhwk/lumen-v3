<?php

namespace App\Services;

use App\Models\MasterKaryawan;
use App\Models\QrDocument;
use App\Models\SuratPernyataanGantiRugiDisipliner;
use App\Support\DisiplinerPdfHeader;
use App\Support\DisiplinerPdfLayout;
use App\Support\DokumenPageBackgroundWithNote;
use App\Support\SuratGantiRugiReference;
use App\Services\SuratGantiRugiSpawnService;
use App\Support\Terbilang;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class SuratGantiRugiDocumentService
{
    private const STORAGE_DIR = 'dokumen/disipliner/ganti-rugi';

    private const PAGE_BACKGROUND = 'images/dokumen-karyawan-page-background.png';

    public function hasStoredPdf(SuratPernyataanGantiRugiDisipliner $letter): bool
    {
        $relativePath = trim((string) ($letter->file_path ?? ''));
        if ($relativePath === '') {
            return false;
        }

        $fullPath = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath));

        return is_file($fullPath) && filesize($fullPath) > 0;
    }

    public function invalidateStoredPdf(SuratPernyataanGantiRugiDisipliner $letter): void
    {
        $relativePath = trim((string) ($letter->file_path ?? ''));
        if ($relativePath !== '') {
            $fullPath = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath));
            if (is_file($fullPath)) {
                @unlink($fullPath);
            }
        }

        if ($letter->file_path || $letter->nama_berkas || $letter->file_size) {
            $letter->nama_berkas = null;
            $letter->file_path = null;
            $letter->file_size = null;
            $letter->timestamps = false;
            $letter->save();
            $letter->timestamps = true;
        }
    }

    public function resolvePdfBinary(SuratPernyataanGantiRugiDisipliner $letter, object $detailRow): string
    {
        if ($this->hasStoredPdf($letter)) {
            return $this->readPdfBinary($letter);
        }

        $this->generateAndStorePdf($letter, $detailRow);

        return $this->readPdfBinary($letter->fresh());
    }

    public function generateAndStorePdf(SuratPernyataanGantiRugiDisipliner $letter, object $detailRow): SuratPernyataanGantiRugiDisipliner
    {
        $previousRelativePath = trim((string) ($letter->file_path ?? ''));
        $pdfBinary = $this->renderPdf($letter, $detailRow);
        $directory = public_path(self::STORAGE_DIR . '/' . $letter->karyawan_id);

        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException('Folder arsip ganti rugi gagal dibuat.');
        }

        $safeNumber = preg_replace('/[^A-Za-z0-9._-]+/', '_', $letter->nomor_surat);
        $fileName = $safeNumber . '.pdf';
        $fullPath = $directory . DIRECTORY_SEPARATOR . $fileName;

        if (file_put_contents($fullPath, $pdfBinary) === false) {
            throw new RuntimeException('Gagal menyimpan PDF ganti rugi.');
        }

        $relativePath = self::STORAGE_DIR . '/' . $letter->karyawan_id . '/' . $fileName;

        if ($previousRelativePath !== '' && $previousRelativePath !== $relativePath) {
            $oldFullPath = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $previousRelativePath));
            if (is_file($oldFullPath)) {
                @unlink($oldFullPath);
            }
        }

        $letter->nama_berkas = $fileName;
        $letter->file_path = $relativePath;
        $letter->file_size = filesize($fullPath) ?: null;
        $letter->timestamps = false;
        $letter->save();
        $letter->timestamps = true;

        return $letter->fresh();
    }

    public function readPdfBinary(SuratPernyataanGantiRugiDisipliner $letter): string
    {
        if (!$this->hasStoredPdf($letter)) {
            throw new RuntimeException('File surat pernyataan ganti rugi belum tersedia.');
        }

        $fullPath = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) $letter->file_path));
        $binary = file_get_contents($fullPath);
        if ($binary === false || $binary === '') {
            throw new RuntimeException('File ganti rugi tidak dapat dibaca.');
        }

        return $binary;
    }

    public function renderPdf(SuratPernyataanGantiRugiDisipliner $letter, object $detailRow): string
    {
        Carbon::setLocale('id');
        $issueYmd = \App\Support\DisiplinerCalendarDate::ymdFromModel($letter, 'tanggal_terbit');
        $issueDate = $issueYmd !== null
            ? Carbon::createFromFormat('Y-m-d', $issueYmd, 'Asia/Jakarta')->locale('id')->startOfDay()
            : Carbon::now('Asia/Jakarta')->locale('id');

        $employeeRow = MasterKaryawan::query()->with('cabang')->find($letter->karyawan_id);
        $namaRaw = trim((string) ($detailRow->nama_lengkap ?? ($employeeRow->nama_lengkap ?? '')));
        $nama = $namaRaw !== '' ? Str::title(mb_strtolower($namaRaw, 'UTF-8')) : '-';
        $nik = trim((string) ($detailRow->nik_karyawan ?? ($employeeRow->nik_karyawan ?? '')));
        $divisi = trim((string) ($detailRow->nama_divisi ?? ''));
        if ($divisi === '') {
            $divisi = trim((string) ($detailRow->department ?? ($employeeRow->department ?? ''))) ?: '-';
        }
        $jabatan = trim((string) ($detailRow->jabatan ?? ($employeeRow->jabatan ?? ''))) ?: '-';

        $ttl = '-';
        if ($employeeRow) {
            $tempat = trim((string) ($employeeRow->tempat_lahir ?? ''));
            $tgl = trim((string) ($employeeRow->tanggal_lahir ?? ''));
            $tglLabel = '';
            if ($tgl !== '' && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $tgl, $m)) {
                $tglLabel = Carbon::createFromFormat('Y-m-d', $m[1] . '-' . $m[2] . '-' . $m[3], 'Asia/Jakarta')
                    ->locale('id')
                    ->translatedFormat('d F Y');
            }
            $ttl = trim($tempat . ($tempat && $tglLabel ? ', ' : '') . $tglLabel) ?: '-';
        }

        $hp = '-';
        if ($employeeRow) {
            $hp = trim((string) ($employeeRow->no_telpon_perusahaan ?? ''))
                ?: trim((string) ($employeeRow->no_telpon ?? ''))
                ?: '-';
        }
        $alamat = $employeeRow ? (trim((string) ($employeeRow->alamat ?? '')) ?: '-') : '-';

        $nominal = (float) ($letter->nominal_ganti_rugi ?? 0);
        $persen = (float) ($letter->persentase_ganti_rugi ?? 0);
        $persenLabel = rtrim(rtrim(number_format($persen, 2, ',', '.'), '0'), ',') . '%';

        $fromStSp = SuratGantiRugiReference::isFromSuratDisipliner($letter);
        $fromInvestigasi = SuratGantiRugiReference::isFromInvestigasi($letter);
        $investigasiId = (int) ($letter->bak_investigasi_id ?? 0);
        $stId = (int) ($letter->surat_teguran_id ?? 0);
        $spId = Schema::hasColumn('surat_pernyataan_ganti_rugi_disipliner', 'surat_peringatan_id')
            ? (int) ($letter->surat_peringatan_id ?? 0)
            : 0;

        $nomorSuratTeguran = SuratGantiRugiReference::nomorSuratTeguranFromId($stId) ?? '';
        $nomorSuratPeringatan = SuratGantiRugiReference::nomorSuratPeringatanFromId($spId) ?? '';
        if ($fromInvestigasi && $investigasiId > 0) {
            $stList = SuratGantiRugiReference::nomorSuratTeguranListFromInvestigasi($investigasiId);
            $spList = SuratGantiRugiReference::nomorSuratPeringatanListFromInvestigasi($investigasiId);
            if ($stList !== []) {
                $nomorSuratTeguran = implode(', ', $stList);
            }
            if ($spList !== []) {
                $nomorSuratPeringatan = implode(', ', $spList);
            }
        }

        $caseCode = trim((string) ($letter->case_code ?? ''));
        if ($caseCode === '') {
            $caseCode = SuratGantiRugiReference::caseCodeFromInvestigasiId($investigasiId) ?? '';
        }
        $punyaCaseManual = (bool) ($letter->punya_case_code ?? false);

        if ($fromInvestigasi) {
            $showNomorSuratTeguran = $nomorSuratTeguran !== '';
            $showNomorSuratPeringatan = $nomorSuratPeringatan !== '';
            $showCaseCode = $caseCode !== '';
            $showNomorBak = false;
            $nomorBak = '';
        } else {
            $showNomorSuratTeguran = $stId > 0;
            $showNomorSuratPeringatan = !$showNomorSuratTeguran && $spId > 0;
            $showCaseCode = !$showNomorSuratTeguran
                && !$showNomorSuratPeringatan
                && $caseCode !== ''
                && ($punyaCaseManual || $stId === 0);
            $nomorBak = trim((string) ($letter->nomor_bak ?? ''));
            $showNomorBak = !$showNomorSuratTeguran
                && !$showNomorSuratPeringatan
                && !$showCaseCode
                && !$fromStSp
                && $nomorBak !== '';
        }

        $jenisObjek = strtolower(trim((string) ($letter->jenis_objek_ganti_rugi ?? '')));
        $showBlokAset = $jenisObjek === '' || $jenisObjek === 'aset';
        $showUraianLainnya = $jenisObjek === 'lainnya';
        $jenisAsetLine = '-';
        if ($jenisObjek === 'aset') {
            $jenisAsetLine = trim((string) ($letter->jenis_aset ?? ''))
                . ' / '
                . trim((string) ($letter->nomor_aset ?? ''));
        }

        $kesanggupan = $this->buildKesanggupanPdfData($letter);

        $html = view('disipliner.surat-pernyataan-ganti-rugi', array_merge([
            'employeeName' => $nama,
            'employeeNik' => $nik ?: '-',
            'divisionName' => $divisi,
            'positionName' => $jabatan,
            'ttl' => $ttl,
            'hp' => $hp,
            'alamat' => $alamat,
            'showNomorSuratTeguran' => $showNomorSuratTeguran,
            'nomorSuratTeguran' => $nomorSuratTeguran !== '' ? $nomorSuratTeguran : '-',
            'showNomorSuratPeringatan' => $showNomorSuratPeringatan,
            'nomorSuratPeringatan' => $nomorSuratPeringatan !== '' ? $nomorSuratPeringatan : '-',
            'showCaseCode' => $showCaseCode,
            'caseCode' => $caseCode,
            'showNomorBak' => $showNomorBak,
            'nomorBak' => $nomorBak !== '' ? $nomorBak : '-',
            'persentaseLabel' => $persenLabel,
            'nominalLabel' => Terbilang::formatRp($nominal),
            'nominalTerbilang' => Terbilang::rupiah($nominal),
            'perihal' => SuratGantiRugiReference::resolvePerihalForPdf($letter),
            'issueDateLong' => $issueDate->translatedFormat('d F Y'),
            'qrImagePath' => null,
            'showBlokAset' => $showBlokAset,
            'jenisAsetLine' => $jenisAsetLine,
            'showUraianLainnya' => $showUraianLainnya,
            'uraianObjekLainnya' => trim((string) ($letter->uraian_objek_lainnya ?? '')) ?: '-',
        ], $kesanggupan))->render();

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
            'SURAT PERNYATAAN',
            $this->buildHeaderRef($letter, $issueDate),
            true,
            ['refColor' => '#111111']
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

    private function buildHeaderRef(SuratPernyataanGantiRugiDisipliner $letter, Carbon $issueDate): string
    {
        $stored = trim((string) ($letter->nomor_surat ?? ''));
        if (stripos($stored, 'ISL/HRD/SP.PGR/') === 0) {
            return 'Ref : ' . $stored;
        }

        $year = $issueDate->format('Y');
        $roman = SuratGantiRugiSpawnService::romanMonth((int) $issueDate->format('n'));
        $seq = (int) ($letter->urutan_nomor ?? 0);
        if ($seq <= 0 && preg_match('/(\d+)$/', $stored, $m)) {
            $seq = (int) $m[1];
        }
        if ($seq <= 0) {
            $seq = (int) ($letter->id ?? 1);
        }

        return 'Ref : ISL/HRD/SP.PGR/' . $year . '-' . $roman . '/'
            . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    private function buildKesanggupanPdfData(SuratPernyataanGantiRugiDisipliner $letter): array
    {
        $sumber = strtolower(trim((string) ($letter->sumber_pembayaran ?? '')));
        $metode = strtolower(trim((string) ($letter->metode_pembayaran ?? '')));
        $filled = $sumber !== '' && $metode !== '';
        $cara = strtolower(trim((string) ($letter->cara_bayar_penuh ?? 'tunai')));

        $bulanUpahRaw = trim((string) ($letter->bulan_upah ?? ''));
        if ($bulanUpahRaw === '' && $sumber === 'upah') {
            $bulanUpahRaw = trim((string) ($letter->bulan_mulai_pemotongan ?? ''));
        }

        $decoded = [];
        $json = $letter->tahapan_json ?? null;
        if (is_string($json) && $json !== '') {
            $tmp = json_decode($json, true);
            $decoded = is_array($tmp) ? $tmp : [];
        }

        $byNo = [];
        foreach ($decoded as $row) {
            if (!is_array($row)) {
                continue;
            }
            $no = (int) ($row['tahapan'] ?? 0);
            if ($no <= 0) {
                continue;
            }
            $nom = (float) ($row['nominal'] ?? 0);
            $tgl = trim((string) ($row['tanggal'] ?? ''));
            $byNo[$no] = [
                'no' => $no,
                'nominal' => Terbilang::formatRp($nom),
                'tanggal' => $this->formatKesanggupanDateLabel($tgl),
            ];
        }

        $tableRows = [];
        for ($i = 1; $i <= 6; $i++) {
            $tableRows[] = $byNo[$i] ?? ['no' => $i, 'nominal' => '', 'tanggal' => ''];
        }

        return [
            'kesanggupanFilled' => $filled,
            'checkUpah' => $sumber === 'upah',
            'checkNonUpah' => $sumber === 'non_upah',
            'checkPribadi' => $sumber === 'pribadi',
            'bulanUpahLabel' => $this->formatYearMonthLabel($bulanUpahRaw),
            'checkPenuh' => $metode === 'penuh',
            'checkBertahap' => $metode === 'bertahap',
            'checkTunai' => $metode === 'penuh' && $cara === 'tunai',
            'checkTransfer' => $metode === 'penuh' && $cara === 'transfer',
            'tanggalBayarPenuhLabel' => $this->formatKesanggupanDateLabel($letter->tanggal_bayar_penuh),
            'tenorBertahap' => max(1, (int) ($letter->tenor ?? 1)),
            'tanggalMulaiBertahapLabel' => $this->formatKesanggupanDateLabel($letter->tanggal_mulai_bertahap),
            'tanggalAkhirBertahapLabel' => $this->formatKesanggupanDateLabel($letter->tanggal_akhir_bertahap),
            'tahapanTableRows' => $tableRows,
        ];
    }

    private function formatKesanggupanDateLabel($value): string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return '';
        }

        try {
            return Carbon::parse(substr($raw, 0, 10), 'Asia/Jakarta')
                ->locale('id')
                ->translatedFormat('d F Y');
        } catch (\Throwable $th) {
            return $raw;
        }
    }

    private function formatYearMonthLabel(?string $value): string
    {
        $raw = trim((string) $value);
        if ($raw === '' || !preg_match('/^(\d{4})-(\d{2})/', $raw, $m)) {
            return '';
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $m[1] . '-' . $m[2] . '-01', 'Asia/Jakarta')
                ->locale('id')
                ->translatedFormat('F Y');
        } catch (\Throwable $th) {
            return $raw;
        }
    }

    private function resolveQrImageForPdf(?string $qrFile): ?string
    {
        if ($qrFile === null || $qrFile === '') {
            return null;
        }

        $qrRecord = QrDocument::query()
            ->where('file', $qrFile)
            ->where('type_document', GenerateQrDocumentDisipliner::TYPE_SURAT_GANTI_RUGI)
            ->first();

        if ($qrRecord && !empty($qrRecord->kode_qr)) {
            $tempDir = storage_path('app/tmp-gr-qr');
            if (!is_dir($tempDir)) {
                mkdir($tempDir, 0755, true);
            }
            $pngPath = $tempDir . DIRECTORY_SEPARATOR . uniqid('gr_qr_', true) . '.png';
            try {
                QrCode::format('png')->size(120)->margin(0)
                    ->generate('https://www.intilab.com/validation/' . $qrRecord->kode_qr, $pngPath);
                if (is_file($pngPath)) {
                    return str_replace('\\', '/', $pngPath);
                }
            } catch (\Throwable $th) {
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