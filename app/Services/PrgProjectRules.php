<?php

namespace App\Services;

/**
 * Kontrak modul Project — sumber snapshot akses & transisi status (Fase 4).
 */
class PrgProjectRules
{
    public const PARENT = 'Programmer/Project';

    public const LEAD_MENUS = [
        'Backlog',
        'Board',
        'Work Packages',
        'My Tasks',
        'QA Gate',
        'Release Checklist',
        'Metrics',
    ];

    public const STAFF_MENUS = [
        'My Tasks',
        'QA Gate',
        'Release Checklist',
    ];

    public const LEAD_FLAGS = ['view', 'create', 'update', 'delete', 'export'];

    public const STAFF_FLAGS = ['view', 'create', 'update'];

    public const LEAD_GRADES = [
        'MANAGER',
        'SENIOR MANAGER',
        'DIRECTOR',
        'DIREKTUR',
        'DIREKSI',
        'SUPERVISOR',
        'SPV',
        'SPV MANAGER',
    ];

    public const FROZEN_STATUSES = ['on_hold', 'cancelled', 'closed'];

    public const HOLDABLE_STATUSES = ['ready', 'in_progress', 'ready_for_qa', 'qa'];

    public const CANCEL_BLOCKED_STATUSES = ['released', 'closed', 'cancelled'];

    public const CHARTER_EDITABLE_STATUSES = ['draft', 'ready', 'on_hold'];

    public const BOARD_PROJECT_STATUSES = ['ready', 'in_progress', 'qa', 'ready_for_qa', 'on_hold'];

    public const START_DEV_PACKAGE_STATUSES = ['todo', 'rework', 'in_dev'];

    public static function isLeadGrade(string $grade): bool
    {
        $key = strtoupper(trim($grade));
        if ($key === '') {
            return false;
        }
        if (in_array($key, self::LEAD_GRADES, true)) {
            return true;
        }

        return strpos($key, 'SUPERVISOR') !== false || strpos($key, 'MANAGER') !== false;
    }

    public static function menusForRole(bool $isLead): array
    {
        return $isLead ? self::LEAD_MENUS : self::STAFF_MENUS;
    }

    public static function flagsForRole(bool $isLead): array
    {
        return $isLead ? self::LEAD_FLAGS : self::STAFF_FLAGS;
    }

    public static function staffMayAccess(string $menu): bool
    {
        return in_array($menu, self::STAFF_MENUS, true);
    }

    public static function leadOnlyMenus(): array
    {
        return array_values(array_diff(self::LEAD_MENUS, self::STAFF_MENUS));
    }

    public static function isFrozen(string $status): bool
    {
        return in_array($status, self::FROZEN_STATUSES, true);
    }

    public static function canHold(string $status): bool
    {
        return in_array($status, self::HOLDABLE_STATUSES, true);
    }

    public static function canResume(string $status): bool
    {
        return $status === 'on_hold';
    }

    public static function canCancel(string $status): bool
    {
        return !in_array($status, self::CANCEL_BLOCKED_STATUSES, true);
    }

    public static function canEditCharter(string $status): bool
    {
        return in_array($status, self::CHARTER_EDITABLE_STATUSES, true);
    }

    public static function statusAfterResume(?string $fromStatus): string
    {
        if (in_array((string) $fromStatus, self::HOLDABLE_STATUSES, true)) {
            return (string) $fromStatus;
        }

        return 'in_progress';
    }

    public static function canStartDev(string $packageStatus, string $projectStatus): bool
    {
        if (self::isFrozen($projectStatus)) {
            return false;
        }

        return in_array($packageStatus, self::START_DEV_PACKAGE_STATUSES, true);
    }

    /** Tidak ada prasyarat, atau prasyarat sudah done — paralel boleh mulai kapan saja. */
    public static function isDependencySatisfied(?int $dependsOnId, ?string $dependsOnStatus = null): bool
    {
        if ((int) $dependsOnId < 1) {
            return true;
        }

        return $dependsOnStatus === 'done';
    }

    public static function packageMayStartDev(
        string $packageStatus,
        string $projectStatus,
        ?int $dependsOnId = null,
        ?string $dependsOnStatus = null
    ): bool {
        if (!self::canStartDev($packageStatus, $projectStatus)) {
            return false;
        }

        return self::isDependencySatisfied($dependsOnId, $dependsOnStatus);
    }

    public static function packageStatusAfterFinishDev(): string
    {
        return 'in_test';
    }

    public static function packageStatusAfterFinishTest(bool $passed): string
    {
        return $passed ? 'done' : 'in_dev';
    }

    public static function projectStatusAfterAllPackagesDone(string $current): ?string
    {
        if (in_array($current, ['in_progress', 'qa'], true)) {
            return 'ready_for_qa';
        }

        return null;
    }

    public static function projectStatusAfterQaPass(): string
    {
        return 'done';
    }

    public static function projectStatusAfterQaFail(): string
    {
        return 'in_progress';
    }

    /** Snapshot regresi: ubah ini hanya bersama migrasi akses + UI. */
    public static function permissionSnapshot(): array
    {
        return [
            'parent' => self::PARENT,
            'lead_menus' => self::LEAD_MENUS,
            'staff_menus' => self::STAFF_MENUS,
            'lead_only_menus' => self::leadOnlyMenus(),
            'lead_flags' => self::LEAD_FLAGS,
            'staff_flags' => self::STAFF_FLAGS,
            'lead_grades' => self::LEAD_GRADES,
            'api' => [
                'lead_guard_menus' => ['Backlog', 'Board', 'Work Packages', 'Metrics'],
                'staff_ok_menus' => self::STAFF_MENUS,
                'hold_cancel' => 'lead',
                'charter_create' => 'lead',
                'my_tasks_act' => 'assignee or lead',
            ],
        ];
    }
}
