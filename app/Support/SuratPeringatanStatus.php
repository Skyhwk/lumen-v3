<?php

namespace App\Support;

final class SuratPeringatanStatus
{
    public const TODO = 'todo';

    public const DRAFT = 'draft';

    public const MENUNGGU_VERIFIKASI = 'menunggu_verifikasi';

    public const MENUNGGU_PENGESAHAN = 'menunggu_pengesahan';

    /** Disahkan Manager, menunggu unduh TTD basah + unggah hasil. */
    public const KELENGKAPAN_DOKUMEN = 'kelengkapan_dokumen';

    public const ISSUED = 'issued';

    public const VOID = 'void';

    public const CANCELLED = 'cancelled';

  /** Legacy alias — jangan dipakai untuk record baru. */
    public const LEGACY_DRAFT_APPROVE = 'draft';

    /** @return list<string> */
    public static function activeStatuses(): array
    {
        return [
            self::TODO,
            self::DRAFT,
            self::MENUNGGU_VERIFIKASI,
            self::MENUNGGU_PENGESAHAN,
            self::KELENGKAPAN_DOKUMEN,
            self::ISSUED,
            self::VOID,
        ];
    }

    /** Tab Rekap All — seluruh status operasional termasuk void & yang dihapus (soft). */
    public static function rekapAllStatuses(): array
    {
        return [
            self::TODO,
            self::DRAFT,
            self::MENUNGGU_VERIFIKASI,
            self::MENUNGGU_PENGESAHAN,
            self::KELENGKAPAN_DOKUMEN,
            self::ISSUED,
            self::VOID,
            self::CANCELLED,
        ];
    }

    /** @return list<string> */
    public static function postPengesahanStatuses(): array
    {
        return [self::KELENGKAPAN_DOKUMEN, self::ISSUED];
    }

    public static function isPostPengesahan(?string $status): bool
    {
        return in_array((string) $status, self::postPengesahanStatuses(), true);
    }

    /** @return list<string> */
    public static function staffEditable(): array
    {
        return [self::TODO, self::DRAFT];
    }

    /** @return list<string> */
    public static function staffDeletable(): array
    {
        return [self::TODO, self::DRAFT];
    }

    public static function label(?string $status): string
    {
        $map = [
            self::TODO => 'To-do (dari investigasi)',
            self::DRAFT => 'Draf pembuatan',
            self::MENUNGGU_VERIFIKASI => 'Menunggu verifikasi SPV',
            self::MENUNGGU_PENGESAHAN => 'Menunggu pengesahan Manager',
            self::KELENGKAPAN_DOKUMEN => 'Kelengkapan dokumen',
            self::ISSUED => 'Terbit',
            self::VOID => 'Void',
            self::CANCELLED => 'Dihapus',
        ];

        return $map[$status] ?? (string) $status;
    }
}