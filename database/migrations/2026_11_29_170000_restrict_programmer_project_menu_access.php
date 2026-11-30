<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PARENT = 'Programmer';

    private const GROUP = 'Project';

    private const IT_DEPT = 7;

    /** @var string[] */
    private const LEAD_MENUS = [
        'Backlog',
        'Board',
        'Work Packages',
        'My Tasks',
        'QA Gate',
        'Release Checklist',
        'Metrics',
    ];

    /** @var string[] */
    private const STAFF_MENUS = [
        'My Tasks',
        'QA Gate',
        'Release Checklist',
    ];

    /** @var string[] */
    private const LEAD_FLAGS = ['view', 'create', 'update', 'delete', 'export'];

    /** @var string[] */
    private const STAFF_FLAGS = ['view', 'create', 'update'];

    /** @var string[] */
    private const LEAD_GRADES = [
        'MANAGER',
        'SENIOR MANAGER',
        'DIRECTOR',
        'DIREKTUR',
        'DIREKSI',
        'SUPERVISOR',
        'SPV',
        'SPV MANAGER',
    ];

    public function up(): void
    {
        $this->syncAksesMenu();
        $this->syncTemplateAkses();
    }

    public function down(): void
    {
        // Tidak mengembalikan menu lead ke staff — akses di-set ulang lewat Set Akses Karyawan.
    }

    private function syncAksesMenu(): void
    {
        if (!Schema::hasTable('akses_menu') || !Schema::hasColumn('akses_menu', 'akses')) {
            return;
        }
        if (!Schema::hasTable('master_karyawan')) {
            return;
        }

        $karyawan = DB::table('master_karyawan')
            ->where('id_department', self::IT_DEPT)
            ->where('is_active', 1)
            ->whereNotNull('user_id')
            ->get(['user_id', 'grade']);

        $gradeByUser = [];
        foreach ($karyawan as $row) {
            $gradeByUser[(int) $row->user_id] = (string) ($row->grade ?? '');
        }

        DB::table('akses_menu')->orderBy('id')->each(function ($row) use ($gradeByUser) {
            $userId = (int) ($row->user_id ?? 0);
            if ($userId < 1 || !array_key_exists($userId, $gradeByUser)) {
                return;
            }

            $access = json_decode($row->akses ?? '[]', true);
            if (!is_array($access)) {
                return;
            }

            $isLead = $this->isLeadGrade($gradeByUser[$userId]);
            $next = $this->applyProjectMenus($access, $isLead);
            if ($next === null) {
                return;
            }

            DB::table('akses_menu')->where('id', $row->id)->update([
                'akses' => json_encode($next, JSON_UNESCAPED_UNICODE),
            ]);
        });
    }

    private function syncTemplateAkses(): void
    {
        if (!Schema::hasTable('template_akses') || !Schema::hasColumn('template_akses', 'akses')) {
            return;
        }

        $gradeByUser = [];
        if (Schema::hasTable('master_karyawan')) {
            $rows = DB::table('master_karyawan')
                ->where('id_department', self::IT_DEPT)
                ->whereNotNull('user_id')
                ->get(['user_id', 'grade']);
            foreach ($rows as $row) {
                $gradeByUser[(int) $row->user_id] = (string) ($row->grade ?? '');
            }
        }

        DB::table('template_akses')->orderBy('id')->each(function ($row) use ($gradeByUser) {
            $access = json_decode($row->akses ?? '[]', true);
            if (!is_array($access) || !$this->hasAnyProjectMenu($access)) {
                return;
            }

            $userId = (int) ($row->userid ?? 0);
            $isLead = array_key_exists($userId, $gradeByUser)
                ? $this->isLeadGrade($gradeByUser[$userId])
                : $this->templateLooksLikeLead((string) ($row->nama_template ?? ''));

            $next = $this->applyProjectMenus($access, $isLead);
            if ($next === null) {
                return;
            }

            DB::table('template_akses')->where('id', $row->id)->update([
                'akses' => json_encode($next, JSON_UNESCAPED_UNICODE),
            ]);
        });
    }

    private function isLeadGrade(string $grade): bool
    {
        $key = strtoupper(trim($grade));
        if ($key === '') {
            return false;
        }
        if (in_array($key, self::LEAD_GRADES, true)) {
            return true;
        }

        return str_contains($key, 'SUPERVISOR') || str_contains($key, 'MANAGER');
    }

    private function templateLooksLikeLead(string $name): bool
    {
        $key = strtoupper($name);

        return str_contains($key, 'MANAGER')
            || str_contains($key, 'SUPERVISOR')
            || str_contains($key, 'SPV')
            || str_contains($key, 'DIREKTUR')
            || str_contains($key, 'DIRECTOR');
    }

    private function hasAnyProjectMenu(array $access): bool
    {
        foreach ($access as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = (string) ($item['name'] ?? '');
            if (in_array($name, self::LEAD_MENUS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, mixed>|null null = tidak ada perubahan
     */
    private function applyProjectMenus(array $access, bool $isLead): ?array
    {
        $wanted = $isLead ? self::LEAD_MENUS : self::STAFF_MENUS;
        $flags = $isLead ? self::LEAD_FLAGS : self::STAFF_FLAGS;
        $parent = self::PARENT . '/' . self::GROUP;
        $changed = false;

        $byName = [];
        foreach ($access as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = (string) ($item['name'] ?? '');
            if ($name !== '') {
                $byName[$name] = $index;
            }
        }

        $reference = null;
        foreach (self::LEAD_MENUS as $menuName) {
            if (isset($byName[$menuName]) && is_array($access[$byName[$menuName]])) {
                $reference = $access[$byName[$menuName]];
                break;
            }
        }
        if (!$reference) {
            $reference = collect($access)->first(function ($item) {
                return is_array($item) && strcasecmp((string) ($item['parent'] ?? ''), self::PARENT) === 0;
            });
        }
        if (!$reference) {
            $reference = [
                'name' => '',
                'parent' => $parent,
                'path' => '',
                'access' => $flags,
            ];
        }

        foreach ($wanted as $menuName) {
            if (isset($byName[$menuName])) {
                $item = $access[$byName[$menuName]];
                if (!is_array($item)) {
                    continue;
                }
                $item['parent'] = $parent;
                $item['name'] = $menuName;
                $currentFlags = isset($item['access']) && is_array($item['access']) ? $item['access'] : [];
                if ($isLead) {
                    $merged = $currentFlags;
                    foreach ($flags as $flag) {
                        if (!in_array($flag, $merged, true)) {
                            $merged[] = $flag;
                            $changed = true;
                        }
                    }
                    $item['access'] = array_values($merged);
                } else {
                    $normalized = array_values($flags);
                    if ($currentFlags !== $normalized) {
                        $item['access'] = $normalized;
                        $changed = true;
                    }
                }
                if (($item['parent'] ?? '') !== $parent) {
                    $changed = true;
                }
                $access[$byName[$menuName]] = $item;
            } else {
                $newItem = $reference;
                $newItem['name'] = $menuName;
                $newItem['parent'] = $parent;
                $newItem['access'] = $flags;
                $access[] = $newItem;
                $changed = true;
            }
        }

        if (!$isLead) {
            $leadOnly = array_values(array_diff(self::LEAD_MENUS, self::STAFF_MENUS));
            $filtered = [];
            foreach ($access as $item) {
                if (is_array($item) && in_array((string) ($item['name'] ?? ''), $leadOnly, true)) {
                    $changed = true;
                    continue;
                }
                $filtered[] = $item;
            }
            $access = $filtered;
        }

        return $changed ? array_values($access) : null;
    }
};
