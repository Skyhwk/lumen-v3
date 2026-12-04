<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ZipArchive;

class EmployeeDocumentService
{
    public function storageDirectory($karyawanId)
    {
        return public_path('dokumen/dokumen-karyawan/' . $karyawanId);
    }

    public function relativePath($karyawanId, $fileName)
    {
        return 'dokumen/dokumen-karyawan/' . $karyawanId . '/' . $fileName;
    }

    public function ensureDirectory($karyawanId)
    {
        $directory = $this->storageDirectory($karyawanId);
        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        return $directory;
    }

    public function documentTypes()
    {
        if (!Schema::hasTable('employee_documents')) {
            return [];
        }

        $fromDocs = DB::table('employee_documents')
            ->where('is_active', 1)
            ->whereNotNull('document_type')
            ->distinct()
            ->orderBy('document_type')
            ->pluck('document_type');

        $fromSeq = collect();
        if (Schema::hasTable('employee_document_sequences')) {
            $fromSeq = DB::table('employee_document_sequences')
                ->whereNotNull('document_type')
                ->distinct()
                ->orderBy('document_type')
                ->pluck('document_type');
        }

        return $fromDocs->merge($fromSeq)->filter()->unique()->values()->all();
    }

    public function listByKaryawan($karyawanId)
    {
        if (!Schema::hasTable('employee_documents')) {
            return collect();
        }

        return DB::table('employee_documents')
            ->where('karyawan_id', $karyawanId)
            ->where('is_active', 1)
            ->orderByDesc('id')
            ->get()
            ->map(function ($row) {
                $row->jenis_dokumen = $row->document_type;
                $row->nama_file = $row->file_name;
                $row->path_file = $row->file_path;
                $row->ukuran_file = $row->file_size;
                $row->is_image = $this->isImageMime($row->mime_type, $row->file_path);
                $row->is_pdf = $this->isPdfMime($row->mime_type, $row->file_path);
                $row->category = $this->resolveEmployeeDocumentCategory($row->document_type);
                $row->source = 'employee_document';
                $row->can_delete = true;
                return $row;
            });
    }

    /**
     * Dokumen disipliner dari Surat Teguran (ST) + Surat Peringatan (SP).
     * Digital PDF dan TTD basah (manual) ditampilkan sebagai kartu terpisah bila ada.
     */
    public function listDisiplinerByKaryawan($karyawanId)
    {
        $items = collect();
        $karyawanId = (int) $karyawanId;

        if (Schema::hasTable('surat_teguran_disipliner')) {
            $query = DB::table('surat_teguran_disipliner')
                ->where('karyawan_id', $karyawanId)
                ->where('is_active', 1)
                ->whereNotIn('status', ['void', 'cancelled', 'todo']);

            $hasManual = Schema::hasColumn('surat_teguran_disipliner', 'file_path_manual');
            $select = [
                'id',
                'nomor_surat',
                'status',
                'nama_berkas',
                'file_path',
                'file_size',
                'tanggal_terbit',
                'created_at',
            ];
            if ($hasManual) {
                $select[] = 'nama_berkas_manual';
                $select[] = 'file_path_manual';
            }

            $rows = $query->orderByDesc('id')->get($select);
            foreach ($rows as $row) {
                if (trim((string) ($row->file_path ?? '')) !== '') {
                    $items->push($this->mapDisiplinerLetter($row, 'surat_teguran', 'ST', 'digital'));
                }
                if ($hasManual && trim((string) ($row->file_path_manual ?? '')) !== '') {
                    $items->push($this->mapDisiplinerLetter($row, 'surat_teguran', 'ST', 'manual'));
                }
            }
        }

        if (Schema::hasTable('surat_peringatan_disipliner')) {
            $query = DB::table('surat_peringatan_disipliner')
                ->where('karyawan_id', $karyawanId)
                ->where('is_active', 1)
                ->whereNotIn('status', ['void', 'cancelled', 'todo']);

            $hasManual = Schema::hasColumn('surat_peringatan_disipliner', 'file_path_manual');
            $select = [
                'id',
                'jenis_peringatan',
                'nomor_surat',
                'status',
                'nama_berkas',
                'file_path',
                'file_size',
                'tanggal_terbit',
                'created_at',
            ];
            if ($hasManual) {
                $select[] = 'nama_berkas_manual';
                $select[] = 'file_path_manual';
            }

            $rows = $query->orderByDesc('id')->get($select);
            foreach ($rows as $row) {
                $type = strtoupper(trim((string) ($row->jenis_peringatan ?? 'SP1'))) ?: 'SP1';
                if (trim((string) ($row->file_path ?? '')) !== '') {
                    $items->push($this->mapDisiplinerLetter($row, 'surat_peringatan', $type, 'digital'));
                }
                if ($hasManual && trim((string) ($row->file_path_manual ?? '')) !== '') {
                    $items->push($this->mapDisiplinerLetter($row, 'surat_peringatan', $type, 'manual'));
                }
            }
        }

        return $items->values();
    }

