<?php

namespace App\Services;

use App\Models\MasterKaryawan;
use App\Models\PrgProject;
use App\Models\PrgQaGate;
use App\Models\PrgWorkPackage;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class PrgProjectSmokeRunner
{
    /** @var PrgProjectWorkflowService */
    protected $workflow;

    public function __construct(PrgProjectWorkflowService $workflow)
    {
        $this->workflow = $workflow;
    }

    /**
     * Charter → paket → tes → QA Gate (siap rilis). Default rollback.
     *
     * @return array{ok:bool,skipped?:bool,message:string,steps?:array}
     */
    public function run(bool $keep = false): array
    {
        foreach (['prg_projects', 'prg_work_packages', 'prg_time_logs', 'prg_package_qa', 'prg_qa_gates', 'prg_activity_logs'] as $table) {
            if (!Schema::hasTable($table)) {
                return [
                    'ok' => false,
                    'skipped' => true,
                    'message' => "Tabel {$table} belum ada",
                ];
            }
        }

        $actorId = $this->pickProgrammingActorId();
        if ($actorId < 1) {
            return [
                'ok' => false,
                'skipped' => true,
                'message' => 'Tidak ada karyawan IT Programming aktif',
            ];
        }

        DB::beginTransaction();
        try {
            $steps = $this->executePath($actorId);
            if ($keep) {
                DB::commit();
            } else {
                DB::rollBack();
            }

            return [
                'ok' => true,
                'message' => $keep
                    ? 'Smoke lulus (data disimpan)'
                    : 'Smoke lulus (rollback)',
                'steps' => $steps,
            ];
        } catch (Throwable $th) {
            DB::rollBack();

            return [
                'ok' => false,
                'message' => $th->getMessage(),
            ];
        }
    }

    private function executePath(int $actorId): array
    {
        $now = Carbon::now();
        $code = 'SMK-' . $now->format('YmdHis');

        $project = PrgProject::create([
            'code' => $code,
            'title' => 'Smoke CI Project',
            'project_type' => 'chore',
            'status' => 'ready',
            'priority' => 'low',
            'business_summary' => 'Smoke charter → paket → QA',
            'acceptance_criteria' => 'Paket tes lulus, project siap rilis',
            'release_channels' => ['none'],
            'skip_release_checklist' => true,
            'manager_karyawan_id' => $actorId,
            'spv_karyawan_id' => $actorId,
            'planned_hours' => 1,
            'is_active' => true,
            'created_by' => $actorId,
            'updated_by' => $actorId,
        ]);

        $pkg = PrgWorkPackage::create([
            'project_id' => $project->id,
            'code' => $this->workflow->generatePackageCode($project->id),
            'title' => 'Smoke package',
            'test_checklist' => 'Lulus smoke',
            'sequence' => 1,
            'sort_order' => 1,
            'assignee_karyawan_id' => $actorId,
            'status' => 'todo',
            'planned_hours' => 1,
            'is_active' => true,
            'created_by' => $actorId,
            'updated_by' => $actorId,
        ]);

        $this->workflow->markProjectInProgressIfNeeded($project->id, $actorId);
        $project->refresh();
        $this->assertStatus('project in_progress', $project->status, 'in_progress');

        $pkg->status = 'in_dev';
        $pkg->dev_started_at = $now;
        $pkg->updated_by = $actorId;
        $pkg->save();
        $this->workflow->startTimeLog($pkg->id, 'dev', $actorId);

        $this->workflow->closeOpenTimeLog($pkg->id, $actorId);
        $pkg->dev_finished_at = Carbon::now();
        $pkg->status = PrgProjectRules::packageStatusAfterFinishDev();
        $pkg->save();
        $this->assertStatus('package in_test', $pkg->status, 'in_test');

        $this->workflow->startTimeLog($pkg->id, 'test', $actorId);
        $this->workflow->finishPackageTest($pkg->fresh(), $actorId, 'passed', 'smoke ok');

        $pkg->refresh();
        $project->refresh();
        $this->assertStatus('package done', $pkg->status, 'done');
        $this->assertStatus('project ready_for_qa', $project->status, 'ready_for_qa');

        PrgQaGate::query()->where('project_id', $project->id)->where('is_active', true)->update(['is_active' => false]);
        PrgQaGate::create([
            'project_id' => $project->id,
            'tested_by' => $actorId,
            'mode' => 'in_app',
            'result' => 'passed',
            'notes' => 'smoke QA',
            'tested_at' => Carbon::now(),
            'is_active' => true,
        ]);
        $project->status = PrgProjectRules::projectStatusAfterQaPass();
        $project->updated_by = $actorId;
        $project->save();
        $this->workflow->logActivity($project->id, null, 'qa_gate_passed', ['mode' => 'in_app', 'smoke' => true], $actorId);

        $project->refresh();
        $this->assertStatus('project done (siap rilis)', $project->status, 'done');

        return [
            'project_id' => $project->id,
            'project_code' => $project->code,
            'package_id' => $pkg->id,
            'status' => $project->status,
        ];
    }

    private function assertStatus(string $label, $actual, string $expected): void
    {
        if ((string) $actual !== $expected) {
            throw new \RuntimeException("{$label}: expected {$expected}, got {$actual}");
        }
    }

    private function pickProgrammingActorId(): int
    {
        $deptId = (int) env('ATS_IT_PROGRAMMING_DEPARTMENT_ID', 7);

        $row = MasterKaryawan::query()
            ->where('is_active', 1)
            ->where('id_department', $deptId)
            ->where(function ($q) {
                $q->whereHas('jabatan', function ($jq) {
                    $jq->where('nama_jabatan', 'like', '%IT Programming%');
                })->orWhere('jabatan', 'like', '%IT Programming%');
            })
            ->orderBy('id')
            ->first(['id']);

        return $row ? (int) $row->id : 0;
    }
}
