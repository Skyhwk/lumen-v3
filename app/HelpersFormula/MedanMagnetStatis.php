<?php

namespace App\HelpersFormula;

class MedanMagnetStatis
{
    public function index($data, $id_parameter, $mdl)
    {

        $magnet_3 = json_decode($data->data_lapangan['magnet_3']);
        $magnet_30 = json_decode($data->data_lapangan['magnet_30']);
        $magnet_100 = json_decode($data->data_lapangan['magnet_100']);
        
        $totmagnet_3 = count(array_keys($magnet_3));
        $totmagnet_30 = count(array_keys($magnet_30));
        $totmagnet_100 = count(array_keys($magnet_100));

        $frekuensi_3 = json_decode($data->data_lapangan['frekuensi_3']);
        $frekuensi_30 = json_decode($data->data_lapangan['frekuensi_30']);
        $frekuensi_100 = json_decode($data->data_lapangan['frekuensi_100']);
        
        $nilmagnet_3 = 0;
        $nilmagnet_30 = 0;
        $nilmagnet_100 = 0;

        foreach ($magnet_3 as $idx => $val) {
            foreach ($val as $k => $v) {
                $nilmagnet_3 += $v;
            }
        }
        foreach ($magnet_30 as $idx => $val) {
            foreach ($val as $k => $v) {
                $nilmagnet_30 += $v;
            }
        }
        foreach ($magnet_100 as $idx => $val) {
            foreach ($val as $k => $v) {
                $nilmagnet_100 += $v;
            }
        }

        // Menjumlahkan hasil
        $total_nilfrekuensi = $frekuensi_3 + $frekuensi_30 + $frekuensi_100;
        // Menghitung rata-rata
        $rata_rata_nilfrekuensi = number_format($total_nilfrekuensi / 3, 4, '.', '');

        $nilmagnet_3_ = $nilmagnet_3 / $totmagnet_3;
        $nilmagnet_30_ = $nilmagnet_30 / $totmagnet_30;
        $nilmagnet_100_ = $nilmagnet_100 / $totmagnet_100;

        // Rata-rata pembacaan alat (µT)
        $rataRataMagnet_raw = ($nilmagnet_3_ + $nilmagnet_30_ + $nilmagnet_100_) / 3;

        $frekuensi = null;

        // hasil24 = µT, hasil25 = mT, hasil26 = T
        $hasil24 = $this->formatOrMdl($rataRataMagnet_raw, $mdl, 4);
        $hasil25 = $this->formatOrMdl($rataRataMagnet_raw / 1000, $mdl, 4);
        $hasil26 = $this->formatOrMdl($rataRataMagnet_raw / 1000000, $mdl, 4);
        // if ($hasil26 !== '' && $hasil26[0] !== '<') {
        //     $hasil26 = rtrim(rtrim($hasil26, '0'), '.');
        // }

        $frekuensi = $rata_rata_nilfrekuensi;
        

        // $hasil = json_encode(["Magnet_3" => $nilmagnet_3_, "Magnet_30" => $nilmagnet_30_, "Magnet_100" =>$nilmagnet_100_]);
        return [
            'hasilWs' => [
                'hasil24' => $hasil24,
                'hasil25' => $hasil25,
                'hasil26' => $hasil26,
                'rata_frekuensi' => $frekuensi,
            ],
            'hasil24' => $hasil24,
            'hasil25' => $hasil25,
            'hasil26' => $hasil26,
            'frekuensi' => $frekuensi,
            'hasil_asli' => [
                'hasil24' => number_format($rataRataMagnet_raw, 4, '.', ''),
                'hasil25' => number_format($rataRataMagnet_raw / 1000, 4, '.', ''),
                'hasil26' => number_format($rataRataMagnet_raw / 1000000, 8, '.', ''),
                'rata_frekuensi' => number_format($rata_rata_nilfrekuensi, 4, '.', ''),
            ],
        ];
    }

    private function formatOrMdl($value, $mdl, int $decimals = 4)
    {
        if ($mdl !== null && $mdl !== '' && is_numeric($value) && is_numeric($mdl)) {
            if ((float) $value < (float) $mdl) {
                return '<' . $mdl;
            }
        }

        return number_format($value, $decimals, '.', '');
    }
}