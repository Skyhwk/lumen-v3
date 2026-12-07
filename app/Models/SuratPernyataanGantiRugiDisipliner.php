<?php

namespace App\Models;

use App\Support\SuratGantiRugiStatus;

class SuratPernyataanGantiRugiDisipliner extends Sector
{
    protected $table = 'surat_pernyataan_ganti_rugi_disipliner';

    protected $guarded = ['id'];

    protected $casts = [
        'tanggal_terbit' => 'date',
        'harga_dasar_barang' => 'float',
        'persentase_ganti_rugi' => 'float',
        'nominal_ganti_rugi' => 'float',
        'nominal_potongan' => 'float',
        'is_active' => 'boolean',
        'tahun_nomor' => 'integer',
        'urutan_nomor' => 'integer',
        'tenor' => 'integer',
        'file_size' => 'integer',
    ];

    public function karyawan()
    {
        return $this->belongsTo(MasterKaryawan::class, 'karyawan_id');
    }

    public function suratTeguran()
    {
        return $this->belongsTo(SuratTeguranDisipliner::class, 'surat_teguran_id');
    }

    public function isKesanggupanFilled(): bool
    {
        $status = strtolower(trim((string) $this->status));

        return in_array($status, [SuratGantiRugiStatus::KESANGGUPAN_DIISI, SuratGantiRugiStatus::DENDA_TERBIT], true);
    }
}