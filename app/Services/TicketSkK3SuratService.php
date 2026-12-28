<?php

namespace App\Services;

use App\Models\Jadwal;
use App\Models\OrderDetail;
use App\Models\PengesahanDokumenSampling;
use App\Models\QuotationKontrakD;
use App\Models\QuotationKontrakH;
use App\Models\QuotationNonKontrak;
use App\Models\TicketSkK3;
use Carbon\Carbon;
use Mpdf\Mpdf;

class TicketSkK3SuratService
{
    public const DIR_GENERATED = 'ticket_sk_k3/generated';
    public const DIR_UPLOADED = 'ticket_sk_k3/uploaded';

    public static function ensureDir(string $relative): string
    {
        $dir = public_path($relative);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        return $dir;
    }

    public static function uploadedPath(TicketSkK3 $ticket): ?string
    {
        $filename = trim((string) ($ticket->filename_surat ?? ''));
        if ($filename === '') {
            return null;
        }

        $path = public_path(self::DIR_UPLOADED . DIRECTORY_SEPARATOR . basename($filename));
        return is_file($path) ? $path : null;
    }

    public static function hasUploadedTtd(TicketSkK3 $ticket): bool
    {
        $filename = basename(trim((string) ($ticket->filename_surat ?? '')));
        if ($filename === '' || strpos($filename, 'SKK3_TTD_') !== 0) {
            return false;
        }

        return self::uploadedPath($ticket) !== null;
    }

    public static function folderFor(TicketSkK3 $ticket): string
    {
        if ($ticket->status === 'RELEASE DOKUMEN' || self::hasUploadedTtd($ticket)) {
            return self::DIR_UPLOADED;
        }

        return self::DIR_GENERATED;
    }

