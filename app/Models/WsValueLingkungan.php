<?php

namespace App\Models;

use App\Models\Sector;

/**
 * Tabel legacy ws_value_lingkungan — baca fallback saja. Tulis lewat WsValueUdara / WsValueLookup::persist.
 */
class WsValueLingkungan extends Sector
{
    protected $table = 'ws_value_lingkungan';

    public $timestamps = false;

    protected $guarded = [];

    public function dataLapanganLingkunganHidup()
    {
        return $this->belongsTo(DataLapanganLingkunganHidup::class, 'no_sampel', 'no_sampel');
    }

    public function dataLapanganLingkunganKerja()
    {
        return $this->belongsTo(DataLapanganLingkunganKerja::class, 'no_sampel', 'no_sampel');
    }

    public function detailLingkunganHidup()
    {
        return $this->belongsTo(DetailLingkunganHidup::class, 'no_sampel', 'no_sampel');
    }

    public function detailLingkunganKerja()
    {
        return $this->belongsTo(DetailLingkunganKerja::class, 'no_sampel', 'no_sampel');
    }

    public function subkontrak()
    {
        return $this->belongsTo(Subkontrak::class, 'id_subkontrak', 'id');
    }

    public function lingkungan()
    {
        return $this->belongsTo(LingkunganHeader::class, 'lingkungan_header_id', 'id');
    }

    public function directlain()
    {
        return $this->belongsTo(DirectLainHeader::class, 'lingkungan_header_id', 'id');
    }

    public function partikulat()
    {
        return $this->belongsTo(PartikulatHeader::class, 'lingkungan_header_id', 'id');
    }

    public function microbiologi()
    {
        return $this->belongsTo(MicrobioHeader::class, 'lingkungan_header_id', 'id');
    }

    public function save(array $options = [])
    {
        if ($this->exists && $this->getTable() === 'ws_value_lingkungan') {
            $dirty = $this->getDirty();
            $legacyOnly = $dirty !== []
                && empty(array_diff(array_keys($dirty), ['is_active', 'no_sampel', 'no_sampel_lama', 'status']));

            if ($legacyOnly) {
                return parent::save($options);
            }
        }

        return \App\Support\WsValueLookup::persist($this);
    }
}