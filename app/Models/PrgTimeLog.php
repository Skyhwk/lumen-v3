<?php

namespace App\Models;

class PrgTimeLog extends Sector
{
    protected $table = 'prg_time_logs';

    protected $guarded = ['id'];

    public function workPackage()
    {
        return $this->belongsTo(PrgWorkPackage::class, 'work_package_id');
    }
}