<?php

namespace App\Services;

use App\Support\CustomerIdBlockedWords;

/**
 * Cek id_pelanggan terhadap kata kasar (Indo/daerah/EN + singkatan).
 *
 * Mendukung:
 * - substitusi leet (4=A, 1=I/L, 0=O, 5=S, …)
 * - digit yang diselip di mana saja dalam 6 karakter (bukan cuma suffix)
 *
 * Mitigasi false positive dokumen resmi:
 * - default minimal 4 huruf
 * - 3 huruf hanya dari daftar severeShort
 * - exclude token ambigu (BANG, TAE, HELL, …)
 * - ASS diabaikan jika konteks PASS/CLASS/MASS/dll
 */
class CustomerIdProfanityGuard
{
    public const MAX_CODE_LENGTH = 6;

    /**
     * @var array<string, string[]>
     */
    private static $leetByLetter = [
        'A' => ['4', '@'],
        'B' => ['8'],
        'E' => ['3'],
        'G' => ['6', '9'],
        'I' => ['1'],
        'L' => ['1'],
        'O' => ['0'],
        'S' => ['5', '$'],
        'T' => ['7'],
        'Z' => ['2'],
    ];

    /**
     * 3 huruf yang memang berbahaya untuk dokumen resmi.
     *
     * @var string[]
     */
    private static $severeShort = [
        'ASS', 'SEX', 'GAY', 'FUK', 'CUM', 'KYS',
        'AJG', 'ASU', 'ASW', 'KTL', 'MMK', 'COK', 'CUK', 'EWE', 'BKP',
        'SHT', 'SLT', 'CNT', 'DCK', 'CCK', 'FCK', 'WTF', 'SOB',
        'FAG', 'HOE', 'TIT', 'NJR', 'JNX', 'PED',
    ];

    /**
     * Token yang terlalu ambigu / sering nyangkut kode polos.
     *
     * @var string[]
     */
    private static $excludeWords = [
        'BANG', 'HELL', 'CRAP', 'CRUD', 'BUTT', 'BOOTY', 'GOB', 'GBL',
        'TAE', 'TAEE', 'TLO', 'BAC', 'POS', 'SRP', 'DUMB', 'JERK', 'SCUM',
        'NAKED', 'ROFL', 'WTH', 'FML', 'ASF', 'SMH', 'SIMP',
        'NDAS', 'RAIM', 'OGAH', 'KERE', 'GTL', 'WDS', 'CPK',
        'TWT', 'WHR', 'PRN', 'SMN', 'JIZ', 'PUS', 'VAG',
        'JNC', 'LNT', 'NGT', 'NGH', 'BGO', 'BDH', 'BGL', 'ITL', 'MHO', 'MSM',
        'STN', 'TLK', 'TTK', 'TKT', 'PJU', 'PCN', 'PKI', 'KMK', 'BCT',
        'TLL', 'GBL', 'G8L',
    ];

    /**
     * Konteks polos yang mengandung "ASS" tapi bukan kata kasar.
     *
     * @var string[]
     */
    private static $assSafeContext = [
        'PASS', 'MASS', 'CLASS', 'GLASS', 'BASS', 'CASS', 'LASS',
        'TASS', 'HASS', 'SASS', 'NASS', 'RASS', 'GASS', 'KASS', 'DASS', 'WASS',
    ];

    /** @var string[]|null */
    private static $normalizedWords;

    public static function isUnsafe(string $code): bool
    {
        $code = strtoupper(preg_replace('/[^A-Z0-9]/', '', $code) ?? '');
        if ($code === '') {
            return false;
        }

        // Untuk kata pendek, buang digit sisipan tanpa mengubah digit menjadi huruf.
        $letters = preg_replace('/[0-9]/', '', $code);
        foreach (self::$severeShort as $word) {
            if (self::haystackHasWord($letters, $word)) {
                return true;
            }
        }

        // 1) Contiguous leet per-kata (bukan blanket skip)
        foreach (self::normalizedWords() as $word) {
            if (preg_match('/' . self::wordToLeetPattern($word) . '/', $code) !== 1) {
                continue;
            }
            if ($word === 'ASS' && self::hasAssSafeContext($letters)) {
                continue;
            }
            return true;
        }

        // 2) Digit diselip + decode leet
        foreach (self::decodedVariants($code) as $variant) {
            if (self::variantContainsBlock($variant)) {
                return true;
            }
        }

        return false;
    }

    public static function isRejected(string $code, callable $isTaken): bool
    {
        if (self::isUnsafe($code)) {
            return true;
        }

        return (bool) $isTaken($code);
    }

