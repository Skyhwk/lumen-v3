<?php

namespace Tests\Unit;

use App\Services\PrgProjectRules;
use PHPUnit\Framework\TestCase;

class PrgProjectPermissionSnapshotTest extends TestCase
{
    public function testPermissionMatrixDoesNotDrift(): void
    {
        $this->assertSame([
            'parent' => 'Programmer/Project',
            'lead_menus' => [
                'Backlog',
                'Board',
                'Work Packages',
                'My Tasks',
                'QA Gate',
                'Release Checklist',
                'Metrics',
            ],
            'staff_menus' => [
                'My Tasks',
                'QA Gate',
                'Release Checklist',
            ],
            'lead_only_menus' => [
                'Backlog',
                'Board',
                'Work Packages',
                'Metrics',
            ],
            'lead_flags' => ['view', 'create', 'update', 'delete', 'export'],
            'staff_flags' => ['view', 'create', 'update'],
            'lead_grades' => [
                'MANAGER',
                'SENIOR MANAGER',
                'DIRECTOR',
                'DIREKTUR',
                'DIREKSI',
                'SUPERVISOR',
                'SPV',
                'SPV MANAGER',
            ],
            'api' => [
                'lead_guard_menus' => ['Backlog', 'Board', 'Work Packages', 'Metrics'],
                'staff_ok_menus' => ['My Tasks', 'QA Gate', 'Release Checklist'],
                'hold_cancel' => 'lead',
                'charter_create' => 'lead',
                'my_tasks_act' => 'assignee or lead',
            ],
        ], PrgProjectRules::permissionSnapshot());
    }

    public function testStaffCannotOpenLeadMenus(): void
    {
        foreach (PrgProjectRules::leadOnlyMenus() as $menu) {
            $this->assertFalse(PrgProjectRules::staffMayAccess($menu), $menu);
        }
        foreach (PrgProjectRules::STAFF_MENUS as $menu) {
            $this->assertTrue(PrgProjectRules::staffMayAccess($menu), $menu);
        }
    }

    public function testLeadGradeDetection(): void
    {
        $this->assertTrue(PrgProjectRules::isLeadGrade('MANAGER'));
        $this->assertTrue(PrgProjectRules::isLeadGrade('Supervisor'));
        $this->assertTrue(PrgProjectRules::isLeadGrade('SENIOR MANAGER'));
        $this->assertFalse(PrgProjectRules::isLeadGrade('STAFF'));
        $this->assertFalse(PrgProjectRules::isLeadGrade(''));
    }
}
