<?php

namespace App\Support;

/**
 * Arsip scan/PDF hasil TTD basah — satu folder dengan PDF digital & master TTD:
 * dokumen/disipliner/surat-peringatan/{karyawan_id}/
 */
class SuratPeringatanTtdBasahStorage
{
    public const STORAGE_DIR = 'dokumen/disipliner/surat-peringatan';

    /** @deprecated Folder lama per nomor surat */
    public const LEGACY_PREFIX = 'dokumentasi/disipliner/surat-peringatan-ttd';

    public static function folderRelativeForKaryawan(int $karyawanId): string
    {
        return self::STORAGE_DIR . '/' . max(0, $karyawanId);
    }

    public static function nomorFolderSegment(string $nomorSurat): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '_', trim($nomorSurat));

        return $safe !== '' ? $safe : 'tanpa-nomor';
    }

    public static function legacyFolderRelative(string $nomorSurat): string
    {
        return self::LEGACY_PREFIX . '/' . self::nomorFolderSegment($nomorSurat);
    }

    public static function publicDirectoryForKaryawan(int $karyawanId): string
    {
        $relative = self::folderRelativeForKaryawan($karyawanId);
        $dir = public_path(str_replace('/', DIRECTORY_SEPARATOR, $relative));
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('Folder arsip surat peringatan gagal dibuat: ' . $relative);
        }

        return $dir;
    }

    public static function normalizeStoredName(string $item): string
    {
        $item = str_replace('\\', '/', trim($item));
        if ($item === '' || strpos($item, '..') !== false) {
            return '';
        }

        return strpos($item, '/') !== false ? basename($item) : $item;
    }

    public static function toRelativePath(int $karyawanId, string $stored): string
    {
        $name = self::normalizeStoredName($stored);
        if ($name === '') {
            return '';
        }

        return self::folderRelativeForKaryawan($karyawanId) . '/' . $name;
    }

    /**
     * Lokasi file: folder baru (karyawan) dulu, fallback folder legacy (nomor surat).
     */
    public static function resolveRelativePath(int $karyawanId, string $nomorSurat, string $stored): string
    {
        $name = self::normalizeStoredName($stored);
        if ($name === '') {
            return '';
        }

        $candidates = [
            self::toRelativePath($karyawanId, $name),
            self::legacyFolderRelative($nomorSurat) . '/' . $name,
        ];

        foreach ($candidates as $relative) {
            $abs = public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative));
            if (is_file($abs)) {
                return $relative;
            }
        }

        return $candidates[0];
    }

    public static function resolveAbsolutePath(int $karyawanId, string $nomorSurat, string $stored): string
    {
        $relative = self::resolveRelativePath($karyawanId, $nomorSurat, $stored);
        if ($relative === '') {
            return '';
        }

        return public_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative));
    }

    /**
     * @return array<int, string>
     */
    public static function decodeList($value): array
    {
        if (is_array($value)) {
            $items = $value;
        } else {
            $decoded = json_decode((string) $value, true);
            $items = is_array($decoded) ? $decoded : [];
        }

        $names = [];
        foreach ($items as $item) {
            $name = self::normalizeStoredName((string) $item);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param array<int, string> $storedNames
     * @return array<int, array{file_name: string, file_path: string}>
     */
    public static function expandForApi(int $karyawanId, string $nomorSurat, array $storedNames): array
    {
        $out = [];
        foreach ($storedNames as $name) {
            $path = self::resolveRelativePath($karyawanId, $nomorSurat, $name);
            if ($path !== '') {
                $out[] = [
                    'file_name' => basename($path),
                    'file_path' => $path,
                ];
            }
        }

        return $out;
    }

    /**
     * Pindahkan arsip dari folder legacy ke folder karyawan (idempotent).
     *
     * @return int jumlah file yang dipindahkan
     */
    public static function migrateFilesToKaryawanFolder(int $karyawanId, string $nomorSurat, array $storedNames): int
    {
        $moved = 0;
        $destDir = self::publicDirectoryForKaryawan($karyawanId);

        foreach ($storedNames as $name) {
            $name = self::normalizeStoredName($name);
            if ($name === '') {
                continue;
            }

            $destAbs = $destDir . DIRECTORY_SEPARATOR . $name;
            if (is_file($destAbs)) {
                continue;
            }

            $legacyRel = self::legacyFolderRelative($nomorSurat) . '/' . $name;
            $legacyAbs = public_path(str_replace('/', DIRECTORY_SEPARATOR, $legacyRel));
            if (!is_file($legacyAbs)) {
                continue;
            }

            if (@rename($legacyAbs, $destAbs)) {
                $moved++;
            }
        }

        return $moved;
    }
}