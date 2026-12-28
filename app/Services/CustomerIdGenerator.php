<?php

namespace App\Services;

/**
 * Generate kandidat id_pelanggan:
 * - 4 huruf + 2 angka atau 3 huruf + 3 angka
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
        // Rasio jumlah kombinasi 4+2 dan 3+3 adalah 685.464.000 : 351.520.000 = 39 : 20.
        $digitCount = random_int(1, 59) <= 39 ? 2 : 3;
        $letters = '';
        for ($i = 0; $i < 6 - $digitCount; $i++) {
            $letters .= self::LETTERS[random_int(0, 25)];
        }

        $limit = 10 ** $digitCount;
        $n = (random_int(0, $limit - 1) + max(0, $no) % $limit) % $limit;
        $digits = str_pad((string) $n, $digitCount, '0', STR_PAD_LEFT);

        return str_shuffle($letters . $digits);
    }
}
