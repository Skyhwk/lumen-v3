<?php

namespace App\Models;

class HasilDirectUdara extends Sector
{
    protected $table = 'hasil_direct_udara';
    public $timestamps = false;

    protected $guarded = ['id', 'kelompok_hasil', 'parameter_kunci'];

    protected $casts = [
        'input_fdl' => 'array',
        'hasil_analisa' => 'array',
        'input_koreksi' => 'array',
        'hasil_analisa_koreksi' => 'array',
        'evaluasi_tc' => 'array',
        'is_active' => 'boolean',
        'is_approved' => 'boolean',
        'lhps' => 'boolean',
    ];

    public function orderDetail()
    {
        return $this->belongsTo(OrderDetail::class, 'id_order_detail');
    }

    public function parameter()
    {
        return $this->belongsTo(Parameter::class, 'id_parameter');
    }
}
