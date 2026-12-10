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

}