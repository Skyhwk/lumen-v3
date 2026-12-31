<?php

namespace App\Support\Greatday;

use App\Models\Gd\GdFcmToken;
use App\Models\Gd\GdMenu;
use App\Models\Gd\GdNotification;
use App\Models\Gd\GdPermission;
final class GreatdayAppData
{
    public static function notificationQuery()
    {
        return GdNotification::query();
    }

    public static function fcmTokenQuery()
    {
        return GdFcmToken::query();
    }

    public static function menusForUser(int $userId): array
    {
        $menus = GdMenu::getAllGrantedMenus($userId);

        return collect($menus)->values()->all();
    }

    public static function permissionsForUser(int $userId): array
    {
        $permissions = GdPermission::getPermissionsByUserId($userId);

        return is_array($permissions) ? array_values($permissions) : collect($permissions)->values()->all();
    }

}
