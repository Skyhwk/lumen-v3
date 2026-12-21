<?php

namespace App\Helpers;

use App\Models\MasterBakumutu;

class KoreksiO2Master
{
    public static function availableValue($raw)
    {
        if ($raw === null) {
            return null;
        }

        if (is_string($raw)) {
            $raw = trim($raw);
            if ($raw === '') {
                return null;
            }
        }

        if (!is_numeric($raw)) {
            return null;
        }

        return $raw;
    }

    public static function idRegulasi($regulasi)
    {
        if (!is_scalar($regulasi)) {
            return null;
        }

        $raw = trim((string) $regulasi);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^(\d+)(?:\s*-|$)/', $raw, $matches)) {
            return $matches[1];
        }

        return null;
    }

    public static function regulasiList($raw)
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        if (is_array($raw)) {
            $items = [];
            foreach ($raw as $item) {
                if ($item === null || $item === '') {
                    continue;
                }
                $items[] = $item;
            }
            return $items;
        }

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                if (is_array($decoded)) {
                    return self::regulasiList($decoded);
                }
                if (is_string($decoded) && trim($decoded) !== '') {
                    return [trim($decoded)];
                }
            }

            $trimmed = trim($raw);
            return $trimmed === '' ? [] : [$trimmed];
        }

        return [];
    }

    public static function findBakumutu($regulasi, $parameter)
    {
        $idRegulasi = self::idRegulasi($regulasi);
        if (!$idRegulasi || $parameter === null || trim((string) $parameter) === '') {
            return null;
        }

        return MasterBakumutu::where('id_regulasi', $idRegulasi)
            ->where('parameter', $parameter)
            ->where('is_active', 1)
            ->first();
    }

    public static function resolveSampleRegulasi($orderDetail, $requestRegulasi)
    {
        $list = $orderDetail ? self::regulasiList($orderDetail->regulasi) : [];
        $requestId = self::idRegulasi($requestRegulasi);

        if ($requestId) {
            foreach ($list as $item) {
                if (self::idRegulasi($item) === $requestId) {
                    return $item;
                }
            }
        }

        if (($requestRegulasi === null || $requestRegulasi === '') && count($list) === 1) {
            return $list[0];
        }

        return null;
    }

    public static function attachToRows(array $rows, $orderDetail, $requestRegulasi)
    {
        $list = self::regulasiList($orderDetail->regulasi ?? null);
        $selected = self::resolveSampleRegulasi($orderDetail, $requestRegulasi);
        $ids = array_filter(array_map([self::class, 'idRegulasi'], $list));
        $values = [];
        if ($rows && $ids) {
            $masters = MasterBakumutu::whereIn('id_regulasi', $ids)
                ->whereIn('parameter', array_unique(array_column($rows, 'parameter')))
                ->where('is_active', 1)
                ->get(['id_regulasi', 'parameter', 'koreksi_o2']);
            foreach ($masters as $master) {
                $values[$master->id_regulasi][$master->parameter] = self::availableValue($master->koreksi_o2);
            }
        }

        foreach ($rows as &$row) {
            $parameter = $row['parameter'] ?? null;
            $row['regulasi'] = $selected;
            $row['koreksi_o2'] = $values[self::idRegulasi($selected)][$parameter] ?? null;
            if (!$selected && count($list) > 1) {
                foreach ($list as $item) {
                    $row['pilihan_koreksi_o2'][] = [
                        'regulasi' => $item,
                        'koreksi_o2' => $values[self::idRegulasi($item)][$parameter] ?? null,
                    ];
                }
            }
        }
        unset($row);

        return $rows;
    }

    public static function masterValueForSample($orderDetail, $requestRegulasi, $parameter)
    {
        $regulasi = self::resolveSampleRegulasi($orderDetail, $requestRegulasi);
        $bakuMutu = self::findBakumutu($regulasi, $parameter);

        return self::availableValue($bakuMutu ? $bakuMutu->koreksi_o2 : null);
    }

    public static function resolveFaktor($request, $orderDetail, $parameter)
    {
        $regulasi = self::resolveSampleRegulasi($orderDetail, $request->regulasi);
        $hasRegulasi = self::regulasiList($orderDetail->regulasi ?? null) || $request->filled('regulasi');
        if ($hasRegulasi && !self::idRegulasi($regulasi)) {
            throw new \DomainException('Regulasi tidak sesuai dengan sampel. Muat ulang evaluasi.', 409);
        }
        if (!is_string($parameter) || trim($parameter) === '') {
            throw new \DomainException('Parameter koreksi tidak valid.', 422);
        }

        $master = self::masterValueForSample($orderDetail, $regulasi, $parameter);
        // FormData mengirim nilai master kosong sebagai string kosong.
        if ($request->exists('master_koreksi_o2')) {
            $initial = self::availableValue($request->master_koreksi_o2);
            if (($initial === null) !== ($master === null) || (float) $initial !== (float) $master) {
                throw new \DomainException('Koreksi O2 pada Baku Mutu berubah. Buka kembali modal untuk memeriksa nilai terbaru.', 409);
            }
        }

        if ($master !== null) {
            return (float) $master;
        }

        $manual = self::availableValue($request->faktor_koreksi);
        if ($manual === null || !is_finite((float) $manual) || $manual < 0 || $manual > 100) {
            throw new \DomainException('Koreksi O2 harus berupa angka antara 0 dan 100.', 422);
        }

        return (float) $manual;
    }
}
