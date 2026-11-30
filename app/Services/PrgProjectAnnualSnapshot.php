<?php

namespace App\Services;

use App\Models\MasterKaryawan;
use App\Models\PrgProject;
use App\Models\PrgTimeLog;
use App\Models\PrgWorkPackage;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

class PrgProjectAnnualSnapshot
{
    /**
     * Angka modul Project untuk lampiran laporan tahunan.
     *
     * @return array<string, mixed>
     */
    public function build(?string $dateFrom = null, ?string $dateTo = null): array
    {
        $from = $this->parseDate($dateFrom, Carbon::create(Carbon::now()->year, 1, 1));
        $to = $this->parseDate($dateTo, Carbon::now());
        if ($from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        } else {
            $from = $from->copy()->startOfDay();
            $to = $to->copy()->endOfDay();
        }

        if (!Schema::hasTable('prg_projects')) {
            return [
                'available' => false,
                'period' => [$from->toDateString(), $to->toDateString()],
                'message' => 'Tabel prg_projects belum ada',
            ];
        }

        $projects = PrgProject::query()->where('is_active', true)->orderBy('id')->get();
        $projectIds = $projects->pluck('id')->all();
        $packages = $projectIds
            ? PrgWorkPackage::query()->whereIn('project_id', $projectIds)->where('is_active', true)->get()
            : collect();

        $loggedByPackage = $this->loggedMinutes($packages->pluck('id')->all());
        $actualByProject = [];
        foreach ($packages as $pkg) {
            $pid = (int) $pkg->project_id;
            $actualByProject[$pid] = ($actualByProject[$pid] ?? 0) + (int) ($loggedByPackage[(int) $pkg->id] ?? 0);
        }

        $byStatus = [];
        $byType = [];
        $planned = 0.0;
        $actual = 0.0;
        $createdInPeriod = 0;
        $releasedInPeriod = 0;
        $overdue = 0;
        $today = Carbon::now()->startOfDay();

        foreach ($projects as $p) {
            $st = (string) $p->status;
            $byStatus[$st] = ($byStatus[$st] ?? 0) + 1;
            $tp = (string) ($p->project_type ?: 'other');
            $byType[$tp] = ($byType[$tp] ?? 0) + 1;

            $plan = (float) ($p->planned_hours ?? 0);
            if ($plan <= 0) {
                $plan = (float) $packages->where('project_id', $p->id)->sum('planned_hours');
            }
            $act = round((($actualByProject[(int) $p->id] ?? 0) / 60), 2);
            $planned += $plan;
            $actual += $act;

            $created = $p->created_at ? Carbon::parse($p->created_at) : null;
            if ($created && $created->between($from, $to)) {
                $createdInPeriod++;
            }
            if (in_array($st, ['released', 'closed'], true)) {
                $end = $p->closed_at ? Carbon::parse($p->closed_at) : ($p->updated_at ? Carbon::parse($p->updated_at) : null);
                if ($end && $end->between($from, $to)) {
                    $releasedInPeriod++;
                }
            }
            if (!in_array($st, ['released', 'closed', 'cancelled'], true) && $p->target_done) {
                $target = Carbon::parse($p->target_done)->startOfDay();
                if ($target->lt($today)) {
                    $overdue++;
                }
            }
        }

        $pkgByStatus = ['todo' => 0, 'in_dev' => 0, 'in_test' => 0, 'rework' => 0, 'done' => 0];
        $capacity = [];
        foreach ($packages as $pkg) {
            $st = (string) $pkg->status;
            if (isset($pkgByStatus[$st])) {
                $pkgByStatus[$st]++;
            }
            $aid = (int) ($pkg->assignee_karyawan_id ?: 0);
            if (!isset($capacity[$aid])) {
                $capacity[$aid] = [
                    'assignee_karyawan_id' => $aid ?: null,
                    'packages_total' => 0,
                    'packages_open' => 0,
                    'planned_hours' => 0.0,
                    'logged_minutes' => 0,
                ];
            }
            $capacity[$aid]['packages_total']++;
            if ($st !== 'done') {
                $capacity[$aid]['packages_open']++;
            }
            $capacity[$aid]['planned_hours'] += (float) ($pkg->planned_hours ?? 0);
            $capacity[$aid]['logged_minutes'] += (int) ($loggedByPackage[(int) $pkg->id] ?? 0);
        }

        $ids = array_values(array_filter(array_keys($capacity)));
        $names = $ids
            ? MasterKaryawan::query()->whereIn('id', $ids)->pluck('nama_lengkap', 'id')
            : collect();
        $capacityRows = [];
        foreach ($capacity as $id => $row) {
            $capacityRows[] = [
                'assignee_karyawan_id' => $row['assignee_karyawan_id'],
                'assignee_name' => $id ? ($names[$id] ?? 'Staff #' . $id) : 'Belum assign',
                'packages_total' => $row['packages_total'],
                'packages_open' => $row['packages_open'],
                'planned_hours' => round($row['planned_hours'], 1),
                'actual_hours' => round($row['logged_minutes'] / 60, 1),
            ];
        }
        usort($capacityRows, function ($a, $b) {
            return $b['packages_open'] <=> $a['packages_open'];
        });

        ksort($byStatus);
        ksort($byType);

        return [
            'available' => true,
            'generated_at' => Carbon::now()->toDateTimeString(),
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
            ],
            'kpis' => [
                'projects_total' => $projects->count(),
                'created_in_period' => $createdInPeriod,
                'released_in_period' => $releasedInPeriod,
                'overdue' => $overdue,
                'waiting_release' => (int) ($byStatus['done'] ?? 0),
                'on_hold' => (int) ($byStatus['on_hold'] ?? 0),
                'cancelled' => (int) ($byStatus['cancelled'] ?? 0),
                'packages_total' => $packages->count(),
                'planned_hours' => round($planned, 1),
                'actual_hours' => round($actual, 1),
            ],
            'by_status' => $byStatus,
            'by_type' => $byType,
            'packages_by_status' => $pkgByStatus,
            'capacity' => $capacityRows,
            'source' => 'prg_projects / prg_work_packages / prg_time_logs',
        ];
    }

    private function parseDate($value, Carbon $fallback): Carbon
    {
        if (!$value) {
            return $fallback;
        }
        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return $fallback;
        }
    }

    /**
     * @param array<int> $packageIds
     * @return array<int,int>
     */
    private function loggedMinutes(array $packageIds): array
    {
        if (!$packageIds || !Schema::hasTable('prg_time_logs')) {
            return [];
        }

        $map = [];
        $closed = PrgTimeLog::query()
            ->whereIn('work_package_id', $packageIds)
            ->whereNotNull('duration_minutes')
            ->selectRaw('work_package_id, SUM(duration_minutes) as total_minutes')
            ->groupBy('work_package_id')
            ->get();
        foreach ($closed as $row) {
            $map[(int) $row->work_package_id] = (int) $row->total_minutes;
        }

        return $map;
    }
}
