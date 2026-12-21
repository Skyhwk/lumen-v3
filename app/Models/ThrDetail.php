<?php

namespace App\Models;

class ThrDetail extends Sector
{
    protected $table = 'thr_detail';
    public $timestamps = false;

    protected $fillable = [
        'thr_header_id',
        'id_karyawan',
        'nik_karyawan',
        'nama_karyawan',
        'status_kerja',
        'masa_kerja',
        'masa_kerja_bulan',
        'gaji_pokok',
        'thr_sebelum_potongan',
        'potongan',
        'jumlah_thr',
        'nama_bank',
        'no_rekening',
        'is_active',
        'created_by',
        'created_at',
        'updated_by',
        'updated_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_paid' => 'boolean',
        'masa_kerja_bulan' => 'integer',
        'gaji_pokok' => 'float',
        'thr_sebelum_potongan' => 'float',
        'potongan' => 'float',
        'jumlah_thr' => 'float',
    ];

    public function header()
    {
        return $this->belongsTo(ThrHeader::class, 'thr_header_id', 'id');
    }

    public function karyawan()
    {
        return $this->belongsTo(MasterKaryawan::class, 'id_karyawan', 'id');
    }
}
