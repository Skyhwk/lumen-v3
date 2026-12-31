<?php

namespace App\Models\Greatday;

use App\Models\Greatday\Concerns\UsesGreatdayAuthSupportConnection;
use App\Models\Gd\GdUser;
use Illuminate\Database\Eloquent\Model;

class OTP extends Model
{
    use UsesGreatdayAuthSupportConnection;

    protected $table = 'gd_one_time_password';

    protected $guarded = [];

    public $timestamps = false;

    public function user()
    {
        return $this->belongsTo(GdUser::class, 'user_id', 'karyawan_id');
    }
}
