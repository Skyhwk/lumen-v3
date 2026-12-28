<?php

namespace App\Helpers;

use App\Models\TemplateSatuan;

class HelperSatuan
{

    public static function udara($satuan)
    {
        $templateSatuan = TemplateSatuan::where('kategori', 'udara')->where('satuan', $satuan)->where('is_active', true)->first();
        if ($templateSatuan) {
            return $templateSatuan->column_number;
        } else {
            return null;
        }
    }

    public static function getSatuanUdaraMap()
    {
        $templateSatuan = TemplateSatuan::where('kategori', 'udara')->where('is_active', true)->get();
        $map = [];
        foreach ($templateSatuan as $item) {
            if ($item->column_number) {
                $map[$item->column_number] = $item->satuan;
            }
        }
        return $map;
    }

        // $satuanIndexMap = [
        //     '/cm2' => 19,
        //     'kali/jam' => 18,
        //     "µg/m³" => 16,
        //     "µg/m3" => 16,
        //     "μg/m3" => 16,
        //     "mg/m³" => 17,
        //     "mg/m³" => 17, --
        //     "mg/m3" => 17,
        //     "BDS" => 15,
        //     "CFU/M²" => 14,
        //     "CFU/M2" => 14,
        //     "CFU/25cm²" => 13,
        //     "CFU/25cm2" => 13,
        //     "°C" => 12,
        //     "CFU/100 cm²" => 11,
        //     "CFU/100 cm2" => 11,
        //     "CFU/m²" => 10,
        //     "CFU/m2" => 10,
        //     "CFU/m³" => 9,
        //     "CFU/m3" => 9,
        //     "CFU/mᶟ" => 9,
        //     "m/s" => 8,
        //     "m/detik" => 8,
        //     "f/cc" => 7,
        //     "Ton/Km²/Bulan" => 6,
        //     "Ton/km²/Bulan" => 6,
        //     "Ton/km2/Bulan" => 6,
        //     "%" => 5,
        //     "ppb" => 4,
        //     "ppm" => 3,
        //     "mg/nm³" => 2,
        //     "mg/nm3" => 2,
        //     "μg/Nm³" => 1,
        //     "μg/Nm3" => 1,
        //     "µg/Nm³" => 1
        // ];

        // return $satuanIndexMap[$satuan] ?? null;
    public static function emisi($satuan)
    {
        $templateSatuan = TemplateSatuan::where('kategori', 'emisi')->where('satuan', $satuan)->where('is_active', true)->first();
        if ($templateSatuan) {
            return $templateSatuan->column_number == 0 ? "" : $templateSatuan->column_number;
        } else {
            return null;
        }

        // $satuanIndexMap = [
        //     "μg/Nm³" => "",
        //     "μg/Nm3" => "",

        //     "mg/nm³" => 1,
        //     "mg/nm3" => 1,
        //     "mg/Mm³" => 1,
        //     "mg/Nm3" => 1,
        //     "mg/Nm³" => 1,
        //     "mg/Nm³" => 1,

        //     "ppm"    => 2,
        //     "PPM" => 2,

        //     "ug/m3" => 3,
        //     "ug/m³" => 3,

        //     "mg/m3"  => 4,
        //     "mg/m³"  => 4,
        //     "mg/m³"  => 4,

        //     "%"      => 5,
        //     "°C"     => 6,
        //     "g/gmol" => 7,
        //     "m3/s"   => 8,
        //     "m/s"    => 9,
        //     "kg/tahun" => 10,
        // ];

        // return $satuanIndexMap[$satuan] ?? null;
    }

    public static function udaraColumns()
    {
        $rows = TemplateSatuan::where('kategori', 'udara')
            ->where('is_active', true)
            ->orderBy('column_number')
            ->orderBy('id')
            ->get(['column_number', 'satuan']);

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row->column_number][] = $row->satuan;
        }

        ksort($grouped);

        $columns = [];
        foreach ($grouped as $i => $units) {
            if ($i === 0) {
                continue;
            }

            $columns[] = [
                'name' => 'hasil' . $i,
                'unit' => self::displayUnit($units),
            ];
        }

        return $columns;
    }

    public static function emisiColumns()
    {
        $rows = TemplateSatuan::where('kategori', 'emisi')
            ->where('is_active', true)
            ->orderBy('column_number')
            ->orderBy('id')
            ->get(['column_number', 'satuan']);

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row->column_number][] = $row->satuan;
        }

        ksort($grouped);

        $columns = [];
        foreach ($grouped as $i => $units) {
            $columns[] = [
                'name' => $i === 0 ? 'C' : 'C' . $i,
                'unit' => self::displayUnit($units),
            ];
        }

        return $columns;
    }

    private static function displayUnit(array $units)
    {
        $selected = $units[0];
        $best = -1;

        foreach ($units as $unit) {
            $score = 0;
            if (preg_match('/[³μµ°]/u', $unit)) {
                $score += 2;
            }
            if (str_contains($unit, 'Nm')) {
                $score += 1;
            }
            if ($score > $best) {
                $best = $score;
                $selected = $unit;
            }
        }

        return $selected;
    }

    /**
     * Mapping medan magnet: hasil24 = µT, hasil25 = mT, hasil26 = T.
     */
    public static function medanMagnetColumnIndexBySatuan(?string $satuan): ?int
    {
        if ($satuan === null || $satuan === '') {
            return null;
        }

        $fromTemplate = self::udara($satuan);
        if ($fromTemplate !== null && $fromTemplate !== '') {
            return (int) $fromTemplate;
        }

        $norm = mb_strtolower(str_replace(['μ', 'µ', ' '], ['u', 'u', ''], trim($satuan)));

        $fallback = [
            'ut' => 24,
            'mt' => 25,
            't' => 26,
            'tesla' => 26,
        ];

        return $fallback[$norm] ?? null;
    }

    public static function resolveWsHasilBySatuan($ws, ?string $satuan): ?string
    {
        if (!$ws) {
            return null;
        }

        $index = self::medanMagnetColumnIndexBySatuan($satuan);
        if ($index !== null) {
            $key = 'hasil' . $index;
            $value = $ws->{$key} ?? null;
            if ($value !== null && $value !== '') {
                return (string) $value;
            }
        }

        foreach (['hasil25', 'hasil24', 'hasil26'] as $key) {
            $value = $ws->{$key} ?? null;
            if ($value !== null && $value !== '') {
                return (string) $value;
            }
        }

        return null;
    }
}
