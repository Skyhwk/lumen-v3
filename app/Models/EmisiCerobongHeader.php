<?php

namespace App\Models;

use App\Models\Concerns\SyncsWsFinalApproval;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\Sector;

class EmisiCerobongHeader extends Sector
{
    use SyncsWsFinalApproval;

    protected $table = 'emisi_cerobong_header';
    public $timestamps = false;

    protected $guarded = [];

    public function dataKodeAnalisa(): BelongsTo
    {
        return $this->belongsTo(DataKodeAnalisa::class, 'data_kode_analisa_id');
    }

    public function scopeWithDataKodeAnalisa(Builder $query): Builder
    {
        return $query->addSelect([
            'data_kode_analisa_id' => $this->matchingDataKodeAnalisa()->select('data_kode_analisa.id'),
        ])->with('dataKodeAnalisa:id,kode_analisa,no_urut');
    }

    public function matchingDataKodeAnalisa(): Builder
    {
        return DataKodeAnalisa::on($this->getConnectionName())
            ->whereColumn('data_kode_analisa.no_sampel', $this->qualifyColumn('no_sampel'))
            ->whereColumn('data_kode_analisa.nama_parameter', $this->qualifyColumn('parameter'))
            ->orderBy('data_kode_analisa.id')
            ->limit(1);
    }

    public function TrackingSatu()
    {
        return $this->hasOne('App\Models\Ftc'::class, 'no_sample', 'no_sampel');
    }

    public function order_detail()
    {
        return $this->belongsTo('App\Models\OrderDetail', 'no_sampel', 'no_sampel')->where('is_active', true);
    }

    public function ws_value_cerobong()
    {
        return $this->belongsTo('App\Models\WsValueEmisiCerobong', 'id', 'id_emisi_cerobong_header')->where('is_active', true);
    }
    
    public function ws_value()
    {
        return $this->belongsTo('App\Models\WsValueEmisiCerobong', 'id', 'id_emisi_cerobong_header')->where('is_active', true);
    }

    public function ws_value_one(){
        return $this->hasOne('App\Models\WsValueEmisiCerobong', 'id_emisi_cerobong_header', 'id')->where('is_active', true);
    }

    public function parameter()
    {
        return $this->belongsTo('App\Models\Parameter', 'id_parameter', 'id')->where('is_active', true);
    }
    public function master_parameter()
    {
        return $this->belongsTo('App\Models\Parameter', 'id_parameter', 'id')->where('is_active', true);
    }
    public function data_lapangan()
    {
        return $this->belongsTo('App\Models\DataLapanganEmisiCerobong', 'no_sampel', 'no_sampel');
    }

      public function parameter_emisi()
    {
        return $this->belongsTo('App\Models\Parameter', 'parameter', 'nama_lab')->where('is_active', true)->where('id_kategori', 5);
    }

    public function createdByKaryawan()
    {
        return $this->belongsTo('App\Models\MasterKaryawan', 'created_by', 'nama_lengkap');
    }
}
