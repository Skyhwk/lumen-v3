<?php

namespace App\Models;

class DataKodeAnalisa extends Sector
{
    protected $table = 'data_kode_analisa';

    protected $fillable = [
        'no_sampel',
        'jenis_botol',
        'id_parameter',
        'nama_parameter',
        'kode_analisa',
        'no_urut',
        'tanggal_scanned',
        'scanned_by',
    ];

    public $timestamps = true;

    public function getKodeLengkapAttribute(): string
    {
        return (string) $this->kode_analisa . (string) $this->no_urut;
    }
}
