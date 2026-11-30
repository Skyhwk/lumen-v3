<?php

namespace App\Models;

class PrgReleaseChecklist extends Sector
{
    protected $table = 'prg_release_checklists';

    protected $guarded = ['id'];

    protected $casts = [
        'is_required' => 'boolean',
        'is_done' => 'boolean',
    ];
}