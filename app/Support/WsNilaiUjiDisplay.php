<?php

namespace App\Support;

/**
 * Nilai uji untuk datatable / API: baca ws udara (hasil*, f_koreksi_*) dengan fallback lingkungan.
 */
class WsNilaiUjiDisplay
{
    /**
     * @param  object  $item  Baris dengan ws_udara / ws_value_linkungan, id_parameter, satuan, dll.
     * @param  object  $getSatuan  HelperSatuan (method udara)
     * @param  callable  $getHasilUji  fn (int $index, $parameterId, string $raw): string
     */
    public static function forDatatableRow($item, $getSatuan, callable $getHasilUji): string
    {
        $satuan = $item->satuan ?? null;
        $index = $getSatuan->udara($satuan);

        $source = $item->ws_udara ?? $item->ws_value_linkungan ?? null;

        if (! $source && isset($item->id)) {
            $dataType = $item->data_type ?? null;
            if ($dataType === 'lingkungan' || ($item instanceof \App\Models\LingkunganHeader)) {
                $source = WsValueLookup::first([
                    'id_lingkungan_header' => $item->id,
                    'is_active' => true,
                ]);
            }
        }

        if (! $source && ! empty($item->no_sampel) && ! empty($item->id_lingkungan_header ?? null)) {
            $source = WsValueLookup::first([
                'id_lingkungan_header' => $item->id_lingkungan_header,
                'no_sampel' => $item->no_sampel,
                'is_active' => true,
            ]);
        }

        if (! $source) {
            return 'noWs';
        }

        $hasil = is_array($source) ? $source : $source->toArray();
        $raw = WsLingkunganUdaraColumnMap::extractNilaiUji($hasil, $index);
        if ($raw === null || $raw === '') {
            return '-';
        }

        return $getHasilUji($index ?: 1, $item->id_parameter ?? null, $raw);
    }

    /**
     * Gabung sumber udara + lingkungan (udara menang jika ada isi), lalu ambil nilai uji.
     *
     * @return string|null
     */
    public static function extractFromUdaraAndLingkungan(?array $hasilUdara, ?array $hasilLingkungan, ?int $index)
    {
        $preferUdara = collect($hasilUdara ?? [])
            ->contains(fn ($v) => $v !== null && $v !== '');

        $hasil = $preferUdara ? ($hasilUdara ?? []) : ($hasilLingkungan ?? []);
        if ($hasil === []) {
            $hasil = array_merge($hasilLingkungan ?? [], $hasilUdara ?? []);
        }
        if ($hasil === []) {
            return null;
        }

        return WsLingkunganUdaraColumnMap::extractNilaiUji($hasil, $index);
    }
}