    public function storeUploadedFile($karyawanId, UploadedFile $file, $documentType, $createdBy = null)
    {
        if (!Schema::hasTable('employee_documents')) {
            throw new \RuntimeException('Tabel employee_documents belum tersedia.');
        }

        $extension = strtolower($file->getClientOriginalExtension() ?: 'bin');
        if (!in_array($extension, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
            throw new \RuntimeException('Dokumen hanya menerima PDF, JPG, atau PNG.');
        }

        if ($file->getSize() > 5 * 1024 * 1024) {
            throw new \RuntimeException('Ukuran dokumen maksimal 5 MB.');
        }

        $originalName = $file->getClientOriginalName();
        $storedFileName = $this->sanitizeStoredDocumentName($originalName);
        $mimeType = $file->getClientMimeType();
        $directory = $this->ensureDirectory($karyawanId);

        $rawDocumentType = $this->normalizeUploadedDocumentType($documentType);
        $systemCodes = [
            'SPRJ', 'COC', 'PKKP', 'SPKB', 'SPNY', 'NDA', 'NDA-SPV',
            'PKPP', 'PKPP-S', 'SPPA', 'DISIPLINER', 'CLEARANCE', 'MANUAL',
        ];
        $upperType = strtoupper($rawDocumentType);
        $isSystemCode = $rawDocumentType !== '' && in_array($upperType, $systemCodes, true);
        // Label panjang / custom title: simpan apa adanya sebagai title, tanpa nomor urut sistem.
        $useTitleAsType = $rawDocumentType !== '' && !$isSystemCode;

        if ($rawDocumentType === '') {
            $documentType = 'MANUAL';
            $documentNumber = null;
            $year = null;
            $sequenceNumber = null;
            $fileName = $this->uniqueStoredFileName($directory, $originalName, $extension);
        } elseif ($useTitleAsType) {
            $documentType = mb_substr($rawDocumentType, 0, 255);
            $documentNumber = null;
            $year = null;
            $sequenceNumber = null;
            $fileName = $this->uniqueStoredFileName($directory, $originalName, $extension);
        } else {
            $documentType = $upperType;
            [$documentNumber, $year, $sequenceNumber] = $this->nextDocumentNumber($documentType);
            $safeNumber = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $documentNumber);
            $fileName = $safeNumber . '.' . $extension;
        }

        $file->move($directory, $fileName);

        $relativePath = $this->relativePath($karyawanId, $fileName);
        $now = date('Y-m-d H:i:s');

        $id = DB::table('employee_documents')->insertGetId([
            'karyawan_id' => $karyawanId,
            'new_recruitment_id' => null,
            'document_type' => $documentType,
            'document_number' => $documentNumber,
            'sequence_year' => $year,
            'sequence_number' => $sequenceNumber,
            'file_name' => $storedFileName ?: $fileName,
            'file_path' => $relativePath,
            'mime_type' => $mimeType ?: ($extension === 'pdf' ? 'application/pdf' : 'image/' . $extension),
            'file_size' => @filesize($directory . DIRECTORY_SEPARATOR . $fileName) ?: null,
            'status' => 'uploaded',
            'is_active' => 1,
            'generated_by' => $createdBy,
            'generated_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $row = DB::table('employee_documents')->where('id', $id)->first();
        $row->jenis_dokumen = $row->document_type;
        $row->nama_file = $row->file_name;
        $row->path_file = $row->file_path;
        $row->ukuran_file = $row->file_size;
        $row->is_image = $this->isImageMime($row->mime_type, $row->file_path);
        $row->is_pdf = $this->isPdfMime($row->mime_type, $row->file_path);

        return $row;
    }

    public function resolveDownload($id, $karyawanId)
    {
        $row = DB::table('employee_documents')
            ->where('id', $id)
            ->where('karyawan_id', $karyawanId)
            ->where('is_active', 1)
            ->first();

        if (!$row) {
            return null;
        }

        $path = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $row->file_path));
        if (!is_file($path)) {
            return null;
        }

        return [
            'path' => $path,
            'name' => $row->file_name ?: basename($path),
        ];
    }

