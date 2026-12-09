<?php

namespace App\Models;

class HasilAnalisaAir extends Sector
{
    protected $table = 'hasil_analisa_air';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'input_analis' => 'array',
        'is_active' => 'boolean',
        'is_total' => 'integer',
        'percobaan_ke' => 'integer',
    ];

    public function dataKodeAnalisa()
    {
        return $this->belongsTo(DataKodeAnalisa::class, 'id_data_kode_analisa', 'id');
    }
}