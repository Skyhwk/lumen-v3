<?php

namespace App\Services\Hr;

final class HrTableMode
{
    public static function usesLegacyHrTables(): bool
    {
        return false;
    }

    public static function freezeLegacyHrWrites(): bool
    {
        return true;
    }

    public static function dualWriteLegacy(): bool
    {
        return false;
    }

    public static function portalReadsHrTables(): bool
    {
        return true;
    }

    public static function usesNativeRequestIds(): bool
    {
        return true;
    }
}