    /**
     * @return string[]
     */
    private static function decodedVariants(string $code): array
    {
        $chars = str_split($code);
        $digitIdx = [];
        foreach ($chars as $i => $ch) {
            if (ctype_digit($ch)) {
                $digitIdx[] = $i;
            }
        }

        $variants = [];
        $n = count($digitIdx);
        $maxMask = 1 << $n;

        for ($mask = 0; $mask < $maxMask; $mask++) {
            $skip = [];
            for ($b = 0; $b < $n; $b++) {
                if ($mask & (1 << $b)) {
                    $skip[$digitIdx[$b]] = true;
                }
            }

            $remaining = '';
            foreach ($chars as $i => $ch) {
                if (isset($skip[$i])) {
                    continue;
                }
                $remaining .= $ch;
            }

            if ($remaining === '') {
                continue;
            }

            foreach (self::expandLeet($remaining) as $expanded) {
                if ($expanded !== '') {
                    $variants[$expanded] = true;
                }
            }
        }

        return array_keys($variants);
    }

    /**
     * @return string[]
     */
    private static function expandLeet(string $s): array
    {
        $options = [];
        foreach (str_split($s) as $ch) {
            if (ctype_digit($ch)) {
                $letters = self::lettersForDigit($ch);
                $options[] = $letters === [] ? [''] : $letters;
            } else {
                $options[] = [$ch];
            }
        }

        $results = [''];
        foreach ($options as $opts) {
            $next = [];
            foreach ($results as $prefix) {
                foreach ($opts as $opt) {
                    $next[] = $prefix . $opt;
                }
            }
            $results = $next;
            if (count($results) > 256) {
                $results = array_slice($results, 0, 256);
            }
        }

        return array_values(array_unique($results));
    }

    private static function variantContainsBlock(string $variant): bool
    {
        // Decode path hanya kata ≥4: cegah false positive dari 3 huruf + leet digit.
        foreach (self::normalizedWords() as $word) {
            if (strlen($word) < 4) {
                continue;
            }
            if (!self::haystackHasWord($variant, $word)) {
                continue;
            }
            return true;
        }

        return false;
    }

    private static function haystackHasWord(string $haystack, string $word): bool
    {
        if (strpos($haystack, $word) === false) {
            return false;
        }

        if ($word === 'ASS' && self::hasAssSafeContext($haystack)) {
            return false;
        }

        return true;
    }

    private static function hasAssSafeContext(string $haystack): bool
    {
        foreach (self::$assSafeContext as $safe) {
            if (strpos($haystack, $safe) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return string[]
     */
    private static function normalizedWords(): array
    {
        if (self::$normalizedWords !== null) {
            return self::$normalizedWords;
        }

        $severe = array_fill_keys(self::$severeShort, true);
        $exclude = array_fill_keys(self::$excludeWords, true);
        $words = [];

        foreach (CustomerIdBlockedWords::all() as $word) {
            $word = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string) $word) ?? '');
            if ($word === '' || strlen($word) > self::MAX_CODE_LENGTH) {
                continue;
            }
            if (isset($exclude[$word])) {
                continue;
            }
            $len = strlen($word);
            if ($len < 3) {
                continue;
            }
            if ($len === 3 && !isset($severe[$word])) {
                continue;
            }
            $words[$word] = true;
        }

        // Pastikan severe short ikut meski tidak ada di list sumber
        foreach (self::$severeShort as $word) {
            if (!isset($exclude[$word])) {
                $words[$word] = true;
            }
        }

        self::$normalizedWords = array_keys($words);

        return self::$normalizedWords;
    }

    private static function wordToLeetPattern(string $word): string
    {
        $parts = [];
        $len = strlen($word);
        for ($i = 0; $i < $len; $i++) {
            $ch = $word[$i];
            if (ctype_digit($ch)) {
                $letters = self::lettersForDigit($ch);
                $class = preg_quote($ch, '/');
                foreach ($letters as $letter) {
                    $class .= preg_quote($letter, '/');
                }
                $parts[] = '[' . $class . ']';
                continue;
            }

            $alts = self::$leetByLetter[$ch] ?? [];
            $class = preg_quote($ch, '/');
            foreach ($alts as $alt) {
                $class .= preg_quote($alt, '/');
            }
            $parts[] = '[' . $class . ']';
        }

        return implode('', $parts);
    }

    /**
     * @return string[]
     */
    private static function lettersForDigit(string $digit): array
    {
        $out = [];
        foreach (self::$leetByLetter as $letter => $alts) {
            if (in_array($digit, $alts, true)) {
                $out[] = $letter;
            }
        }

        return $out;
    }
}