    public function buildZip($karyawanId, $karyawanName = null)
    {
        $documents = $this->listByKaryawan($karyawanId);
        $disipliner = $this->listDisiplinerByKaryawan($karyawanId);
        if ($documents->isEmpty() && $disipliner->isEmpty()) {
            throw new \RuntimeException('Tidak ada dokumen untuk diunduh.');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'empdocs');
        $zipPath = $tmp . '.zip';
        @unlink($tmp);

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Gagal membuat arsip zip.');
        }

        $added = 0;
        $usedNames = [];

        foreach ($documents as $doc) {
            $path = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $doc->file_path));
            if (!is_file($path)) {
                continue;
            }

            $entry = 'Recruitment/' . ($doc->document_number ?: 'dokumen') . '_' . ($doc->file_name ?: basename($path));
            $entry = $this->uniqueZipEntry($entry, $usedNames);
            $zip->addFile($path, $entry);
            $added++;
        }

        foreach ($disipliner as $doc) {
            $path = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $doc->file_path));
            if (!is_file($path)) {
                continue;
            }

            $entry = 'Disipliner/' . ($doc->document_number ?: 'dokumen') . '_' . ($doc->file_name ?: basename($path));
            $entry = $this->uniqueZipEntry($entry, $usedNames);
            $zip->addFile($path, $entry);
            $added++;
        }

        $zip->close();

        if ($added === 0 || !is_file($zipPath)) {
            @unlink($zipPath);
            throw new \RuntimeException('File dokumen tidak ditemukan di server.');
        }

        $safeName = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $karyawanName ?: 'karyawan');
        return [
            'path' => $zipPath,
            'name' => 'dokumen-karyawan-' . $safeName . '.zip',
        ];
    }

    public function deleteDocument($id, $karyawanId)
    {
        $row = DB::table('employee_documents')
            ->where('id', $id)
            ->where('karyawan_id', $karyawanId)
            ->where('is_active', 1)
            ->first();

        if (!$row) {
            return false;
        }

        DB::table('employee_documents')->where('id', $id)->update([
            'is_active' => 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        return true;
    }

    private function sanitizeStoredDocumentName($fileName)
    {
        $fileName = trim((string) $fileName);
        if ($fileName === '') {
            return $fileName;
        }

        $baseName = pathinfo($fileName, PATHINFO_FILENAME);
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        $baseName = preg_replace('/\s+/', '-', (string) $baseName);
        $baseName = trim($baseName, '-');
        if ($baseName === '') {
            $baseName = 'dokumen';
        }

        if ($extension === '') {
            return $baseName;
        }

        return $baseName . '.' . strtolower($extension);
    }

    private function uniqueStoredFileName($directory, $originalName, $extension)
    {
        $baseName = pathinfo((string) $originalName, PATHINFO_FILENAME);
        $baseName = preg_replace('/\s+/', '-', (string) $baseName);
        $baseName = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $baseName) ?: 'dokumen';
        $baseName = trim($baseName, '.-') ?: 'dokumen';
        $extension = strtolower((string) $extension) ?: 'bin';

        $candidate = $baseName . '.' . $extension;
        if (!is_file($directory . DIRECTORY_SEPARATOR . $candidate)) {
            return $candidate;
        }

        $counter = 1;
        while (is_file($directory . DIRECTORY_SEPARATOR . $baseName . '-' . $counter . '.' . $extension)) {
            $counter++;
        }

        return $baseName . '-' . $counter . '.' . $extension;
    }

    private function nextDocumentNumber($documentType)
    {
        $year = (int) date('Y');
        $yy = substr((string) $year, -2);

        return DB::transaction(function () use ($documentType, $year, $yy) {
            $seq = null;
            if (Schema::hasTable('employee_document_sequences')) {
                $seq = DB::table('employee_document_sequences')
                    ->where('document_type', $documentType)
                    ->where('year', $year)
                    ->lockForUpdate()
                    ->first();

                if (!$seq) {
                    $id = DB::table('employee_document_sequences')->insertGetId([
                        'document_type' => $documentType,
                        'prefix' => $documentType . '-',
                        'year' => $year,
                        'last_number' => 0,
                        'padding' => 4,
                        'created_at' => date('Y-m-d H:i:s'),
                        'updated_at' => date('Y-m-d H:i:s'),
                    ]);
                    $seq = DB::table('employee_document_sequences')->where('id', $id)->first();
                }

                $next = (int) $seq->last_number + 1;
                DB::table('employee_document_sequences')->where('id', $seq->id)->update([
                    'last_number' => $next,
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);

                $padded = str_pad((string) $next, (int) $seq->padding, '0', STR_PAD_LEFT);
                $prefix = (string) $seq->prefix;
                $number = substr($prefix, -1) === '/'
                    ? $prefix . $yy . '-X/' . $padded
                    : $prefix . $yy . $padded;

                return [$number, $year, $next];
            }

            $next = ((int) DB::table('employee_documents')
                ->where('document_type', $documentType)
                ->where('sequence_year', $year)
                ->max('sequence_number')) + 1;
            $number = $documentType . '-' . $yy . str_pad((string) $next, 4, '0', STR_PAD_LEFT);

            return [$number, $year, $next];
        });
    }

    /**
     * Map label panjang (UI) ke kode sistem lama, supaya upload tidak bikin document_type baru.
     * Tipe custom yang belum dikenal tetap dikembalikan apa adanya.
     */
    private function normalizeUploadedDocumentType($documentType)
    {
        $raw = trim((string) $documentType);
        if ($raw === '') {
            return '';
        }

        $labelToCode = [
            'Master Perjanjian Masa Pelatihan' => 'SPRJ',
            'Code of Conduct' => 'COC',
            'Pernyataan Pelaksanaan Kewajiban terkait Kerahasiaan Perusahaan' => 'PKKP',
            'Surat Pernyataan Karyawan Baru' => 'SPKB',
            'Komitmen Terhadap Kebijakan Anti Korupsi, Kolusi, Nepotisme, dan Gratifikasi' => 'SPNY',
            'Perjanjian Kerahasiaan dan Non-Kompetisi (Staff tanpa Jangka Waktu)' => 'NDA',
            'Perjanjian Kerahasiaan dan Non-Kompetisi (Supervisor dan Manager)' => 'NDA-SPV',
            'Pernyataan Kepatuhan Peraturan Perusahaan - Non Sampling' => 'PKPP',
            'Pernyataan Kepatuhan Peraturan Perusahaan - Sampling' => 'PKPP-S',
            'Penerimaan Aset Perusahaan' => 'SPPA',
        ];

        foreach ($labelToCode as $label => $code) {
            if (strcasecmp($raw, $label) === 0) {
                return $code;
            }
        }

        return $raw;
    }

    private function resolveEmployeeDocumentCategory($documentType)
    {
        $type = strtoupper(trim((string) $documentType));
        if ($type === '') {
            return 'recruitment';
        }
        if (preg_match('/^(DISIPLINER|SP[123]|ST|SURAT[_\s-]?PERINGATAN|SURAT[_\s-]?TEGURAN)/', $type)) {
            return 'disipliner';
        }
        if (preg_match('/^(CLEARANCE|EXIT[_\s-]?CLEARANCE|SURAT[_\s-]?CLEARANCE)/', $type)) {
            return 'clearance';
        }

        return 'recruitment';
    }

    private function mapDisiplinerLetter($row, $source, $documentType, $variant)
    {
        $isManual = $variant === 'manual';
        $filePath = $isManual
            ? trim((string) ($row->file_path_manual ?? ''))
            : trim((string) ($row->file_path ?? ''));
        $fileName = $isManual
            ? trim((string) ($row->nama_berkas_manual ?? ''))
            : trim((string) ($row->nama_berkas ?? ''));
        $nomor = trim((string) ($row->nomor_surat ?? ''));
        if ($fileName === '') {
            $fileName = $nomor !== ''
                ? ($nomor . ($isManual ? '-TTD-BASAH.pdf' : '.pdf'))
                : ($documentType . ($isManual ? '-TTD-BASAH.pdf' : '.pdf'));
        }

        $titleType = $isManual ? ($documentType . ' TTD Basah') : $documentType;
        $syntheticId = ($source === 'surat_teguran' ? 'st' : 'sp') . '-' . $variant . '-' . (int) $row->id;

        return (object) [
            'id' => $syntheticId,
            'source_id' => (int) $row->id,
            'source' => $source,
            'variant' => $variant,
            'category' => 'disipliner',
            'can_delete' => false,
            'document_type' => $titleType,
            'jenis_dokumen' => $titleType,
            'document_number' => $nomor !== '' ? $nomor : null,
            'file_name' => $fileName,
            'nama_file' => $fileName,
            'file_path' => $filePath,
            'path_file' => $filePath,
            'mime_type' => $this->isPdfMime('', $filePath) ? 'application/pdf' : 'application/octet-stream',
            'file_size' => $isManual ? null : ($row->file_size ?? null),
            'ukuran_file' => $isManual ? null : ($row->file_size ?? null),
            'status' => 'generated',
            'is_active' => 1,
            'is_image' => $this->isImageMime('', $filePath),
            'is_pdf' => $this->isPdfMime('', $filePath),
            'letter_status' => $row->status ?? null,
            'generated_at' => $row->tanggal_terbit ?? $row->created_at ?? null,
        ];
    }

    private function uniqueZipEntry($entry, array &$usedNames)
    {
        $entry = preg_replace('/\\\\+/', '/', (string) $entry);
        if (!isset($usedNames[$entry])) {
            $usedNames[$entry] = true;
            return $entry;
        }

        $dir = dirname($entry);
        $base = pathinfo($entry, PATHINFO_FILENAME);
        $ext = pathinfo($entry, PATHINFO_EXTENSION);
        $counter = 1;
        do {
            $candidate = ($dir !== '.' ? $dir . '/' : '') . $base . '-' . $counter . ($ext !== '' ? '.' . $ext : '');
            $counter++;
        } while (isset($usedNames[$candidate]));

        $usedNames[$candidate] = true;
        return $candidate;
    }

    private function isImageMime($mime, $path)
    {
        $mime = strtolower((string) $mime);
        if (strpos($mime, 'image/') === 0) {
            return true;
        }

        return (bool) preg_match('/\.(jpe?g|png|gif|webp)$/i', (string) $path);
    }

    private function isPdfMime($mime, $path)
    {
        if (stripos((string) $mime, 'pdf') !== false) {
            return true;
        }

        return (bool) preg_match('/\.pdf$/i', (string) $path);
    }
}
