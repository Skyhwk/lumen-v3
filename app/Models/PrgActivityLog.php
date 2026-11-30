<?php

namespace App\Models;

class PrgActivityLog extends Sector
{
    protected $table = 'prg_activity_logs';

    protected $guarded = ['id'];

    protected $casts = [
        'payload' => 'array',
    ];

    public $timestamps = false;
}