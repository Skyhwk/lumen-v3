<?php

namespace App\Support;

/**
 * Perihal = satu teks biasa di DB; dasar penerbitan = JSON array di DB.
 * Mendukung legacy perihal: JSON array atau HTML (diambil baris pertama).
 */
class SuratPeringatanListField
{
    /** @return list<string> */
    public static function decode($value): array
    {
        if (is_array($value)) {
            return self::filterItems($value);
        }

        $text = trim((string) $value);
        if ($text === '') {
            return [];
        }

        if ($text[0] === '[') {
            $decoded = json_decode($text, true);
            if (is_array($decoded)) {
                return self::filterItems($decoded);
            }
        }

        if (str_contains($text, '<')) {
            $fromList = self::extractHtmlListItems($text);
            if ($fromList !== []) {
                return $fromList;
            }

            $plain = trim(strip_tags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if ($plain === '') {
                return [];
            }

            $lines = preg_split('/\r\n|\r|\n/', $plain);
            $items = array_values(array_filter(array_map('trim', $lines ?: [])));

            return $items !== [] ? $items : [$plain];
        }

        return [$text];
    }

    public static function encode($input): string
    {
        $items = self::decode($input);

        return $items === [] ? '' : json_encode($items, JSON_UNESCAPED_UNICODE);
    }

    public static function display($value, string $separator = ' · '): string
    {
        $items = self::decode($value);

        return $items === [] ? '' : implode($separator, $items);
    }

    /** Simpan perihal dari request (string tunggal, max 255). */
    public static function encodePerihal($input): string
    {
        if (is_array($input)) {
            $items = self::filterItems($input);

            return mb_substr($items[0] ?? '', 0, 255);
        }

        $text = trim((string) $input);
        if ($text === '') {
            return '';
        }

        if ($text[0] === '[') {
            $items = self::decode($text);

            return mb_substr($items[0] ?? '', 0, 255);
        }

        return mb_substr($text, 0, 255);
    }

    /** Satu nilai perihal untuk tampilan / PDF. */
    public static function displayPerihal($value): string
    {
        $items = self::decode($value);

        return $items[0] ?? '';
    }

    /** @param array<mixed> $items */
    private static function filterItems(array $items): array
    {
        return array_values(array_filter(array_map(
            static function ($v) {
                $line = trim((string) $v);

                return $line !== '' ? (string) preg_replace('/^-\s*/', '', $line) : '';
            },
            $items
        ), static fn ($v) => $v !== ''));
    }

    /** @return list<string> */
    private static function extractHtmlListItems(string $html): array
    {
        if (!preg_match_all('/<li[^>]*>(.*?)<\/li>/is', $html, $matches) || empty($matches[1])) {
            if (!preg_match_all('/<p[^>]*>(.*?)<\/p>/is', $html, $pMatches) || empty($pMatches[1])) {
                return [];
            }
            $matches[1] = $pMatches[1];
        }

        $items = [];
        foreach ($matches[1] as $chunk) {
            $line = trim(html_entity_decode(strip_tags($chunk), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $line = preg_replace('/^-\s*/', '', $line);
            if ($line !== '') {
                $items[] = $line;
            }
        }

        return $items;
    }
}