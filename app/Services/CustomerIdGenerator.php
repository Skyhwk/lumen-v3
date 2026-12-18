<?php

namespace App\Services;

/**
 * Generate kandidat id_pelanggan:
 * - tepat 4 huruf + 2 angka (komposisi final selalu begitu)
 * - huruf random A–Z (tidak diambil dari nama pelanggan)
 * - urutan posisi diacak (digit bisa di depan/tengah/belakang)
 */
class CustomerIdGenerator
{
    private const LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /**
     * @param  string  $source  Diabaikan (disimpan agar signature pemanggil lama tetap valid)
     * @param  int  $no  Salt kecil untuk bedakan retry
     */
    public static function randomCode(string $source = '', int $no = 1): string
    {
        $letters = '';
        for ($i = 0; $i < 4; $i++) {
            $letters .= self::LETTERS[random_int(0, 25)];
        }

        // 2 digit random 00–99; $no hanya untuk bedakan retry (salt kecil)
        $n = (random_int(0, 99) + max(0, $no)) % 100;
        $digits = str_pad((string) $n, 2, '0', STR_PAD_LEFT);

        // Acak posisi: tetap 4 huruf + 2 angka
        return str_shuffle($letters . $digits);
    }
}
