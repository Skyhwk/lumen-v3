<?php

namespace App\Support;

use Illuminate\Http\Request;

class ThrMenuPermissions
{
    public static function allows(Request $request, string $menu, array $actions): bool
    {
        $user = $request->attributes->get('user');
        $entries = $user->akses->akses ?? [];
        foreach ($entries as $entry) {
            if (($entry['name'] ?? null) === $menu && array_intersect($entry['access'] ?? [], $actions)) {
                return true;
            }
        }

        return false;
    }
}
