<?php

namespace App\Models;

class MasterTemplateKodeAnalisa extends Sector
{
    public const STATUS_ACTIVE = 1;
    public const STATUS_DELETED = 0;

    protected $table = 'master_template_kode_analisa';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = [
        'nama_parameter' => 'array',
        'is_active' => 'integer',
    ];

    public function scopeActive($query)
    {
        return $query->where('is_active', self::STATUS_ACTIVE);
    }
}
