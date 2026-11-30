<?php

namespace App\Models;

class PrgQaGate extends Sector
{
    protected $table = 'prg_qa_gates';

    protected $guarded = ['id'];

    protected $casts = [
        'is_active' => 'boolean',
    ];
}