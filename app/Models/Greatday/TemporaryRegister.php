<?php

namespace App\Models\Greatday;

use App\Models\Greatday\Concerns\UsesGreatdayAuthSupportConnection;
use Illuminate\Database\Eloquent\Model;

class TemporaryRegister extends Model
{
    use UsesGreatdayAuthSupportConnection;

    protected $table = 'gd_temporary_register';

    protected $guarded = [];

    public $timestamps = false;
}
