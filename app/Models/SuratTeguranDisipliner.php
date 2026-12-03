<?php

namespace App\Models;

use App\Support\SuratTeguranStatus;

class SuratTeguranDisipliner extends Sector
{
    public const STATUS_TODO = SuratTeguranStatus::TODO;
    public const STATUS_DRAFT = SuratTeguranStatus::DRAFT;
    public const STATUS_MENUNGGU_VERIFIKASI = SuratTeguranStatus::MENUNGGU_VERIFIKASI;
    public const STATUS_MENUNGGU_PENGESAHAN = SuratTeguranStatus::MENUNGGU_PENGESAHAN;
    public const STATUS_KELENGKAPAN_DOKUMEN = SuratTeguranStatus::KELENGKAPAN_DOKUMEN;
    public const STATUS_ISSUED = SuratTeguranStatus::ISSUED;
    public const STATUS_VOID = SuratTeguranStatus::VOID;
    public const STATUS_CANCELLED = SuratTeguranStatus::CANCELLED;

    protected $table = 'surat_teguran_disipliner';

    protected $guarded = ['id'];

    protected $casts = [
        'tanggal_terbit' => 'date',
        'tanggal_kejadian' => 'date',
        'is_active' => 'boolean',
        'tahun_nomor' => 'integer',
        'urutan_nomor' => 'integer',
        'file_size' => 'integer',
    ];

    public function karyawan()
    {
        return $this->belongsTo(MasterKaryawan::class, 'karyawan_id');
    }
}
