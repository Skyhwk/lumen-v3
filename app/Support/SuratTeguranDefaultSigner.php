<?php

namespace App\Support;

use App\Models\MasterKaryawan;
use Illuminate\Support\Str;

/**
 * Pengesah resmi Surat Teguran (Manager Legal & Disciplinary) untuk impor historis / perbaikan data.
 */
final class SuratTeguranDefaultSigner
{
  private const JABATAN_PATTERNS = [
    'Legal & Disciplinary Manager',
    'Legal & Disciplin Manager',
    'Legal Manager',
  ];

  /**
   * @return array{nama: string, jabatan: string, published_by: string, karyawan_id: int|null}
   */
  public static function resolve(): array
  {
    $signer = self::queryPreferredSigner();
    if ($signer === null) {
      return [
        'nama' => '',
        'jabatan' => '',
        'published_by' => '',
        'karyawan_id' => null,
      ];
    }

    $namaRaw = trim((string) ($signer->nama_lengkap ?? ''));
    $nama = $namaRaw !== ''
      ? Str::title(mb_strtolower($namaRaw, 'UTF-8'))
      : '';
    $jabatan = trim((string) ($signer->jabatan ?? ''));

    return [
      'nama' => $nama,
      'jabatan' => $jabatan,
      'published_by' => $namaRaw !== '' ? $namaRaw : $nama,
      'karyawan_id' => (int) $signer->id,
    ];
  }

  private static function queryPreferredSigner(): ?MasterKaryawan
  {
    $q = MasterKaryawan::query()->where('is_active', true);

    foreach (self::JABATAN_PATTERNS as $pattern) {
      $row = (clone $q)->where('jabatan', 'like', '%' . $pattern . '%')->orderBy('id')->first([
        'id',
        'nama_lengkap',
        'jabatan',
      ]);
      if ($row !== null) {
        return $row;
      }
    }

    $row = (clone $q)
      ->where('jabatan', 'like', '%Legal%')
      ->where('jabatan', 'like', '%Disciplin%')
      ->orderBy('id')
      ->first(['id', 'nama_lengkap', 'jabatan']);

    if ($row !== null) {
      return $row;
    }

    return MasterKaryawan::query()
      ->where('is_active', true)
      ->where('nama_lengkap', 'like', '%tephanie%')
      ->orderBy('id')
      ->first(['id', 'nama_lengkap', 'jabatan']);
  }
}