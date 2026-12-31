<?php

namespace App\Cache;

use App\Models\Gd\GdUserToken;

class GreatdayTokenCacheService
{
    /**
     * Token greatday: intilab_apps.user_token atau gd_user_token (produksi).
     */
    public function getUserTokenWithCache(string $token)
    {
        return GdUserToken::with('karyawan')
            ->where('token', $token)
            ->first();
    }
}
