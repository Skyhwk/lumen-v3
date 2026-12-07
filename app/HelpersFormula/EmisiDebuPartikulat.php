<?php

namespace App\HelpersFormula;

use App\Models\MdlEmisi;
use App\Models\Parameter;
use Carbon\Carbon;

class EmisiDebuPartikulat
{
    public function index($data, $id_parameter, $mdl)
    {
        $Vs = null;
        $Vstd = null;
        $vl = null;
        $st = null;
        $ks = null;
        $kb = null;
        $w1 = null;
        $w2 = null;
        $C = null;
        $C1 = null;
        $C2 = null;

        if (isset($data->ks)) {
            if (is_array($data->ks)) {
                $ks = array_sum($data->ks) / count($data->ks);
            } else {
                $ks = floatval($data->ks);
            }
        }

        if (isset($data->kb)) {
            if (is_array($data->kb)) {
                $kb = array_sum($data->kb) / count($data->kb);
            } else {
                $kb = floatval($data->kb);
            }
        }

        // Vstd (Nm3) = (Rerata Laju Alir TSP (Liter) x t) x (298/760) x (Pa/Ta) / 1000
        $Vstd = ($data->flow * $data->durasi_dry) * (298 / 760) * ($data->tekanan / (273 + $data->suhu)) / 1000;

        $C = ((floatval($data->w2) - floatval($data->w1)) * 10 ** 6) / floatval($Vstd);
        $C1 = floatval($C) / 1000;
        $w1 = $data->w1;
        $w2 = $data->w2;

        $mdlEmisi = $this->mdlEmisiForParameter($id_parameter);
        $C = $this->valueBelowMdl($C, $mdlEmisi ? $mdlEmisi->C : null);
        $C1 = $this->valueBelowMdl($C1, $mdlEmisi ? $mdlEmisi->C1 : null);
        $C3 = $C;
        $C4 = $C1;

        $C = $this->formatResult($C, 4);
        $C1 = $this->formatResult($C1, 4);
        $C3 = $this->formatResult($C3, 4);
        $C4 = $this->formatResult($C4, 4);
        $Vstd = number_format($Vstd, 4, '.', '');

        $satuan = 'ug/Nm3';
        $data = [
            'tanggal_terima' => $data->tanggal_terima,
            'suhu' => $data->suhu,
            'Va' => $data->volume_dry,
            'Vs' => $Vs,
            'Vstd' => $Vstd,
            'Pa' => $data->tekanan,
            'Pm' => $data->tekanan_dry,
            'Pv' => $data->nil_pv,
            't' => $data->durasi_dry,
            'durasi' => $data->durasi_dry,
            'flow' => $data->flow,
            'vl' => $vl,
            'st' => $st,
            'k_sample' => $ks,
            'k_blanko' => $kb,
            'w1' => $w1,
            'w2' => $w2,
            'C' => $C,
            'C1' => $C1,
            'C2' => $C2,
            'C3' => $C3,
            'C4' => $C4,
            'satuan' => $satuan,
            'created_at' => Carbon::now()->format('Y-m-d H:i:s'),
        ];

        return $data;
    }

    private function mdlEmisiForParameter($idParameter)
    {
        $parameter = Parameter::where('nama_lab', $idParameter)
            ->where('nama_kategori', 'Emisi')
            ->where('is_active', true)
            ->first();

        if (!$parameter) {
            return null;
        }

        return MdlEmisi::where('parameter_id', $parameter->id)
            ->where('is_active', true)
            ->latest()
            ->first();
    }

    private function valueBelowMdl($value, $mdlValue)
    {
        if ($value === null || $mdlValue === null || $mdlValue === '') {
            return $value;
        }
        if (!is_numeric($value) || !is_numeric($mdlValue)) {
            return $value;
        }
        if ((float) $value < (float) $mdlValue) {
            return '<' . $mdlValue;
        }

        return $value;
    }

    private function formatResult($value, int $decimals = 4)
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if (!is_numeric($value)) {
            return $value;
        }

        return number_format((float) $value, $decimals, '.', '');
    }
}