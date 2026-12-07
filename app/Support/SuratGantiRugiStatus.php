<?php

namespace App\Support;

class SuratGantiRugiStatus
{
    public const DRAFT = 'draft';
    public const TODO = 'todo';
    public const TERBIT = 'terbit';
    public const MENUNGGU_KESANGGUPAN = 'menunggu_kesanggupan';
    public const KESANGGUPAN_DIISI = 'kesanggupan_diisi';
    public const DENDA_TERBIT = 'denda_terbit';
    public const VOID = 'void';

    public static function label(?string $status): string
    {
        $key = strtolower(trim((string) $status));
        if ($key === self::DRAFT) {
            return 'Draft';
        }
        if ($key === self::TODO) {
            return 'To-do';
        }
        if ($key === self::MENUNGGU_KESANGGUPAN) {
            return 'Menunggu kesanggupan';
        }
        if ($key === self::TERBIT || $key === self::KESANGGUPAN_DIISI) {
            return 'Terbit';
        }
        if ($key === self::DENDA_TERBIT) {
            return 'Denda terbit';
        }
        if ($key === self::VOID) {
            return 'Void';
        }

        return $key !== '' ? ucfirst($key) : '-';
    }

    /** Ringkasan alur untuk tab Semua: Draft, Menunggu kesanggupan, Rilis. */
    public static function workflowLabel(?string $status): string
    {
        $key = strtolower(trim((string) $status));
        if (in_array($key, [self::DRAFT, self::TODO], true)) {
            return 'Draft';
        }
        if ($key === self::MENUNGGU_KESANGGUPAN) {
            return 'Menunggu kesanggupan';
        }
        if (in_array($key, [self::TERBIT, self::KESANGGUPAN_DIISI, self::DENDA_TERBIT], true)) {
            return 'Rilis';
        }
        if ($key === self::VOID) {
            return 'Void';
        }

        return self::label($status);
    }
}