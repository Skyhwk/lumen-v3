<?php

namespace App\Services;

use App\Models\PrgActivityLog;
use App\Models\PrgPackageQa;
use App\Models\PrgProject;
use App\Models\PrgQaGate;
use App\Models\PrgTimeLog;
use App\Models\PrgWorkPackage;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PrgProjectWorkflowService
{
    public const PACKAGE_STATUSES = ['todo', 'in_dev', 'in_test', 'done', 'rework'];

    public const PROJECT_STATUSES = [
        'draft',
        'ready',
        'in_progress',
        'ready_for_qa',
        'qa',
        'done', // lulus tes akhir — siap rilis, belum live
        'released',
        'closed',
        'on_hold',
        'cancelled',
    ];

    public function logActivity(?int $projectId, ?int $packageId, string $event, ?array $payload, ?int $actorKaryawanId): void
    {
        PrgActivityLog::create([
            'project_id' => $projectId,
            'work_package_id' => $packageId,
            'event' => $event,
            'payload' => $payload,
            'actor_karyawan_id' => $actorKaryawanId,
            'created_at' => Carbon::now(),
        ]);
    }

    public function generateProjectCode(): string
    {
        $year = date('Y');
        $prefix = "PRJ-{$year}-";

        $last = PrgProject::query()
            ->where('code', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->value('code');

        $next = 1;
        if ($last && preg_match('/-(\d+)$/', $last, $m)) {
            $next = ((int) $m[1]) + 1;
        }

        return $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    public function generatePackageCode(int $projectId): string
    {
        $count = PrgWorkPackage::query()
            ->where('project_id', $projectId)
            ->count();

        return 'PKG-' . str_pad((string) ($count + 1), 3, '0', STR_PAD_LEFT);
    }

    public function closeOpenTimeLog(int $workPackageId, ?int $actorKaryawanId = null): void
    {
        $open = PrgTimeLog::query()
            ->where('work_package_id', $workPackageId)
            ->whereNull('ended_at')
            ->orderByDesc('id')
            ->first();

        if (!$open) {
            return;
        }

        $ended = Carbon::now();
        $started = Carbon::parse($open->started_at);
        $open->ended_at = $ended;
        $open->duration_minutes = max(0, $started->diffInMinutes($ended));
        $open->save();
    }

    public function freezeOpenTimeLogsForProject(int $projectId, ?int $actorKaryawanId = null): void
    {
        $packageIds = PrgWorkPackage::query()
            ->where('project_id', $projectId)
            ->where('is_active', true)
            ->pluck('id');

        foreach ($packageIds as $packageId) {
            $this->closeOpenTimeLog((int) $packageId, $actorKaryawanId);
        }

        $this->recalcProjectActualHours($projectId);
    }

    public function startTimeLog(int $workPackageId, string $logType, int $actorKaryawanId, ?string $note = null): PrgTimeLog
    {
        $this->closeOpenTimeLog($workPackageId, $actorKaryawanId);

        return PrgTimeLog::create([
            'work_package_id' => $workPackageId,
            'log_type' => $logType,
            'started_at' => Carbon::now(),
            'note' => $note,
            'created_by' => $actorKaryawanId,
        ]);
    }

    public function recalcProjectActualHours(int $projectId): void
    {
        $minutes = PrgTimeLog::query()
            ->whereIn('work_package_id', function ($q) use ($projectId) {
                $q->select('id')->from('prg_work_packages')->where('project_id', $projectId);
            })
            ->whereNotNull('duration_minutes')
            ->sum('duration_minutes');

        PrgProject::where('id', $projectId)->update([
            'actual_hours' => round($minutes / 60, 2),
        ]);
    }

    public function maybePromoteProjectToReadyForQa(int $projectId, ?int $actorKaryawanId = null): void
    {
        $openPackages = PrgWorkPackage::query()
            ->where('project_id', $projectId)
            ->where('is_active', true)
            ->whereNotIn('status', ['done'])
            ->count();

        if ($openPackages > 0) {
            return;
        }

        $project = PrgProject::find($projectId);
        if (!$project || !in_array($project->status, ['in_progress', 'qa'], true)) {
            return;
        }

        $project->status = 'ready_for_qa';
        $project->save();

        PrgQaGate::create([
            'project_id' => $projectId,
            'result' => 'pending',
            'mode' => 'in_app',
            'is_active' => true,
        ]);

        $this->logActivity($projectId, null, 'project_ready_for_qa', null, $actorKaryawanId);
        $project->refresh();
        app(PrgProjectNotifier::class)->notifyReadyForQa($project, $actorKaryawanId);
    }

    public function markProjectInProgressIfNeeded(int $projectId, ?int $actorKaryawanId = null): void
    {
        $project = PrgProject::find($projectId);
        if (!$project) {
            return;
        }

        if (in_array($project->status, ['ready', 'in_progress'], true)) {
            if ($project->status === 'ready') {
                $project->status = 'in_progress';
                $project->approved_for_planning_at = $project->approved_for_planning_at ?? Carbon::now();
                $project->save();
                $this->logActivity($projectId, null, 'project_in_progress', null, $actorKaryawanId);
            }
        }
    }

    public function finishPackageTest(
        PrgWorkPackage $package,
        int $testerKaryawanId,
        string $result,
        ?string $notes = null,
        ?string $attachmentPath = null
    ): void {
        $this->closeOpenTimeLog($package->id, $testerKaryawanId);

        $package->test_finished_at = Carbon::now();
        if ($result === 'passed') {
            $package->status = 'done';
        } else {
            $package->status = 'in_dev';
            $package->test_started_at = null;
        }
        $package->updated_by = $testerKaryawanId;
        $package->save();

        PrgPackageQa::create([
            'work_package_id' => $package->id,
            'tested_by' => $testerKaryawanId,
            'result' => $result === 'passed' ? 'passed' : 'failed',
            'notes' => $notes,
            'attachment_path' => $attachmentPath,
            'tested_at' => Carbon::now(),
        ]);

        $this->recalcProjectActualHours($package->project_id);

        if ($package->status === 'done') {
            $this->maybePromoteProjectToReadyForQa($package->project_id, $testerKaryawanId);
        } else {
            $project = PrgProject::find($package->project_id);
            if ($project && in_array($project->status, ['ready_for_qa', 'qa'], true)) {
                $project->status = 'in_progress';
                $project->save();
            }
        }

        $this->logActivity(
            $package->project_id,
            $package->id,
            'package_test_finished',
            ['result' => $result],
            $testerKaryawanId
        );
    }

    public function reopenPackagesForRework(
        int $projectId,
        array $packageIds,
        ?string $note,
        int $actorKaryawanId,
        ?string $attachmentPath = null
    ): void {
        $note = $note !== null ? trim($note) : '';

        DB::transaction(function () use ($projectId, $packageIds, $note, $actorKaryawanId, $attachmentPath) {
            $handoff = $note !== '' ? $note : 'QA Gate: perlu perbaikan';

            PrgWorkPackage::query()
                ->where('project_id', $projectId)
                ->whereIn('id', $packageIds)
                ->update([
                    'status' => 'rework',
                    'test_started_at' => null,
                    'handoff_note' => $handoff,
                    'updated_by' => $actorKaryawanId,
                ]);

            PrgProject::where('id', $projectId)->update(['status' => 'in_progress']);

            PrgQaGate::query()
                ->where('project_id', $projectId)
                ->where('is_active', true)
                ->update([
                    'is_active' => false,
                    'result' => 'failed',
                    'notes' => $note !== '' ? $note : null,
                    'attachment_path' => $attachmentPath,
                    'tested_by' => $actorKaryawanId,
                    'tested_at' => Carbon::now(),
                ]);

            $this->logActivity(
                $projectId,
                null,
                'qa_rework',
                ['package_ids' => $packageIds, 'note' => $note],
                $actorKaryawanId
            );

            $project = PrgProject::find($projectId);
            if ($project) {
                app(PrgProjectNotifier::class)->notifyQaFailed($project, $packageIds, $actorKaryawanId);
            }
        });
    }
}