<?php

namespace App\HelpersFormula;

class SpektroNH3Bebas
{
    public function index($data, $id_parameter, $mdl)
    {
        // data mentah
        $temperatur = floatval($data->suhu_air);
        $ph = floatval($data->ph);
        $molekular = 17.03082;
        $atomic = 14.007;
        $constant = 0.0901821;
        $nh3n = floatval($data->hp) * floatval($data->fp);

        // data olah — bulatkan 5 desimal (tetap float, bukan string)
        $pka = round($constant + (2729.92 / (273.15 + $temperatur)), 5);
        $konversiNh3 = round($molekular / $atomic, 5);
        $pka_ph = round($pka - $ph, 5);
        $moleFraksi = round(1 / (1 + 10 ** $pka_ph), 5);

        // perhitungan terakhir masih pakai angka (float)
        $nilai_rumus = $konversiNh3 * $moleFraksi * $nh3n;

        // Hasil tampilan 4 desimal: potong ke bawah (setara Excel ROUNDDOWN), bukan number_format/ROUND naik
        $hasilBulat = $this->roundDown($nilai_rumus, 4);

        if (!is_null($mdl) && $nilai_rumus < $mdl) {
            $rumus = '<' . $mdl;
        } else {
            $rumus = sprintf('%.4f', $hasilBulat);
        }

        $detail = [
            'pka' => $pka,
            'konversiNh3' => $konversiNh3,
            'pka_ph' => $pka_ph,
            'moleFraksi' => $moleFraksi,
            'nh3Bebas' => $hasilBulat,
        ];

        return [
            'hasil' => $rumus,
            // Kolom ws_value_air.hasil_2 string — encode di sini; decode saat baca WS
            'hasil_2' => json_encode($detail),
            'rpd' => '',
            'recovery' => '',
        ];
    }

    /** Potong ke N desimal (ROUNDDOWN), bukan round half-up seperti number_format. */
    private function roundDown(float $value, int $decimals): float
    {
        $factor = 10 ** $decimals;

        return floor($value * $factor + 1e-12) / $factor;
    }
}