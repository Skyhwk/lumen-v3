<?php

namespace App\Services\Greatday;

use App\Models\Gd\GdUser;
use App\Models\Gd\GdUserToken;
use Carbon\Carbon;

class GreatdayAuthService
{
    public function usesProduksiAuth(): bool
    {
        return true;
    }

    public function dualWriteAuth(): bool
    {
        return false;
    }

    public function findLoginUser(string $fieldName, string $credential): ?object
    {
        $user = GdUser::with('karyawan')->where($fieldName, $credential)->where('is_active', true)->first();

        return $user && $user->karyawan ? $user : null;
    }

    public function karyawanIdFromAccount(object $account): int
    {
        return (int) $account->karyawan_id;
    }

    public function findAccountByKaryawanId(int $karyawanId): ?object
    {
        return GdUser::where('karyawan_id', $karyawanId)->where('is_active', true)->first();
    }

    public function findActiveAccountByEmail(string $email): ?object
    {
        return GdUser::where('email', $email)->where('is_active', true)->first();
    }

    public function expireActiveTokens(int $karyawanId): void
    {
        GdUserToken::where('karyawan_id', $karyawanId)->where('is_logged_in', true)
            ->update(['is_logged_in' => false, 'is_expired' => true]);
    }

    public function saveSessionToken(int $karyawanId, string $token, Carbon $createDate, Carbon $expired): void
    {
        GdUserToken::create([
            'karyawan_id' => $karyawanId, 'token' => $token, 'create_date' => $createDate,
            'expired' => $expired, 'is_logged_in' => true, 'is_expired' => false, 'type' => 'private',
        ]);
    }

    public function expireToken(string $token): void
    {
        GdUserToken::where('token', $token)->where('is_logged_in', true)
            ->update(['is_logged_in' => false, 'is_expired' => true]);
    }
}
