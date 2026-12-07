<?php

namespace App\Models;

class ThrHeader extends Sector
{
    protected $table = 'thr_header';
    public $timestamps = false;

    protected $fillable = [
        'no_document',
        'tahun',
        'jenis_thr',
        'pilihan',
        'status',
        'keterangan',
        'is_active',
        'is_finalize',
        'created_by',
        'created_at',
        'updated_by',
        'updated_at',
        'finalized_by',
        'finalized_at',
        'deleted_by',
        'deleted_at',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'is_finalize' => 'boolean',
        'tahun' => 'integer',
    ];

    public function details()
    {
        return $this->hasMany(ThrDetail::class, 'thr_header_id', 'id')
            ->where('is_active', 1);
    }
}
