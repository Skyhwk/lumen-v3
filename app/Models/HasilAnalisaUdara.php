<?php

namespace App\Models;

use App\Models\Sector;

class HasilAnalisaUdara extends Sector
{
    protected $table = 'hasil_analisa_udara';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'input_analis' => 'array',
        'data_perhitungan' => 'array',
        'tipe_koreksi' => 'integer',
        'hasil_analisa' => 'array',
        'hasil_analisa_koreksi' => 'array',
        'input_koreksi' => 'array',
        'note_migrasi' => 'array',
        'is_personal' => 'boolean',
        'is_active' => 'boolean',
        'is_approved' => 'boolean',
        'is_retest' => 'boolean',
        'lhps' => 'boolean',
    ];

    public function orderDetail()
    {
        return $this->belongsTo(OrderDetail::class, 'id_order_detail', 'id');
    }

    public function parameter()
    {
        return $this->belongsTo(Parameter::class, 'id_parameter', 'id');
    }
}
