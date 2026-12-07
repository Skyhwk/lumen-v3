<?php

namespace App\Services;

use App\Models\MasterKaryawan;
use Illuminate\Support\Collection;

class GetBawahan
{
    protected $query;
    protected $karyawan;

    /** @var array<int, array<int, array<int, MasterKaryawan>>> */
    protected static $subordinateMaps = [];

    public static function where($field, $value)
    {
        $instance = new static();
        $instance->query = MasterKaryawan::where($field, $value);
        return $instance;
    }

    public static function on($field, $value)
    {
        $instance = new static();
        $instance->query = MasterKaryawan::where($field, $value);
        return $instance;
    }

    public function get(?callable $canTraverse = null)
    {
        $this->karyawan = $this->query->first();

        if (!$this->karyawan) {
            return collect([]);
        }

        return collect([$this->karyawan])->merge(
            $this->collectDescendants($this->karyawan, true, $canTraverse)
        );
    }

    public function all()
    {
        $this->karyawan = $this->query->first();

        if (!$this->karyawan) {
            return collect([]);
        }

        return collect([$this->karyawan])->merge(
            $this->collectDescendants($this->karyawan, false)
        );
    }

    /**
     * Ambil seluruh turunan secara dinamis berdasarkan atasan_langsung (BFS).
     * Indeks bawahan di-cache per request agar tidak N+1 query per level.
     */
    protected function collectDescendants(MasterKaryawan $root, bool $activeOnly = true, ?callable $canTraverse = null): Collection
    {
        $descendants = collect([]);
        $queue = [$root];
        $visited = [$root->id => true];
        $mapKey = $activeOnly ? 1 : 0;
        $subordinateMap = self::$subordinateMaps[$mapKey] ?? null;

        if ($subordinateMap === null) {
            $subordinateMap = self::buildSubordinateMap($activeOnly);
            self::$subordinateMaps[$mapKey] = $subordinateMap;
        }

        while (!empty($queue)) {
            $supervisor = array_shift($queue);

            foreach ($subordinateMap[$supervisor->id] ?? [] as $subordinate) {
                if (isset($visited[$subordinate->id]) || ($canTraverse && !$canTraverse($supervisor, $subordinate))) {
                    continue;
                }

                $visited[$subordinate->id] = true;
                $descendants->push($subordinate);
                $queue[] = $subordinate;
            }
        }

        return $descendants;
    }

    protected static function buildSubordinateMap(bool $activeOnly): array
    {
        $query = MasterKaryawan::query();
        if ($activeOnly) {
            $query->where('is_active', 1);
        }

        $map = [];
        foreach ($query->get() as $employee) {
            foreach (self::parseAtasanIds($employee->atasan_langsung ?? '[]') as $supervisorId) {
                $map[$supervisorId][] = $employee;
            }
        }

        return $map;
    }

    protected static function parseAtasanIds($atasanLangsung): array
    {
        $decoded = is_array($atasanLangsung)
            ? $atasanLangsung
            : (json_decode($atasanLangsung ?? '[]', true) ?? []);

        return array_values(array_filter(array_map('intval', $decoded)));
    }
}
