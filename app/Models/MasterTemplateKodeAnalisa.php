<?php

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;

class MasterTemplateKodeAnalisa extends Sector
{
    use SoftDeletes;

    protected $table = 'master_template_kode_analisa';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = [
        'nama_parameter' => 'array',
    ];
}
