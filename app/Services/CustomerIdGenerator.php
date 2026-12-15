<?php

namespace App\Services;

/**
 * Generate kandidat id_pelanggan:
 * - tepat 4 huruf + 2 angka (komposisi final selalu begitu)
 * - urutan posisi diacak (digit bisa di depan/tengah/belakang)
 */
class CustomerIdGenerator
{
    public static function randomCode(string $source, int $no = 1): string
    {
        $str = preg_replace('/[^A-Z]/', '', strtoupper($source)) ?? '';
        if ($str === '') {
            $str = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        }
        // Nama pendek: ulangi sampai cukup 4 huruf
        while (strlen($str) < 4) {
            $str .= $str;
        }

        $letters = substr(str_shuffle($str), 0, 4);

        // 2 digit random 00–99; $no hanya untuk bedakan retry (salt kecil)
        $n = (random_int(0, 99) + max(0, $no)) % 100;
        $digits = str_pad((string) $n, 2, '0', STR_PAD_LEFT);

        // Acak posisi: tetap 4 huruf + 2 angka
        return str_shuffle($letters . $digits);
    }
}
