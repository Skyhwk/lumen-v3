<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HasilAnalisaAir extends Sector
{
    protected $table = 'hasil_analisa_air';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'input_analis' => 'array',
        'is_active' => 'boolean',
        'percobaan_ke' => 'integer',
    ];

    public function order_detail(): BelongsTo
    {
        return $this->belongsTo(OrderDetail::class, 'no_sampel', 'no_sampel');
    }

    public function dataKodeAnalisa(): BelongsTo
    {
        return $this->belongsTo(DataKodeAnalisa::class, 'id_data_kode_analisa');
    }

    public function scopeForStp(Builder $query, $idStp): Builder
    {
        if ($idStp === null || $idStp === '') {
            return $query;
        }

        return $query->where('id_stp', (int) $idStp);
    }

    public function scopeWorksheetApproved(Builder $query, bool $approved): Builder
    {
        return $approved
            ? $query->whereNotNull('approved_atasan_at')
            : $query->whereNull('approved_atasan_at');
    }

    public function kodeAnalisaLabel(): string
    {
        if ($this->relationLoaded('dataKodeAnalisa') && $this->dataKodeAnalisa) {
            return $this->dataKodeAnalisa->kode_lengkap;
        }

        if ($this->id_data_kode_analisa) {
            $row = DataKodeAnalisa::find($this->id_data_kode_analisa);

            return $row ? $row->kode_lengkap : 'N/A';
        }

        $row = DataKodeAnalisa::where('no_sampel', $this->no_sampel)
            ->where('nama_parameter', $this->nama_parameter)
            ->orderBy('id')
            ->first();

        return $row ? $row->kode_lengkap : 'N/A';
    }

    public function inputAnalisValue(string $key, $default = null)
    {
        $input = $this->input_analis;

        return is_array($input) && array_key_exists($key, $input) ? $input[$key] : $default;
    }
}