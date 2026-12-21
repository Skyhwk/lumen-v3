<?php

namespace App\Models;

use App\Models\Concerns\HasWorksheetAirAnalysisCode;
use App\Models\Concerns\SyncsWsFinalApproval;
use Illuminate\Database\Eloquent\Model;
use App\Models\Sector;
use App\Models\Concerns\SyncsWsValueAirFromChild;

class Colorimetri extends Sector
{
    use HasWorksheetAirAnalysisCode;
    use SyncsWsFinalApproval;

    use SyncsWsValueAirFromChild;
    protected $table = "colorimetri";
    public $timestamps = false;

    protected $guarded = [];

    public function ws_value() {
        return $this->belongsTo('App\Models\WsValueAir', 'id', 'id_colorimetri')->where('is_active', true);
    }

    public function ws_value_retest() {
        return $this->belongsTo('App\Models\WsValueAir', 'id', 'id_colorimetri');
    }

    public function order_detail() {
        return $this->belongsTo('App\Models\OrderDetail', 'no_sampel', 'no_sampel');
    }

    public function TrackingSatu()
    {
        return $this->hasOne('App\Models\Ftc'::class, 'no_sample', 'no_sampel');
    }

    public function master_parameter_air() {
        return $this->belongsTo('App\Models\Parameter', 'parameter', 'nama_lab')
            ->where('id_kategori', 1)
            ->where('is_active', true);
    }

    public function master_parameter_padatan() {
        return $this->belongsTo('App\Models\Parameter', 'parameter', 'nama_lab')
            ->where('id_kategori', 6)
            ->where('is_active', true);
    }
    
    public function baku_mutu() {
        return $this->belongsTo('App\Models\MasterBakumutu', 'parameter', 'parameter');
    }

    public function createdByKaryawan()
    {
        return $this->belongsTo('App\Models\MasterKaryawan', 'created_by', 'nama_lengkap');
    }
}
