<?php

namespace App\Services;

use App\Helpers\HelperSatuan;
use App\Models\MdlEmisi;
use App\Models\Parameter;

class MdlEmisiKendaraanService
{
    public static function context(): array
    {
        $aliases = [
            'CO' => ['CO', 'Co', 'CO (Bensin)', 'CO (Gas)'],
            'HC' => ['HC', 'HC (Bensin)', 'HC (Gas)'],
            'OP' => ['Opasitas', 'Opasitas (Solar)'],
        ];
        $names = array_merge(...array_values($aliases));

        $parameters = Parameter::where('is_active', true)
            ->where('id_kategori', 5)
            ->whereIn('nama_lab', $names)
            ->get();

        $mdl = MdlEmisi::where('is_active', true)
            ->whereIn('parameter_id', $parameters->pluck('id'))
            ->orderByDesc('id')
            ->get()
            ->unique('parameter_id')
            ->keyBy('parameter_id');

        return [
            'aliases' => $aliases,
            'parameters' => $parameters->keyBy('nama_lab'),
            'byId' => $parameters->keyBy('id'),
            'mdl' => $mdl,
        ];
    }

    public static function format($hasil, $kode, array $ctx, $baku = null)
    {
        if ($hasil === null || $hasil === '' || $hasil === '-' || $hasil === '##') {
            return $hasil;
        }
        if (is_string($hasil) && str_contains($hasil, '<')) {
            return $hasil;
        }

        $names = $ctx['aliases'][$kode] ?? [];
        if ($baku && !empty($baku->parameter)) {
            $names = array_values(array_unique(array_merge([$baku->parameter], $names)));
        }

        $limit = null;
        if ($baku && !empty($baku->id_parameter) && isset($ctx['mdl'][$baku->id_parameter])) {
            $parameter = $ctx['byId']->get($baku->id_parameter);
            $satuan = $baku->satuan ?: ($parameter->satuan ?? null);
            $limit = self::nilaiMdl($ctx['mdl'][$baku->id_parameter], $satuan);
        }

        if ($limit === null) {
            foreach ($names as $name) {
                $parameter = $ctx['parameters']->get($name);
                if (!$parameter || !isset($ctx['mdl'][$parameter->id])) {
                    continue;
                }
                $satuan = ($baku->satuan ?? null) ?: $parameter->satuan;
                $limit = self::nilaiMdl($ctx['mdl'][$parameter->id], $satuan);
                if ($limit !== null && $limit !== '') {
                    break;
                }
            }
        }

        if ($limit === null || $limit === '' || !is_numeric($hasil) || !is_numeric($limit)) {
            return $hasil;
        }
        if ((float) $hasil < (float) $limit) {
            return '<' . $limit;
        }

        return $hasil;
    }

    private static function nilaiMdl($mdl, $satuan)
    {
        if (!$mdl) {
            return null;
        }

        if ($satuan) {
            $index = HelperSatuan::emisi($satuan);
            if ($index !== null) {
                $col = 'C' . $index;
                $value = $mdl->{$col};
                return ($value === null || $value === '') ? null : $value;
            }
        }

        $filled = [];
        for ($i = config('column_ws.ws_value_emisi.min'); $i <= config('column_ws.ws_value_emisi.max'); $i++) {
            $col = $i === 0 ? 'C' : 'C' . $i;
            $value = $mdl->{$col};
            if ($value !== null && $value !== '') {
                $filled[] = $value;
            }
        }

        return count($filled) === 1 ? $filled[0] : null;
    }
}
