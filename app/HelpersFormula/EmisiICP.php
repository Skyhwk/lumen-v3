<?php

namespace App\HelpersFormula;

use App\Models\MdlEmisi;
use Carbon\Carbon;

class EmisiICP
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
        $C3 = null;
        $C4 = null;
        $C5 = null;
        $C6 = null;
        $C7 = null;
        $C8 = null;
        $C9 = null;
        $C10 = null;
        $C11 = null;

        if (is_array($data->ks)) {
            $ks = array_sum($data->ks) / count($data->ks);
        } else {
            $ks = floatval($data->ks);
        }
        if (is_array($data->kb)) {
            $kb = array_sum($data->kb) / count($data->kb);
        } else {
            $kb = floatval($data->kb);
        }

        // VStd (Nm3) = (Rerata Laju Alir TSP (Liter) * durasi) x (298/760) x (Pa/Ta) / 1000
        $vstdRaw = ((($data->flow * $data->durasi_dry) * (298 / 760) * ($data->tekanan / ($data->suhu + 273))) / 1000);

        // C (ug/Nm3) = (((Ct - Cb)*Vt*S/St)/Vstd)
        $C = floatval($vstdRaw) > 0
            ? (((floatval($ks) - floatval($kb)) * floatval($data->vs) * floatval($data->st)) / floatval($vstdRaw))
            : 0;
        $C1 = $C / 1000;

        switch ($data->parameter) {
            case 'As':
                $C2 = 24.45 * ($C1 / 74.92);
                break;
            case 'Cd':
                $C2 = 24.45 * ($C1 / 112.41);
                break;
            case 'Co':
                $C2 = 24.45 * ($C1 / 58.93);
                break;
            case 'Cr':
                $C2 = 24.45 * ($C1 / 51.996);
                break;
            case 'Cu':
                $C2 = 24.45 * ($C1 / 63.55);
                break;
            case 'Hg':
                $C2 = 24.45 * ($C1 / 200.59);
                break;
            case 'Mn':
                $C2 = 24.45 * ($C1 / 54.938);
                break;
            case 'Pb':
                $C2 = 24.45 * ($C1 / 207.2);
                break;
            case 'Sb':
                $C2 = 24.45 * ($C1 / 121.76);
                break;
            case 'Se':
                $C2 = 24.45 * ($C1 / 78.97);
                break;
            case 'Tl':
                $C2 = 24.45 * ($C1 / 204.38);
                break;
            case 'Zn':
                $C2 = 24.45 * ($C1 / 65.38);
                break;
            case 'Sn':
                $C2 = 24.45 * ($C1 / 118.71);
                break;
            case 'Al':
                $C2 = 24.45 * ($C1 / 26.98);
                break;
            case 'Ba':
                $C2 = 24.45 * ($C1 / 137.33);
                break;
            case 'Be':
                $C2 = 24.45 * ($C1 / 9.01);
                break;
            case 'Bi':
                $C2 = 24.45 * ($C1 / 208.98);
                break;
            default:
                $C2 = null;
                break;
        }

        $mdlEmisi = $this->mdlEmisiForParameter($id_parameter);
        $C = $this->valueBelowMdl($C, $mdlEmisi ? $mdlEmisi->C : null);
        $C1 = $this->valueBelowMdl($C1, $mdlEmisi ? $mdlEmisi->C1 : null);
        $C2 = $this->valueBelowMdl($C2, $mdlEmisi ? $mdlEmisi->C2 : null);

        $C3 = $C;
        $C4 = $C1;

        $Vstd = $this->formatResult($vstdRaw, 4);
        $C = $this->formatResult($C, 4);
        $C1 = $this->formatResult($C1, 4);
        $C2 = $C2 === null ? null : $this->formatResult($C2, 4);
        $C3 = $this->formatResult($C3, 4);
        $C4 = $this->formatResult($C4, 4);

        $vl = $data->vs;
        $st = $data->st;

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
            'C5' => $C5,
            'C6' => $C6,
            'C7' => $C7,
            'C8' => $C8,
            'C9' => $C9,
            'C10' => $C10,
            'created_at' => Carbon::now()->format('Y-m-d H:i:s'),
        ];

        return $data;
    }

    private function mdlEmisiForParameter($idParameter)
    {
        return MdlEmisi::where('parameter_id', $idParameter)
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