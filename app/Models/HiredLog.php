<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HiredLog extends Model
{
    public const ACTION_PAYROLL_STEP_SAVE = 'payroll_step_save';
    public const ACTION_MIGRATE = 'migrate';

    protected $table = 'hired_log';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'new_recruitment_id' => 'integer',
        'karyawan_id' => 'integer',
        'created_at' => 'datetime',
    ];

    public function getPayrollPayloadAttribute($value)
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (is_array($value)) {
            return $value;
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function setPayrollPayloadAttribute($value)
    {
        if (is_string($value)) {
            $this->attributes['payroll_payload'] = $value;
            return;
        }

        $this->attributes['payroll_payload'] = json_encode(
            is_array($value) ? $value : [],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    public function recruitment()
    {
        return $this->belongsTo(NewRecruitment::class, 'new_recruitment_id');
    }

    public function karyawan()
    {
        return $this->belongsTo(MasterKaryawan::class, 'karyawan_id');
    }
}
