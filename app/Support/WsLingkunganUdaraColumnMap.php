<?php

namespace App\Support;

/**
 * Pemetaan kolom ws_value_lingkungan → ws_value_udara (tabel utama).
 */
class WsLingkunganUdaraColumnMap
{
    public const RELATION_MAP = [
        'lingkungan_header_id' => 'id_lingkungan_header',
        'dustfall_header_id' => 'id_dustfall_header',
        'debu_personal_header_id' => 'id_debu_personal_header',
        'tekanan_u' => 'tekanan_udara',
    ];

    public static function lingkunganColumnToUdara(string $column): ?string
    {
        if (isset(self::RELATION_MAP[$column])) {
            return self::RELATION_MAP[$column];
        }

        if ($column === 'C') {
            return 'hasil1';
        }
        if (preg_match('/^C(\d+)$/', $column, $m)) {
            return 'hasil' . ((int) $m[1] + 1);
        }

        if ($column === 'f_koreksi_c') {
            return 'f_koreksi_1';
        }
        if (preg_match('/^f_koreksi_c(\d+)$/', $column, $m)) {
            return 'f_koreksi_' . ((int) $m[1] + 1);
        }

        return null;
    }

    public static function udaraColumnToLingkungan(string $column): ?string
    {
        foreach (self::RELATION_MAP as $ling => $udara) {
            if ($udara === $column) {
                return $ling;
            }
        }

        if (preg_match('/^hasil(\d+)$/', $column, $m)) {
            $n = (int) $m[1];
            return $n === 1 ? 'C' : 'C' . ($n - 1);
        }

        if (preg_match('/^f_koreksi_(\d+)$/', $column, $m)) {
            $n = (int) $m[1];
            return $n === 1 ? 'f_koreksi_c' : 'f_koreksi_c' . ($n - 1);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function mapLingkunganRowToUdara(array $row): array
    {
        $out = [];
        foreach ($row as $key => $value) {
            $udaraKey = self::lingkunganColumnToUdara($key) ?? $key;
            if (!array_key_exists($udaraKey, $out) || ($out[$udaraKey] === null && $value !== null)) {
                $out[$udaraKey] = $value;
            }
        }

        return $out;
    }

    /**
     * Key pencarian untuk updateOrCreate di ws_value_udara.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function searchKeysFromRow(array $row): array
    {
        $mapped = self::mapLingkunganRowToUdara($row);
        $keys = [
            'no_sampel',
            'id_lingkungan_header',
            'id_dustfall_header',
            'id_debu_personal_header',
            'id_subkontrak',
        ];
        $search = [];
        foreach ($keys as $key) {
            if (isset($mapped[$key]) && $mapped[$key] !== null && $mapped[$key] !== '') {
                $search[$key] = $mapped[$key];
            }
        }

        return $search;
    }

    /**
     * @param  array<string, mixed>  $lingkunganPayload
     * @param  array<string, mixed>  $udaraPayload
     * @return array<string, mixed>
     */
    public static function mergeLingkunganAndUdaraPayload(array $lingkunganPayload, array $udaraPayload): array
    {
        $mapped = self::mapLingkunganRowToUdara($lingkunganPayload);

        foreach ($udaraPayload as $key => $value) {
            if ($value !== null || !array_key_exists($key, $mapped)) {
                $mapped[$key] = $value;
            }
        }

        return $mapped;
    }

    public static function applyLingkunganAttributesToModel($model): void
    {
        $attributes = $model->getAttributes();
        foreach ($attributes as $key => $value) {
            $udaraKey = self::lingkunganColumnToUdara($key);
            if ($udaraKey === null || $udaraKey === $key) {
                continue;
            }
            if ($value !== null && ($model->getAttribute($udaraKey) === null || $model->getAttribute($udaraKey) === '')) {
                $model->setAttribute($udaraKey, $value);
            }
            unset($model->{$key});
        }
    }

    /**
     * @return array<string, mixed>
     */
    /** Kolom hasil udara (1-based), dari indeks loop lama lingkungan (0 = C, 1 = C1, …). */
    public static function udaraHasilKeyForLingkunganLoopIndex(int $lingkunganIndex): string
    {
        return 'hasil' . ($lingkunganIndex + 1);
    }

    /** Kolom koreksi udara (1-based), dari indeks loop lama lingkungan. */
    public static function udaraKoreksiKeyForLingkunganLoopIndex(int $lingkunganIndex): string
    {
        return 'f_koreksi_' . ($lingkunganIndex + 1);
    }

    public static function udaraHasilKey(int $udaraIndex): string
    {
        return 'hasil' . $udaraIndex;
    }

    public static function udaraKoreksiKey(int $udaraIndex): string
    {
        return 'f_koreksi_' . $udaraIndex;
    }

    /**
     * Ambil nilai uji dari baris WS: kolom udara (hasil*, f_koreksi_*) dulu, lalu fallback lingkungan (C, f_koreksi_c*).
     *
     * @param  array<string, mixed>  $hasil
     */
    public static function extractNilaiUji(array $hasil, ?int $index = null): ?string
    {
        $has = static function (string $key) use ($hasil): bool {
            return isset($hasil[$key]) && $hasil[$key] !== null && $hasil[$key] !== '';
        };

        if ($index === null) {
            $minUdara = (int) config('column_ws.ws_value_udara.min', 1);
            $maxUdara = (int) config('column_ws.ws_value_udara.max', 22);

            for ($i = $minUdara; $i <= $maxUdara; $i++) {
                $k = self::udaraKoreksiKey($i);
                if ($has($k)) {
                    return (string) $hasil[$k];
                }
            }

            for ($i = $minUdara; $i <= $maxUdara; $i++) {
                $k = self::udaraHasilKey($i);
                if ($has($k)) {
                    return (string) $hasil[$k];
                }
            }

            if ($has('f_koreksi_c')) {
                return (string) $hasil['f_koreksi_c'];
            }

            $minLing = (int) config('column_ws.ws_value_lingkungan.min', 0);
            $maxLing = (int) config('column_ws.ws_value_lingkungan.max', 18);
            for ($i = $minLing; $i <= $maxLing; $i++) {
                $key = $i === 0 ? 'f_koreksi_c' : "f_koreksi_c{$i}";
                if ($has($key)) {
                    return (string) $hasil[$key];
                }
            }

            if ($has('C')) {
                return (string) $hasil['C'];
            }

            for ($i = $minLing; $i <= $maxLing; $i++) {
                if ($i === 0) {
                    continue;
                }
                $key = "C{$i}";
                if ($has($key)) {
                    return (string) $hasil[$key];
                }
            }

            return null;
        }

        $keysToTry = [
            self::udaraKoreksiKey($index),
            self::udaraHasilKey($index),
            $index === 1 ? 'f_koreksi_c' : "f_koreksi_c{$index}",
            $index === 1 ? 'C' : "C{$index}",
        ];

        if ($index === 17) {
            $fallbackKeys = [self::udaraKoreksiKey(2), self::udaraHasilKey(2), 'f_koreksi_c2', 'C2'];
        } elseif ($index === 15) {
            $fallbackKeys = [self::udaraKoreksiKey(3), self::udaraHasilKey(3), 'f_koreksi_c3', 'C3'];
        } elseif ($index === 16) {
            $fallbackKeys = [self::udaraKoreksiKey(1), self::udaraHasilKey(1), 'f_koreksi_c1', 'C1'];
        } else {
            $fallbackKeys = [self::udaraKoreksiKey(1), self::udaraHasilKey(1), 'f_koreksi_c1', 'C1'];
        }

        foreach (array_merge($keysToTry, $fallbackKeys) as $key) {
            if ($has($key)) {
                return (string) $hasil[$key];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function normalizeRowForUdaraTable(array $row): array
    {
        return self::mapLingkunganRowToUdara($row);
    }

    public static function udaraModelToLingkunganShape($model): array
    {
        $arr = $model instanceof \Illuminate\Database\Eloquent\Model ? $model->toArray() : (array) $model;
        $out = $arr;

        foreach (self::RELATION_MAP as $ling => $udara) {
            if (array_key_exists($udara, $arr)) {
                $out[$ling] = $arr[$udara];
            }
        }

        for ($i = 1; $i <= 19; $i++) {
            $hasilKey = 'hasil' . $i;
            if (!array_key_exists($hasilKey, $arr)) {
                continue;
            }
            $lingKey = $i === 1 ? 'C' : 'C' . ($i - 1);
            $out[$lingKey] = $arr[$hasilKey];
        }

        for ($i = 1; $i <= 19; $i++) {
            $fkKey = 'f_koreksi_' . $i;
            if (!array_key_exists($fkKey, $arr)) {
                continue;
            }
            $lingKey = $i === 1 ? 'f_koreksi_c' : 'f_koreksi_c' . ($i - 1);
            $out[$lingKey] = $arr[$fkKey];
        }

        return $out;
    }
}