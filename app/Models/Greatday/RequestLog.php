<?php

namespace App\Models\Greatday;

use App\Models\Gd\Concerns\UsesGdProduksiConnection;
use Illuminate\Database\Eloquent\Model;

class RequestLog extends Model
{
    use UsesGdProduksiConnection;

    protected $table = 'gd_request_log';

    protected $guarded = [];

    public $timestamps = false;
}
