<?php

namespace App\Models\Concerns;

use App\Models\DataKodeAnalisa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait HasWorksheetAirAnalysisCode
{
    public function dataKodeAnalisa(): BelongsTo
    {
        return $this->belongsTo(DataKodeAnalisa::class, 'data_kode_analisa_id');
    }

    public function scopeWithDataKodeAnalisa(Builder $query): Builder
    {
        // The relation key comes from the sample and parameter match.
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
}
