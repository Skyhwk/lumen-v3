<?php

namespace App\Models;

use App\Support\SuratPeringatanStatus;

class SuratPeringatanDisipliner extends Sector
{
    public const TYPE_SP1 = 'SP1';
    public const TYPE_SP2 = 'SP2';
    public const TYPE_SP3 = 'SP3';

    public const STATUS_TODO = SuratPeringatanStatus::TODO;
    public const STATUS_DRAFT = SuratPeringatanStatus::DRAFT;
    public const STATUS_MENUNGGU_VERIFIKASI = SuratPeringatanStatus::MENUNGGU_VERIFIKASI;
    public const STATUS_MENUNGGU_PENGESAHAN = SuratPeringatanStatus::MENUNGGU_PENGESAHAN;
    public const STATUS_KELENGKAPAN_DOKUMEN = SuratPeringatanStatus::KELENGKAPAN_DOKUMEN;
    public const STATUS_ISSUED = SuratPeringatanStatus::ISSUED;
    public const STATUS_VOID = SuratPeringatanStatus::VOID;
    public const STATUS_CANCELLED = SuratPeringatanStatus::CANCELLED;

    protected $table = 'surat_peringatan_disipliner';

    protected $guarded = ['id'];

    protected $casts = [
        'tanggal_terbit' => 'date',
        'tanggal_kejadian' => 'date',
        'tanggal_berlaku_mulai' => 'date',
        'tanggal_berlaku_selesai' => 'date',
        'is_active' => 'boolean',
        'dengan_sanksi' => 'boolean',
        'tahun_nomor' => 'integer',
        'urutan_nomor' => 'integer',
        'masa_berlaku_bulan' => 'integer',
        'file_size' => 'integer',
    ];

    public function karyawan()
    {
        return $this->belongsTo(MasterKaryawan::class, 'karyawan_id');
    }

    public function suratSebelumnya()
    {
        return $this->belongsTo(self::class, 'id_surat_sebelumnya');
    }
}
