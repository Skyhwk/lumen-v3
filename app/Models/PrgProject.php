<?php

namespace App\Models;

class PrgProject extends Sector
{
    protected $table = 'prg_projects';

    protected $guarded = ['id'];

    protected $casts = [
        'release_channels' => 'array',
        'is_active' => 'boolean',
        'skip_release_checklist' => 'boolean',
        'target_start' => 'date:Y-m-d',
        'target_done' => 'date:Y-m-d',
        'planned_hours' => 'float',
        'actual_hours' => 'float',
    ];

    public function packages()
    {
        return $this->hasMany(PrgWorkPackage::class, 'project_id');
    }

    public function qaGates()
    {
        return $this->hasMany(PrgQaGate::class, 'project_id');
    }
}