    public static function absolutePath(TicketSkK3 $ticket): ?string
    {
        $filename = trim((string) ($ticket->filename_surat ?? ''));
        if ($filename === '') {
            return null;
        }

        $candidates = [
            public_path(self::DIR_UPLOADED . DIRECTORY_SEPARATOR . $filename),
            public_path(self::DIR_GENERATED . DIRECTORY_SEPARATOR . $filename),
            public_path('ticket_sk_k3' . DIRECTORY_SEPARATOR . $filename),
        ];

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    public static function deleteFiles(TicketSkK3 $ticket): void
    {
        $names = [];
        $filename = trim((string) ($ticket->filename_surat ?? ''));
        if ($filename !== '') {
            $names[] = basename($filename);
        }

        $noDocument = trim((string) ($ticket->no_document_surat ?? ''));
        if ($noDocument !== '') {
            $names[] = str_replace(['/', '\\'], '-', $noDocument) . '.pdf';
        }

        foreach (array_unique($names) as $safe) {
            $paths = [
                public_path(self::DIR_UPLOADED . DIRECTORY_SEPARATOR . $safe),
                public_path(self::DIR_GENERATED . DIRECTORY_SEPARATOR . $safe),
                public_path('ticket_sk_k3' . DIRECTORY_SEPARATOR . $safe),
            ];

            foreach ($paths as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }

    public static function latestGeneratedPath(TicketSkK3 $ticket): ?string
    {
        $dir = public_path(self::DIR_GENERATED);
        $candidates = [];

        $filename = basename(trim((string) ($ticket->filename_surat ?? '')));
        if ($filename !== '' && strpos($filename, 'SKK3_TTD_') !== 0) {
            $candidates[] = $dir . DIRECTORY_SEPARATOR . $filename;
        }

        $noDocument = trim((string) ($ticket->no_document_surat ?? ''));
        if ($noDocument !== '') {
            $candidates[] = $dir . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], '-', $noDocument) . '.pdf';
        }

        $safeNo = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $ticket->nomor_ticket) ?: ('ID' . $ticket->id);
        $matches = glob($dir . DIRECTORY_SEPARATOR . 'SKK3_' . $safeNo . '_*.pdf') ?: [];
        usort($matches, function ($left, $right) {
            return filemtime($right) <=> filemtime($left);
        });
        foreach ($matches as $match) {
            $candidates[] = $match;
        }

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    public static function deleteNamedFiles(array $filenames, array $keep = []): void
    {
        $keepMap = [];
        foreach ($keep as $name) {
            $safe = basename(trim((string) $name));
            if ($safe !== '') {
                $keepMap[$safe] = true;
            }
        }

        foreach (array_unique($filenames) as $filename) {
            $safe = basename(trim((string) $filename));
            if ($safe === '' || isset($keepMap[$safe])) {
                continue;
            }

            $paths = [
                public_path(self::DIR_UPLOADED . DIRECTORY_SEPARATOR . $safe),
                public_path(self::DIR_GENERATED . DIRECTORY_SEPARATOR . $safe),
                public_path('ticket_sk_k3' . DIRECTORY_SEPARATOR . $safe),
            ];
            foreach ($paths as $path) {
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }

    public static function extractWetSignature(string $signedPdf, ?string $unsignedPdf, string $destPng): bool
    {
        $signedPng = $destPng . '.signed.png';
        $unsignedPng = $destPng . '.unsigned.png';

        try {
            $signedPage = self::pdfPageCount($signedPdf);
            self::renderPdfPageToPng($signedPdf, max(1, $signedPage), $signedPng);

            $referencePng = $signedPng;
            if ($unsignedPdf && is_file($unsignedPdf)) {
                $unsignedPage = self::pdfPageCount($unsignedPdf);
                self::renderPdfPageToPng($unsignedPdf, max(1, $unsignedPage), $unsignedPng);
                self::scalePngToMatch($signedPng, $unsignedPng);
                $referencePng = $unsignedPng;
            }

            $signedImage = imagecreatefrompng($signedPng);
            $referenceImage = imagecreatefrompng($referencePng);
            if (!$signedImage || !$referenceImage) {
                return false;
            }

            $box = self::locateSignatureBox($referenceImage);
            $referenceForCrop = ($unsignedPdf && is_file($unsignedPng)) ? $referenceImage : null;
            $cropped = self::cropSignaturePng($signedImage, $box, $referenceForCrop);
            if (!$cropped && $referenceForCrop) {
                $cropped = self::cropSignaturePng($signedImage, $box, null);
            }
            imagedestroy($signedImage);
            imagedestroy($referenceImage);
            if (!$cropped) {
                return false;
            }

            $saved = imagepng($cropped, $destPng);
            imagedestroy($cropped);

            return $saved && is_file($destPng) && filesize($destPng) > 0;
        } catch (\Throwable $th) {
            return false;
        } finally {
            if (is_file($signedPng)) {
                @unlink($signedPng);
            }
            if (is_file($unsignedPng)) {
                @unlink($unsignedPng);
            }
        }
    }

    public function generate(
        TicketSkK3 $ticket,
        $tujuanSurat,
        bool $uniqueFilename = false,
        ?string $signaturePath = null,
        ?string $destinationDir = null,
        ?string $destinationFilename = null
    ): array
    {
        $tujuanSurat = trim((string) ($tujuanSurat ?: ''));

        $quotation = $this->resolveQuotation($ticket);
        $payload = $this->buildPayload($ticket, $quotation);
        $noDocument = trim((string) ($ticket->no_document_surat ?? ''));
        if ($noDocument === '') {
            $noDocument = $this->nextDocumentNumber((int) ($quotation['id_cabang'] ?? 1));
        }
        $filename = str_replace(['/', '\\'], '-', $noDocument) . '.pdf';
        if ($uniqueFilename) {
            $safeNo = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $ticket->nomor_ticket) ?: ('ID' . $ticket->id);
            $filename = 'SKK3_' . $safeNo . '_' . date('YmdHis') . '_' . uniqid() . '.pdf';
        }
        if ($destinationFilename) {
            $filename = basename($destinationFilename);
        }

        $relativeDir = $destinationDir ?: self::DIR_GENERATED;
        $dir = self::ensureDir($relativeDir);

        $now = Carbon::now();
        $pengesah = PengesahanDokumenSampling::latestForType(
            PengesahanDokumenSampling::TYPE_K3,
            $now
        );
        if (!$pengesah || trim((string) $pengesah->nama_karyawan) === '') {
            throw new \RuntimeException('Pengesah K3 belum di-set. Atur dulu di Administrator > Pengesahan Dokumen > K3.');
        }

        $logoPath = public_path('img/isl_logo.png');
        $logoW = 55;
        $logoH = 17;
        if (is_file($logoPath)) {
            [$pxW, $pxH] = getimagesize($logoPath);
            if ($pxW > 0 && $pxH > 0) {
                $logoH = round($logoW * ($pxH / $pxW), 2);
            }
        }

        $html = view('pdf.surat-pemberitahuan-sk-k3', [
            'logo' => $logoPath,
            'logoW' => $logoW,
            'logoH' => $logoH,
            'noDocument' => $noDocument,
            'namaPerusahaan' => $payload['nama_perusahaan'],
            'alamatPerusahaan' => $payload['alamat'],
            'tanggalSampling' => $payload['tanggal_sampling'],
            'pengujian' => $payload['pengujian'],
            'jumlahTitik' => $payload['jumlah_titik'],
            'tanggalSurat' => $this->tanggalIndonesia($now->format('Y-m-d')),
            'namaPengesah' => trim((string) $pengesah->nama_karyawan),
            'jabatanPengesah' => trim((string) ($pengesah->jabatan_karyawan ?: '')),
            'tujuanSurat' => $tujuanSurat,
            'signaturePath' => $signaturePath,
        ])->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'orientation' => 'P',
            'margin_top' => 14,
            'margin_bottom' => 28,
            'margin_left' => 18,
            'margin_right' => 18,
            'margin_footer' => 6,
        ]);
        $mpdf->SetTitle('Surat Pemberitahuan Pengujian SK K3');
        $mpdf->SetAuthor('PT Inti Surya Laboratorium');
        $mpdf->SetHTMLHeader('<div style="text-align:right; font-size:8pt; color:#555;">Page {PAGENO} of {nbpg}</div>');

        $watermark = public_path('logo-watermark.png');
        if (is_file($watermark)) {
            $mpdf->watermarkImgBehind = true;
            $mpdf->SetWatermarkImage($watermark, 0.12, 'D', 'P');
            $mpdf->showWatermarkImage = true;
        }

        $generatedAt = $this->tanggalIndonesia($now->format('Y-m-d')) . ' ' . $now->format('H:i');
        $mpdf->SetHTMLFooter('
            <div style="text-align:center; font-size:8pt; color:#333; line-height:1.35;">
                Ruko Icon Business Park blok O no. 5 – 6<br>
                Jl. Raya Cisauk, Sampora, Cisauk, Kab. Tangerang – 15345<br>
                www.intilab.com – contact@intilab.com
            </div>
            <div style="text-align:right; font-size:7pt; color:#888; margin-top:3px;">
                Dicetak: ' . htmlspecialchars($generatedAt, ENT_QUOTES, 'UTF-8') . '
            </div>
        ');
        $mpdf->WriteHTML($html);
        $filePath = $dir . DIRECTORY_SEPARATOR . $filename;
        $mpdf->Output($filePath, \Mpdf\Output\Destination::FILE);

        if ($relativeDir === self::DIR_GENERATED) {
            $canonical = $dir . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], '-', $noDocument) . '.pdf';
            if ($canonical !== $filePath) {
                @copy($filePath, $canonical);
            }
        }

