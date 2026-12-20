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
        if ($regulasi === null) {
            return null;
        }

        $raw = trim((string) $regulasi);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^(\d+)/', $raw, $matches)) {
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

        if (count($list) === 1) {
            return $list[0];
        }

        if ($requestId && empty($list)) {
            return $requestRegulasi;
        }

        return null;
    }

    public static function masterValueForSample($orderDetail, $requestRegulasi, $parameter)
    {
        $regulasi = self::resolveSampleRegulasi($orderDetail, $requestRegulasi);
        $bakuMutu = self::findBakumutu($regulasi, $parameter);

        return self::availableValue($bakuMutu ? $bakuMutu->koreksi_o2 : null);
    }

    public static function resolveFaktor($request, $orderDetail, $parameter)
    {
        $master = self::masterValueForSample($orderDetail, $request->regulasi, $parameter);
        if ($master !== null) {
            return (float) $master;
        }

        return (float) $request->faktor_koreksi;
    }
}
