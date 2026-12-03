<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * Tanggal kalender (kolom DATE) tanpa geser timezone UTC ±1 hari.
 * Prefer nilai mentah DB (Y-m-d); jangan format Carbon cast tanpa TZ Jakarta.
 */
final class DisiplinerCalendarDate
{
    public static function ymdFromModel(?Model $model, string $column): ?string
    {
        if ($model === null) {
            return null;
        }

        $raw = $model->getRawOriginal($column);
        if ($raw === null || $raw === '') {
            $raw = $model->getAttribute($column);
        }

        return self::ymdFromValue($raw);
    }

    public static function ymdFromValue($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value->copy()->timezone('Asia/Jakarta')->format('Y-m-d');
        }

        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $str)) {
            return $str;
        }

        try {
            return Carbon::parse($str)->timezone('Asia/Jakarta')->format('Y-m-d');
        } catch (\Throwable $e) {
            if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $str, $m)) {
                return $m[1];
            }

            return null;
        }
    }

    public static function startOfDayJakarta(?string $ymd): ?Carbon
    {
        $normalized = self::ymdFromValue($ymd);
        if ($normalized === null) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d', $normalized, 'Asia/Jakarta')->startOfDay();
    }
}