        return [
            'no_document_surat' => $noDocument,
            'filename_surat' => $filename,
            'file_base64' => base64_encode((string) file_get_contents($filePath)),
        ];
    }

    private static function pdfPageCount(string $pdfPath): int
    {
        try {
            $pdf = new \setasign\Fpdi\Fpdi();
            return max(1, (int) $pdf->setSourceFile($pdfPath));
        } catch (\Throwable $th) {
            return 1;
        }
    }

    private static function renderPdfPageToPng(string $pdfPath, int $page, string $pngPath): void
    {
        $prefix = preg_replace('/\.png$/', '', $pngPath);
        $pdftoppm = is_file('/usr/bin/pdftoppm') ? '/usr/bin/pdftoppm' : 'pdftoppm';
        $command = sprintf(
            '%s -f %d -l %d -png -r 130 -singlefile %s %s 2>&1',
            escapeshellcmd($pdftoppm),
            $page,
            $page,
            escapeshellarg($pdfPath),
            escapeshellarg($prefix)
        );
        $output = [];
        $code = 0;
        exec($command, $output, $code);
        if ($code === 0 && is_file($pngPath)) {
            return;
        }

        if (!extension_loaded('imagick') || !class_exists(\Imagick::class)) {
            throw new \RuntimeException('Gagal membaca halaman PDF surat.');
        }

        $image = new \Imagick();
        $image->setResolution(130, 130);
        $image->readImage($pdfPath . '[' . max(0, $page - 1) . ']');
        $image->setImageFormat('png');
        $image->writeImage($pngPath);
        $image->clear();
        $image->destroy();

        if (!is_file($pngPath)) {
            throw new \RuntimeException('Gagal mengubah halaman PDF surat menjadi gambar.');
        }
    }

    private static function scalePngToMatch(string $sourcePng, string $matchPng): void
    {
        $source = imagecreatefrompng($sourcePng);
        $match = imagecreatefrompng($matchPng);
        if (!$source || !$match) {
            return;
        }

        $targetW = imagesx($match);
        $targetH = imagesy($match);
        if (imagesx($source) === $targetW && imagesy($source) === $targetH) {
            imagedestroy($source);
            imagedestroy($match);
            return;
        }

        $scaled = imagecreatetruecolor($targetW, $targetH);
        $white = imagecolorallocate($scaled, 255, 255, 255);
        imagefill($scaled, 0, 0, $white);
        imagecopyresampled($scaled, $source, 0, 0, 0, 0, $targetW, $targetH, imagesx($source), imagesy($source));
        imagepng($scaled, $sourcePng);
        imagedestroy($source);
        imagedestroy($match);
        imagedestroy($scaled);
    }

    private static function locateSignatureBox($image): array
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $left = (int) round($width * 0.06);
        $right = (int) round($width * 0.55);
        $footerStart = (int) round($height * 0.975);
        $searchStart = (int) round($height * 0.18);
        $rowInk = [];

        for ($y = $searchStart; $y < $footerStart; $y++) {
            $ink = 0;
            for ($x = $left; $x < $right; $x += 2) {
                if (self::pixelLuminance($image, $x, $y) < 175) {
                    $ink++;
                }
            }
            $rowInk[$y] = $ink;
        }

        $lastInk = null;
        for ($y = $footerStart - 1; $y >= $searchStart; $y--) {
            if (($rowInk[$y] ?? 0) >= 4) {
                $lastInk = $y;
                break;
            }
        }

        $fallback = [
            'x' => $left,
            'y' => (int) round($height * 0.68),
            'w' => max(40, $right - $left),
            'h' => max(28, (int) round($height * 0.07)),
        ];
        if ($lastInk === null) {
            return $fallback;
        }

        $lines = [];
        $inLine = false;
        $lineStart = 0;
        for ($y = $searchStart; $y <= $lastInk; $y++) {
            $dense = ($rowInk[$y] ?? 0) >= 4;
            if ($dense && !$inLine) {
                $inLine = true;
                $lineStart = $y;
            } elseif (!$dense && $inLine) {
                $inLine = false;
                $lines[] = [$lineStart, $y - 1];
            }
        }
        if ($inLine) {
            $lines[] = [$lineStart, $lastInk];
        }

        $contentLines = array_values(array_filter($lines, function ($line) use ($height) {
            return $line[0] < (int) round($height * 0.955);
        }));

        if (count($contentLines) < 2) {
            return $fallback;
        }

        $nameLine = $contentLines[count($contentLines) - 2];
        $aboveName = $contentLines[count($contentLines) - 3] ?? null;
        $gapTop = $aboveName ? ($aboveName[1] + 3) : max($searchStart, $nameLine[0] - (int) round($height * 0.08));
        $gapBottom = max($gapTop + 12, $nameLine[0] - 3);

        return [
            'x' => $left,
            'y' => $gapTop,
            'w' => max(40, $right - $left),
            'h' => max(24, $gapBottom - $gapTop),
        ];
    }

    private static function cropSignaturePng($image, array $box, $reference = null)
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $x = max(0, (int) $box['x']);
        $y = max(0, (int) $box['y']);
        $w = min($width - $x, max(1, (int) $box['w']));
        $h = min($height - $y, max(1, (int) $box['h']));

        $crop = imagecreatetruecolor($w, $h);
        imagealphablending($crop, false);
        imagesavealpha($crop, true);
        $transparent = imagecolorallocatealpha($crop, 255, 255, 255, 127);
        imagefill($crop, 0, 0, $transparent);

        $ink = 0;
        $minX = $w;
        $minY = $h;
        $maxX = 0;
        $maxY = 0;
        for ($row = 0; $row < $h; $row++) {
            for ($col = 0; $col < $w; $col++) {
                $srcX = $x + $col;
                $srcY = $y + $row;
                $lum = self::pixelLuminance($image, $srcX, $srcY);
                if ($lum >= 205) {
                    continue;
                }
                if ($reference) {
                    $refLum = self::pixelLuminance($reference, $srcX, $srcY);
                    if (($refLum - $lum) < 24) {
                        continue;
                    }
                }
                $rgb = imagecolorat($image, $srcX, $srcY);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                $color = imagecolorallocatealpha($crop, $r, $g, $b, 0);
                imagesetpixel($crop, $col, $row, $color);
                $ink++;
                if ($col < $minX) $minX = $col;
                if ($row < $minY) $minY = $row;
                if ($col > $maxX) $maxX = $col;
                if ($row > $maxY) $maxY = $row;
            }
        }

        if ($ink < 12) {
            imagedestroy($crop);
            return null;
        }

        $pad = 4;
        $trimX = max(0, $minX - $pad);
        $trimY = max(0, $minY - $pad);
        $trimW = min($w - 1, $maxX + $pad) - $trimX + 1;
        $trimH = min($h - 1, $maxY + $pad) - $trimY + 1;
        $trimmed = imagecreatetruecolor($trimW, $trimH);
        imagealphablending($trimmed, false);
        imagesavealpha($trimmed, true);
        imagefill($trimmed, 0, 0, imagecolorallocatealpha($trimmed, 255, 255, 255, 127));
        imagecopy($trimmed, $crop, 0, 0, $trimX, $trimY, $trimW, $trimH);
        imagedestroy($crop);

        return $trimmed;
    }

    private static function pixelLuminance($image, int $x, int $y): int
    {
        $rgb = imagecolorat($image, $x, $y);
        $r = ($rgb >> 16) & 0xFF;
        $g = ($rgb >> 8) & 0xFF;
        $b = $rgb & 0xFF;
        return (int) round((0.299 * $r) + (0.587 * $g) + (0.114 * $b));
    }

    private function resolveQuotation(TicketSkK3 $ticket): array
    {
        if ($ticket->tipe_quotation === 'kontrak') {
            $header = QuotationKontrakH::where('id', $ticket->quotation_id)->first()
                ?: QuotationKontrakH::where('no_document', $ticket->no_quotation)->first();
        } else {
            $header = QuotationNonKontrak::where('id', $ticket->quotation_id)->first()
                ?: QuotationNonKontrak::where('no_document', $ticket->no_quotation)->first();
        }

        return [
            'id_cabang' => $header->id_cabang ?? 1,
            'nama_perusahaan' => $header->nama_perusahaan ?? $ticket->nama_perusahaan,
            'alamat' => $this->cleanText($header->alamat_sampling ?? $header->alamat_kantor ?? ''),
            'header' => $header,
        ];
    }

    private function buildPayload(TicketSkK3 $ticket, array $quotation): array
    {
        $pengujian = $this->buildPengujianList($ticket, $quotation['header'] ?? null);
        $jadwal = Jadwal::where('id_sampling', $ticket->sampling_plan_id)
            ->where('is_active', true)
            ->orderBy('tanggal')
            ->get();

        $alamat = $quotation['alamat'];
        if ($alamat === '' && $jadwal->isNotEmpty()) {
            $alamat = $this->cleanText($jadwal->first()->alamat ?? '');
        }

        return [
            'nama_perusahaan' => $quotation['nama_perusahaan'] ?: ($ticket->nama_perusahaan ?: '-'),
            'alamat' => $alamat !== '' ? $alamat : '-',
            'tanggal_sampling' => $this->formatTanggalSampling($jadwal),
            'pengujian' => $pengujian['items'],
            'jumlah_titik' => $pengujian['jumlah_titik'],
        ];
    }

    private function buildPengujianList(TicketSkK3 $ticket, $header): array
    {
        $names = $this->pengujianFromKategoriTerpilih($ticket);
        if (count($names) === 0) {
            $names = $this->pengujianFromQuotation($ticket, $header);
        }
        if (count($names) === 0) {
            $names = $this->pengujianFromOrderDetail($ticket);
        }

        $items = [];
        foreach (array_count_values($names) as $name => $count) {
            $items[] = $name . ' ' . $count;
        }

        return [
            'items' => $items,
            'jumlah_titik' => count($names),
        ];
    }

    private function pengujianFromKategoriTerpilih(TicketSkK3 $ticket): array
    {
        $selected = TicketSkK3KategoriService::decodeSelection($ticket->kategori_terpilih ?? null);
        $names = [];

        foreach ($selected as $item) {
            $label = is_array($item)
                ? (string) ($item['label'] ?? $item['value'] ?? $item['code'] ?? '')
                : (string) $item;
            $parsed = TicketSkK3KategoriService::parseJadwalLabel($label);
            $name = $parsed['nama'] !== '' ? $parsed['nama'] : trim($label);
            if ($name === '') {
                continue;
            }
            $names[] = $name;
        }

        return $names;
    }

    private function pengujianFromQuotation(TicketSkK3 $ticket, $header): array
    {
        $blocks = [];
        if ($ticket->tipe_quotation === 'kontrak') {
            $details = QuotationKontrakD::where('id_request_quotation_kontrak_h', $header->id ?? $ticket->quotation_id)
                ->when($ticket->periode, function ($query) use ($ticket) {
                    $query->where('periode_kontrak', $ticket->periode);
                })
                ->get();
            foreach ($details as $detail) {
                $blocks = array_merge($blocks, $this->normalizeSamplingBlocks($detail->data_pendukung_sampling));
            }
        } elseif ($header && !empty($header->data_pendukung_sampling)) {
            $blocks = $this->normalizeSamplingBlocks($header->data_pendukung_sampling);
        }

        $names = [];
        foreach ($blocks as $block) {
            foreach ((array) ($block['data_sampling'] ?? []) as $item) {
                $kategori = $this->kategori3Name($item['kategori_2'] ?? ($item['kategori_3'] ?? ''));
                if ($kategori === '') {
                    continue;
                }
                $titik = (int) ($item['jumlah_titik'] ?? 0);
                if ($titik < 1) {
                    $titik = count($item['penamaan_titik'] ?? []);
                }
                $titik = max($titik, 1);
                for ($i = 0; $i < $titik; $i++) {
                    $names[] = $kategori;
                }
            }
        }

        return $names;
    }

    private function pengujianFromOrderDetail(TicketSkK3 $ticket): array
    {
        $query = OrderDetail::where('no_quotation', $ticket->no_quotation)->where('is_active', true);
        if ($ticket->periode) {
            $query->where('periode', $ticket->periode);
        }

        return $query->orderBy('id')
            ->get()
            ->map(function ($row) {
                return $this->kategori3Name($row->kategori_3);
            })
            ->filter()
            ->values()
            ->all();
    }

    private function normalizeSamplingBlocks($raw): array
    {
        $decoded = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (!is_array($decoded) || count($decoded) === 0) {
            return [];
        }

        if (isset($decoded['data_sampling'])) {
            return [$decoded];
        }

        $blocks = [];
        foreach ($decoded as $item) {
            if (is_array($item) && (isset($item['data_sampling']) || isset($item['periode_kontrak']))) {
                $blocks[] = $item;
            }
        }

        return $blocks;
    }

    private function kategori3Name($raw): string
    {
        $value = trim((string) $raw);
        if ($value === '') {
            return '';
        }
        if (preg_match('/^\d+\s*-\s*(.+)$/', $value, $match)) {
            return trim($match[1]);
        }
        return $value;
    }

    private function formatTanggalSampling($jadwal): string
    {
        $dates = [];
        foreach ($jadwal as $row) {
            if (!$row->tanggal) {
                continue;
            }
            $start = Carbon::parse($row->tanggal)->startOfDay();
            $span = ((int) $row->durasi > 1) ? (int) $row->durasi : 1;
            for ($i = 0; $i < $span; $i++) {
                $dates[$start->copy()->addDays($i)->format('Y-m-d')] = true;
            }
        }

        ksort($dates);
        $labels = array_map(function ($date) {
            return $this->tanggalIndonesia($date);
        }, array_keys($dates));

        return count($labels) > 0 ? implode(', ', $labels) : '-';
    }

    private function nextDocumentNumber(int $cabangId): string
    {
        $year = Carbon::now()->format('y');
        $cabang = str_pad((string) $cabangId, 2, '0', STR_PAD_LEFT);
        $prefix = 'ISL-' . $cabang . '-SPMB-' . $year;

        $last = TicketSkK3::where('no_document_surat', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->value('no_document_surat');

        $seq = 1;
        if ($last && preg_match('/(\d{4})$/', $last, $match)) {
            $seq = ((int) $match[1]) + 1;
        }

        return $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    private function tanggalIndonesia($date): string
    {
        $bulan = [
            1 => 'Januari',
            'Februari',
            'Maret',
            'April',
            'Mei',
            'Juni',
            'Juli',
            'Agustus',
            'September',
            'Oktober',
            'November',
            'Desember',
        ];
        $parsed = Carbon::parse($date);
        return $parsed->format('j') . ' ' . $bulan[(int) $parsed->format('n')] . ' ' . $parsed->format('Y');
    }

    private function cleanText($value): string
    {
        $text = trim(preg_replace('/\s+/', ' ', str_replace(["\r", "\n"], ' ', (string) $value)));
        return $text;
    }
}
