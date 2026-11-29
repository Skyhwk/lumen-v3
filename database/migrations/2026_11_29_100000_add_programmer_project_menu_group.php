<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PARENT = 'Programmer';

    private const GROUP = 'Project';

    /** @var string[] */
    private const CHILDREN = [
        'Backlog',
        'Board',
        'Work Packages',
        'My Tasks',
        'QA Gate',
        'Release Checklist',
        'Metrics',
    ];

    private const IT_DEPT = 7;

    private const REFERENCE_MENU = 'Blok LHP';

    public function up(): void
    {
        $this->insertMenuGroup();
        $this->grantAccess('akses_menu', 'akses');
        $this->grantAccess('template_akses', 'akses');
    }

    public function down(): void
    {
        $this->removeMenuGroup();
        $this->removeAccess('akses_menu', 'akses');
        $this->removeAccess('template_akses', 'akses');
    }

    private function insertMenuGroup(): void
    {
        if (!Schema::hasTable('menu') || !Schema::hasColumn('menu', 'submenu')) {
            return;
        }

        DB::table('menu')
            ->where('is_active', 1)
            ->orderBy('id')
            ->each(function ($row) {
                $parentName = strtolower(trim((string) ($row->menu ?? '')));
                if ($parentName !== strtolower(self::PARENT)) {
                    return;
                }

                $submenu = json_decode($row->submenu ?? '[]', true);
                if (!is_array($submenu)) {
                    $submenu = [];
                }

                $submenu = array_values(array_filter($submenu, function ($item) {
                    if (!is_array($item)) {
                        return true;
                    }
                    $label = trim((string) ($item['nama_inden_menu'] ?? $item['name'] ?? ''));

                    return strcasecmp($label, self::GROUP) !== 0;
                }));

                $group = [
                    'nama_inden_menu' => self::GROUP,
                    'sub_menu' => self::CHILDREN,
                ];

                array_unshift($submenu, $group);

                DB::table('menu')->where('id', $row->id)->update([
                    'submenu' => json_encode(array_values($submenu), JSON_UNESCAPED_UNICODE),
                ]);
            });
    }

    private function removeMenuGroup(): void
    {
        if (!Schema::hasTable('menu') || !Schema::hasColumn('menu', 'submenu')) {
            return;
        }

        DB::table('menu')
            ->where('menu', self::PARENT)
            ->orderBy('id')
            ->each(function ($row) {
                $submenu = json_decode($row->submenu ?? '[]', true);
                if (!is_array($submenu)) {
                    return;
                }

                $filtered = array_values(array_filter($submenu, function ($item) {
                    if (!is_array($item)) {
                        return true;
                    }
                    $label = trim((string) ($item['nama_inden_menu'] ?? $item['name'] ?? ''));

                    return strcasecmp($label, self::GROUP) !== 0;
                }));

                if (count($filtered) !== count($submenu)) {
                    DB::table('menu')->where('id', $row->id)->update([
                        'submenu' => json_encode($filtered, JSON_UNESCAPED_UNICODE),
                    ]);
                }
            });
    }

    private function grantAccess(string $table, string $column): void
    {
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
            return;
        }

        $targetUserIds = [];
        if ($table === 'akses_menu' && Schema::hasTable('master_karyawan')) {
            $targetUserIds = DB::table('master_karyawan')
                ->where('id_department', self::IT_DEPT)
                ->where('is_active', 1)
                ->whereNotNull('user_id')
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        DB::table($table)->orderBy('id')->each(function ($row) use ($table, $column, $targetUserIds) {
            $access = json_decode($row->{$column} ?? '[]', true);
            if (!is_array($access)) {
                return;
            }

            if ($table === 'akses_menu' && !in_array((int) ($row->user_id ?? 0), $targetUserIds, true)) {
                return;
            }

            $reference = collect($access)->first(function ($item) {
                if (!is_array($item)) {
                    return false;
                }
                $name = (string) ($item['name'] ?? '');

                return strcasecmp($name, self::REFERENCE_MENU) === 0;
            });

            if (!$reference && $table === 'template_akses') {
                $reference = collect($access)->first(function ($item) {
                    return is_array($item) && strcasecmp((string) ($item['parent'] ?? ''), self::PARENT) === 0;
                });
            }

            if (!$reference) {
                return;
            }

            $changed = false;
            foreach (self::CHILDREN as $childName) {
                $exists = collect($access)->contains(function ($item) use ($childName) {
                    return is_array($item) && strcasecmp((string) ($item['name'] ?? ''), $childName) === 0;
                });
                if ($exists) {
                    continue;
                }

                $newItem = $reference;
                $newItem['name'] = $childName;
                $newItem['parent'] = self::PARENT . '/' . self::GROUP;
                if (!isset($newItem['access']) || !is_array($newItem['access'])) {
                    $newItem['access'] = ['view', 'create', 'update', 'delete'];
                }
                $access[] = $newItem;
                $changed = true;
            }

            if ($changed) {
                DB::table($table)->where('id', $row->id)->update([
                    $column => json_encode(array_values($access), JSON_UNESCAPED_UNICODE),
                ]);
            }
        });
    }

    private function removeAccess(string $table, string $column): void
    {
        if (!Schema::hasTable($table) || !Schema::hasColumn($table, $column)) {
            return;
        }

        DB::table($table)->orderBy('id')->each(function ($row) use ($table, $column) {
            $access = json_decode($row->{$column} ?? '[]', true);
            if (!is_array($access)) {
                return;
            }

            $filtered = array_values(array_filter($access, function ($item) {
                if (!is_array($item)) {
                    return true;
                }
                $name = (string) ($item['name'] ?? '');

                return !in_array($name, self::CHILDREN, true);
            }));

            if (count($filtered) !== count($access)) {
                DB::table($table)->where('id', $row->id)->update([
                    $column => json_encode($filtered, JSON_UNESCAPED_UNICODE),
                ]);
            }
        });
    }
};