<?php

namespace App\Support;

/**
 * Jenis sanksi ST/SP: boleh ganti rugi, lainnya, atau keduanya.
 * Disimpan di kolom string `jenis_sanksi` (contoh: "ganti_rugi,lainnya").
 */
final class DisiplinerSanksiJenis
{
    public const GANTI_RUGI = 'ganti_rugi';
    public const LAINNYA = 'lainnya';

    /**
     * @param  mixed  $raw  string, array, atau null
     * @return list<string>
     */
    public static function decode($raw): array
    {
        if (is_array($raw)) {
            $tokens = $raw;
        } else {
            $str = strtolower(trim((string) ($raw ?? '')));
            if ($str === '') {
                return [];
            }
            $tokens = preg_split('/[,|;]+/', $str) ?: [];
        }

        $flags = [];
        foreach ($tokens as $token) {
            $token = strtolower(trim((string) $token));
            if ($token === self::GANTI_RUGI || $token === self::LAINNYA) {
                $flags[$token] = true;
            }
        }

        $ordered = [];
        if (!empty($flags[self::GANTI_RUGI])) {
            $ordered[] = self::GANTI_RUGI;
        }
        if (!empty($flags[self::LAINNYA])) {
            $ordered[] = self::LAINNYA;
        }

        return $ordered;
    }

    public static function encode($raw): ?string
    {
        $list = self::decode($raw);

        return $list === [] ? null : implode(',', $list);
    }

    public static function hasGantiRugi($raw): bool
    {
        return in_array(self::GANTI_RUGI, self::decode($raw), true);
    }

    public static function hasLainnya($raw): bool
    {
        return in_array(self::LAINNYA, self::decode($raw), true);
    }

    /** Klausa SQL: kolom mengandung token (tunggal atau daftar koma). */
    public static function sqlColumnContains(string $column, string $token): string
    {
        $token = $token === self::LAINNYA ? self::LAINNYA : self::GANTI_RUGI;

        return "FIND_IN_SET('{$token}', REPLACE(LOWER(IFNULL({$column}, '')), ' ', ''))";
    }
}
