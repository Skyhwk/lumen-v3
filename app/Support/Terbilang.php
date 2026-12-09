<?php

namespace App\Support;

class Terbilang
{
    public static function rupiah($amount): string
    {
        $n = (int) round((float) $amount);
        if ($n < 0) {
            return 'Minus ' . self::rupiah(abs($n));
        }
        if ($n === 0) {
            return 'Nol Rupiah';
        }

        return trim(ucwords(self::words($n))) . ' Rupiah';
    }

    public static function formatRp($amount): string
    {
        return 'Rp' . number_format((float) $amount, 0, ',', '.') . ',-';
    }

    public static function words(int $number): string
    {
        $words = [
            '', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam',
            'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas',
        ];

        if ($number < 12) {
            return $words[$number];
        }
        if ($number < 20) {
            return trim(self::words($number - 10) . ' belas');
        }
        if ($number < 100) {
            return trim(self::words(intdiv($number, 10)) . ' puluh ' . self::words($number % 10));
        }
        if ($number < 200) {
            return trim('seratus ' . self::words($number - 100));
        }
        if ($number < 1000) {
            return trim(self::words(intdiv($number, 100)) . ' ratus ' . self::words($number % 100));
        }
        if ($number < 2000) {
            return trim('seribu ' . self::words($number - 1000));
        }
        if ($number < 1000000) {
            return trim(self::words(intdiv($number, 1000)) . ' ribu ' . self::words($number % 1000));
        }
        if ($number < 1000000000) {
            return trim(self::words(intdiv($number, 1000000)) . ' juta ' . self::words($number % 1000000));
        }
        if ($number < 1000000000000) {
            return trim(self::words(intdiv($number, 1000000000)) . ' miliar ' . self::words($number % 1000000000));
        }

        return trim(self::words(intdiv($number, 1000000000000)) . ' triliun ' . self::words($number % 1000000000000));
    }
}