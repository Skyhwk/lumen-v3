<?php

namespace App\Models\Greatday;

use App\Models\Greatday\Concerns\UsesGreatdayAuthSupportConnection;
use Illuminate\Database\Eloquent\Model;

class TemporaryForgot extends Model
{
    use UsesGreatdayAuthSupportConnection;

    protected $table = 'gd_temporary_forgot';

    protected $guarded = [];

    public $timestamps = false;
}
