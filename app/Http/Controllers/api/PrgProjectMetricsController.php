<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\api\Concerns\PrgProjectAccess;
use App\Models\MasterKaryawan;
use App\Models\PrgProject;
use App\Models\PrgTimeLog;
use App\Models\PrgWorkPackage;
use App\Services\PrgProjectAnnualSnapshot;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class PrgProjectMetricsController extends Controller
{
    use PrgProjectAccess;

    public function __construct(Request $request)
    {
        parent::__construct($request);
    }

    public function annualExport(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();
            $snapshot = (new PrgProjectAnnualSnapshot())->build(
                $request->input('date_from'),
                $request->input('date_to')
            );

            return response()->json([
                'success' => true,
                'data' => $snapshot,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function summary(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();

            $from = $this->parseDate($request->input('date_from'), Carbon::now()->startOfMonth());
            $to = $this->parseDate($request->input('date_to'), Carbon::now());
            if ($from->gt($to)) {
                [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
            } else {
                $from = $from->copy()->startOfDay();
                $to = $to->copy()->endOfDay();
            }

            $type = trim((string) $request->input('project_type', ''));
            $today = Carbon::now()->startOfDay();

            $projects = PrgProject::query()
                ->where('is_active', true)
                ->orderByDesc('id')
                ->get();

            if (!$this->isProgrammingSpv()) {
                $visibleIds = $this->visibleProjectIds();
                $projects = $projects->filter(fn (PrgProject $p) => in_array((int) $p->id, $visibleIds, true))->values();
            }

            if ($type !== '') {
                $projects = $projects->where('project_type', $type)->values();
            }

            $projectIds = $projects->pluck('id')->all();
            $packages = $projectIds
                ? PrgWorkPackage::query()
                    ->whereIn('project_id', $projectIds)
                    ->where('is_active', true)
                    ->get()
                : collect();

            $loggedByPackage = $this->loggedMinutesByPackage($packages->pluck('id')->all());
            $actualByProject = [];
            foreach ($packages as $pkg) {
                $pid = (int) $pkg->project_id;
                $actualByProject[$pid] = ($actualByProject[$pid] ?? 0) + (int) ($loggedByPackage[(int) $pkg->id] ?? 0);
            }

            $openStatuses = ['in_progress', 'ready_for_qa', 'qa', 'on_hold'];
            $doneStatuses = ['released', 'closed'];

            $open = $projects->filter(fn (PrgProject $p) => in_array($p->status, $openStatuses, true));
            $waitingRelease = $projects->where('status', 'done');
            $overdue = $projects->filter(function (PrgProject $p) use ($today) {
                if (in_array($p->status, ['released', 'closed', 'cancelled'], true)) {
                    return false;
                }
                $target = $this->asDate($p->target_done);
                return $target && $target->lt($today);
            });

            $createdInPeriod = $projects->filter(function (PrgProject $p) use ($from, $to) {
                $at = $p->created_at ? Carbon::parse($p->created_at) : null;
                return $at && $at->between($from, $to);
            });

            $finishedInPeriod = $projects->filter(function (PrgProject $p) use ($from, $to, $doneStatuses) {
                if (!in_array($p->status, $doneStatuses, true)) {
                    return false;
                }
                $end = $this->finishAt($p);
                return $end && $end->between($from, $to);
            });

            $cycleDays = [];
            foreach ($finishedInPeriod as $p) {
                $days = $this->cycleDays($p);
                if ($days !== null) {
                    $cycleDays[] = $days;
                }
            }

            $plannedHours = 0.0;
            $actualHours = 0.0;
            $planVsActual = [];
            foreach ($projects as $p) {
                $planned = (float) ($p->planned_hours ?? 0);
                if ($planned <= 0) {
                    $planned = (float) $packages->where('project_id', $p->id)->sum('planned_hours');
                }
                $actualMin = (int) ($actualByProject[(int) $p->id] ?? 0);
                $actual = round($actualMin / 60, 2);
                $plannedHours += $planned;
                $actualHours += $actual;

                $planVsActual[] = [
                    'id' => $p->id,
                    'code' => $p->code,
                    'title' => $p->title,
                    'project_type' => $p->project_type,
                    'status' => $p->status,
                    'priority' => $p->priority,
                    'target_done' => $this->ymd($p->target_done),
                    'planned_hours' => round($planned, 2),
                    'actual_hours' => $actual,
                    'variance_hours' => round($actual - $planned, 2),
                    'cycle_days' => $this->cycleDays($p),
                    'overdue' => $overdue->contains('id', $p->id),
                ];
            }

            $byType = [];
            foreach ($projects as $p) {
                $key = (string) ($p->project_type ?: 'other');
                if (!isset($byType[$key])) {
                    $byType[$key] = ['project_type' => $key, 'total' => 0, 'open' => 0, 'released' => 0];
                }
                $byType[$key]['total']++;
                if (in_array($p->status, $openStatuses, true) || $p->status === 'done') {
                    $byType[$key]['open']++;
                }
                if (in_array($p->status, $doneStatuses, true)) {
                    $byType[$key]['released']++;
                }
            }

            $pkgByStatus = [
                'todo' => 0,
                'in_dev' => 0,
                'in_test' => 0,
                'rework' => 0,
                'done' => 0,
            ];
            foreach ($packages as $pkg) {
                $st = (string) $pkg->status;
                if (isset($pkgByStatus[$st])) {
                    $pkgByStatus[$st]++;
                }
            }

            $closable = $projects
                ->where('status', 'released')
                ->map(function (PrgProject $p) {
                    return [
                        'id' => $p->id,
                        'code' => $p->code,
                        'title' => $p->title,
                        'project_type' => $p->project_type,
                        'updated_at' => $p->updated_at,
                    ];
                })
                ->values();

            return response()->json([
                'success' => true,
                'filters' => [
                    'date_from' => $from->toDateString(),
                    'date_to' => $to->toDateString(),
                    'project_type' => $type,
                ],
                'can_close' => $this->isProgrammingManager(),
                'is_manager' => $this->isProgrammingManager(),
                'is_spv' => $this->isProgrammingSpv(),
                'kpis' => [
                    'open_projects' => $open->count(),
                    'waiting_release' => $waitingRelease->count(),
                    'overdue' => $overdue->count(),
                    'created_in_period' => $createdInPeriod->count(),
                    'released_in_period' => $finishedInPeriod->count(),
                    'cycle_days_avg' => count($cycleDays) ? round(array_sum($cycleDays) / count($cycleDays), 1) : null,
                    'planned_hours' => round($plannedHours, 1),
                    'actual_hours' => round($actualHours, 1),
                    'packages_open' => $packages->where('status', '!=', 'done')->count(),
                ],
                'by_type' => array_values($byType),
                'packages_by_status' => $pkgByStatus,
                'capacity' => $this->capacityRows($packages, $loggedByPackage),
                'plan_vs_actual' => $planVsActual,
                'closable' => $closable,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    /**
     * @param array<int,int> $loggedByPackage
     */
    private function capacityRows($packages, array $loggedByPackage): array
    {
        $uid = (int) $this->user_id;
        $staffOnly = !$this->isProgrammingSpv();

        $grouped = [];
        foreach ($packages as $pkg) {
            $assignee = (int) ($pkg->assignee_karyawan_id ?: 0);
            if ($staffOnly && $assignee !== $uid) {
                continue;
            }
            if (!isset($grouped[$assignee])) {
                $grouped[$assignee] = [
                    'assignee_karyawan_id' => $assignee ?: null,
                    'packages_total' => 0,
                    'packages_open' => 0,
                    'planned_hours' => 0.0,
                    'logged_minutes' => 0,
                ];
            }
            $grouped[$assignee]['packages_total']++;
            if ($pkg->status !== 'done') {
                $grouped[$assignee]['packages_open']++;
            }
            $grouped[$assignee]['planned_hours'] += (float) ($pkg->planned_hours ?? 0);
            $grouped[$assignee]['logged_minutes'] += (int) ($loggedByPackage[(int) $pkg->id] ?? 0);
        }

        $ids = array_values(array_filter(array_keys($grouped)));
        $names = $ids
            ? MasterKaryawan::query()->whereIn('id', $ids)->pluck('nama_lengkap', 'id')
            : collect();

        $rows = [];
        foreach ($grouped as $id => $row) {
            $minutes = (int) $row['logged_minutes'];
            $rows[] = [
                'assignee_karyawan_id' => $row['assignee_karyawan_id'],
                'assignee_name' => $id ? ($names[$id] ?? 'Staff #' . $id) : 'Belum assign',
                'packages_total' => $row['packages_total'],
                'packages_open' => $row['packages_open'],
                'planned_hours' => round($row['planned_hours'], 1),
                'actual_hours' => round($minutes / 60, 1),
                'logged_minutes' => $minutes,
            ];
        }

        usort($rows, function ($a, $b) {
            return $b['packages_open'] <=> $a['packages_open']
                ?: $b['actual_hours'] <=> $a['actual_hours'];
        });

        return $rows;
    }

    /**
     * @param array<int> $packageIds
     * @return array<int,int>
     */
    private function loggedMinutesByPackage(array $packageIds): array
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

        $open = PrgTimeLog::query()
            ->whereIn('work_package_id', $packageIds)
            ->whereNull('ended_at')
            ->get(['work_package_id', 'started_at']);
        foreach ($open as $row) {
            $extra = max(0, Carbon::parse($row->started_at)->diffInMinutes(Carbon::now()));
            $pid = (int) $row->work_package_id;
            $map[$pid] = ($map[$pid] ?? 0) + $extra;
        }

        return $map;
    }

    private function visibleProjectIds(): array
    {
        $uid = (int) $this->user_id;
        if ($uid < 1) {
            return [];
        }

        $owned = PrgProject::query()
            ->where('is_active', true)
            ->where(function ($q) use ($uid) {
                $q->where('manager_karyawan_id', $uid)
                    ->orWhere('spv_karyawan_id', $uid)
                    ->orWhere('created_by', $uid);
            })
            ->pluck('id');

        $assigned = PrgWorkPackage::query()
            ->where('is_active', true)
            ->where('assignee_karyawan_id', $uid)
            ->pluck('project_id');

        return $owned->merge($assigned)->unique()->map(fn ($id) => (int) $id)->values()->all();
    }

    private function cycleDays(PrgProject $project): ?int
    {
        $start = $project->approved_for_planning_at
            ? Carbon::parse($project->approved_for_planning_at)
            : ($project->created_at ? Carbon::parse($project->created_at) : null);
        $end = $this->finishAt($project);
        if (!$start || !$end) {
            return null;
        }

        return max(0, $start->startOfDay()->diffInDays($end->copy()->startOfDay()));
    }

    private function finishAt(PrgProject $project): ?Carbon
    {
        if ($project->closed_at) {
            return Carbon::parse($project->closed_at);
        }
        if (in_array($project->status, ['released', 'closed'], true) && $project->updated_at) {
            return Carbon::parse($project->updated_at);
        }

        return null;
    }

    private function asDate($value): ?Carbon
    {
        $ymd = $this->ymd($value);
        return $ymd ? Carbon::parse($ymd)->startOfDay() : null;
    }

    private function ymd($value): ?string
    {
        if (!$value) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $raw = trim((string) $value);
        return preg_match('/^\d{4}-\d{2}-\d{2}/', $raw, $m) ? $m[0] : null;
    }

    private function parseDate($raw, Carbon $fallback): Carbon
    {
        $ymd = $this->ymd($raw);
        if (!$ymd) {
            return $fallback;
        }
        try {
            return Carbon::parse($ymd);
        } catch (\Throwable $e) {
            return $fallback;
        }
    }
}
