<?php

namespace App\Models;

class PrgWorkPackage extends Sector
{
    protected $table = 'prg_work_packages';

    protected $guarded = ['id'];

    protected $casts = [
        'is_active' => 'boolean',
        'planned_start' => 'date:Y-m-d',
        'planned_end' => 'date:Y-m-d',
        'planned_hours' => 'float',
    ];

    public function project()
    {
        return $this->belongsTo(PrgProject::class, 'project_id');
    }

    public function timeLogs()
    {
        return $this->hasMany(PrgTimeLog::class, 'work_package_id');
    }

    public function dependsOn()
    {
        return $this->belongsTo(self::class, 'depends_on_package_id');
    }
}