<?php

namespace App\Helpers;

use App\Models\TemplateSatuan;
use App\Support\WsLingkunganUdaraColumnMap;

class WsNilaiUjiResolver
{
    public static function satuanIndexMap(): array
    {
        return TemplateSatuan::where('kategori', 'udara')
            ->where('is_active', true)
            ->pluck('column_number', 'satuan')
            ->all();
    }

    public static function buildMdlLimitMap(iterable $mdlRows): array
    {
        $map = [];
        foreach ($mdlRows as $row) {
            for ($i = 1; $i <= config('column_ws.ws_value_udara.max'); $i++) {
                $column = WsLingkunganUdaraColumnMap::udaraHasilKey($i);
                if ($row->$column !== null && $row->$column !== '') {
                    $map[$row->parameter_id][$i] = (float) $row->$column;
                }
            }
        }

        return $map;
    }

    public static function resolve($item, array $satuanMap, array $mdlLimitMap): string
    {
        $source = $item->ws_udara ?? null;
        if (! $source && isset($item->id, $item->no_sampel) && ($item instanceof \App\Models\LingkunganHeader || $item->getTable() === 'lingkungan_header')) {
            $source = \App\Support\WsValueLookup::first([
                'id_lingkungan_header' => $item->id,
                'no_sampel' => $item->no_sampel,
                'is_active' => true,
            ]);
        }
        if (! $source) {
            $source = $item->ws_value_linkungan ?? null;
        }
        if (!$source) {
            return 'noWs';
        }

        $hasil = is_array($source) ? $source : $source->toArray();
        $satuan = $item->satuan ?? null;
        $index = ($satuan !== null && isset($satuanMap[$satuan])) ? (int) $satuanMap[$satuan] : null;
        $raw = WsLingkunganUdaraColumnMap::extractNilaiUji($hasil, $index);

        if ($raw === null || $raw === '') {
            return '-';
        }

        return self::applyMdlLimit($index, $item->id_parameter, $raw, $mdlLimitMap);
    }

    private static function applyMdlLimit(?int $index, $parameterId, string $hasilUji, array $mdlLimitMap): string
    {
        if (!$hasilUji || $hasilUji === '-' || strpos($hasilUji, '<') !== false || !$parameterId) {
            return $hasilUji;
        }

        $colIndex = $index ?: 1;
        $limit = $mdlLimitMap[$parameterId][$colIndex] ?? null;
        if ($limit !== null && $limit > (float) $hasilUji) {
            return '<' . $limit;
        }

        return $hasilUji;
    }
}