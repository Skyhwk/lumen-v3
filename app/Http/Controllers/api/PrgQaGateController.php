<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\api\Concerns\PrgProjectAccess;
use App\Models\MasterKaryawan;
use App\Models\PrgPackageQa;
use App\Models\PrgProject;
use App\Models\PrgQaGate;
use App\Models\PrgTimeLog;
use App\Models\PrgWorkPackage;
use App\Services\PrgProjectWorkflowService;
use App\Services\PrgReleaseChannelCatalog;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Yajra\DataTables\DataTables;

class PrgQaGateController extends Controller
{
    use PrgProjectAccess;

    protected $workflow;

    public function __construct(Request $request, PrgProjectWorkflowService $workflow)
    {
        parent::__construct($request);
        $this->workflow = $workflow;
    }

    public function queue(Request $request)
    {
        try {
            $this->ensureItProgramming();

            $query = PrgProject::query()
                ->where('is_active', true)
                ->whereIn('status', ['ready_for_qa', 'qa'])
                ->select(['id', 'code', 'title', 'project_type', 'status', 'target_done', 'updated_at'])
                ->orderByDesc('updated_at');

            return DataTables::of($query)->make(true);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function queueList(Request $request)
    {
        try {
            $this->ensureItProgramming();

            $projects = PrgProject::query()
                ->where('is_active', true)
                ->whereIn('status', ['ready_for_qa', 'qa'])
                ->orderByRaw("FIELD(status, 'qa', 'ready_for_qa')")
                ->orderByDesc('updated_at')
                ->get([
                    'id',
                    'code',
                    'title',
                    'project_type',
                    'status',
                    'priority',
                    'target_done',
                    'planned_hours',
                    'actual_hours',
                    'updated_at',
                ]);

            $ids = $projects->pluck('id');
            $pkgStats = $ids->isEmpty()
                ? collect()
                : PrgWorkPackage::query()
                    ->whereIn('project_id', $ids)
                    ->where('is_active', true)
                    ->selectRaw('project_id, COUNT(*) as total, SUM(CASE WHEN status = \'done\' THEN 1 ELSE 0 END) as done')
                    ->groupBy('project_id')
                    ->get()
                    ->keyBy('project_id');

            $data = $projects->map(function (PrgProject $project) use ($pkgStats) {
                $stat = $pkgStats->get($project->id);
                $target = $project->target_done;
                $targetYmd = $target instanceof \DateTimeInterface
                    ? $target->format('Y-m-d')
                    : ($target ? substr((string) $target, 0, 10) : null);

                return [
                    'id' => $project->id,
                    'code' => $project->code,
                    'title' => $project->title,
                    'project_type' => $project->project_type,
                    'status' => $project->status,
                    'priority' => $project->priority,
                    'target_done' => $targetYmd,
                    'planned_hours' => $project->planned_hours,
                    'actual_hours' => $project->actual_hours,
                    'packages_total' => (int) ($stat->total ?? 0),
                    'packages_done' => (int) ($stat->done ?? 0),
                    'updated_at' => $project->updated_at,
                ];
            });

            return response()->json([
                'data' => $data,
                'can_submit' => true,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function review(Request $request)
    {
        try {
            $this->ensureItProgramming();

            $project = PrgProject::query()->where('is_active', true)->find($request->project_id);
            if (!$project) {
                return response()->json(['message' => 'Project tidak ditemukan'], 404);
            }
            if (!in_array($project->status, ['ready_for_qa', 'qa'], true)) {
                return response()->json(['message' => 'Project belum masuk antrian QA Gate'], 422);
            }

            if ($project->status === 'ready_for_qa') {
                $project->status = 'qa';
                $project->updated_by = $this->user_id;
                $project->save();
            }

            $packages = PrgWorkPackage::query()
                ->where('project_id', $project->id)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('sequence')
                ->get();

            $packageIds = $packages->pluck('id');
            $assigneeIds = $packages->pluck('assignee_karyawan_id')->filter()->unique();
            $names = $assigneeIds->isEmpty()
                ? collect()
                : MasterKaryawan::query()->whereIn('id', $assigneeIds)->pluck('nama_lengkap', 'id');

            $minutesByPkg = [];
            if ($packageIds->isNotEmpty()) {
                $timeRows = PrgTimeLog::query()
                    ->whereIn('work_package_id', $packageIds)
                    ->selectRaw('work_package_id, log_type, SUM(COALESCE(duration_minutes, 0)) as total_minutes')
                    ->groupBy('work_package_id', 'log_type')
                    ->get();
                foreach ($timeRows as $row) {
                    $minutesByPkg[(int) $row->work_package_id][(string) $row->log_type] = (int) $row->total_minutes;
                }
            }

            $latestQa = $packageIds->isEmpty()
                ? collect()
                : PrgPackageQa::query()
                    ->whereIn('work_package_id', $packageIds)
                    ->orderByDesc('id')
                    ->get()
                    ->unique('work_package_id')
                    ->keyBy('work_package_id');

            $packagesOut = $packages->map(function (PrgWorkPackage $pkg) use ($names, $minutesByPkg, $latestQa) {
                $pid = (int) $pkg->id;
                $qa = $latestQa->get($pkg->id);
                $dev = (int) ($minutesByPkg[$pid]['dev'] ?? 0);
                $test = (int) ($minutesByPkg[$pid]['test'] ?? 0);

                return [
                    'id' => $pkg->id,
                    'code' => $pkg->code,
                    'title' => $pkg->title,
                    'status' => $pkg->status,
                    'sequence' => (int) $pkg->sequence,
                    'assignee_name' => $pkg->assignee_karyawan_id
                        ? ($names[$pkg->assignee_karyawan_id] ?? '-')
                        : 'Belum assign',
                    'planned_hours' => $pkg->planned_hours,
                    'dev_minutes' => $dev,
                    'test_minutes' => $test,
                    'handoff_note' => $pkg->handoff_note,
                    'last_test' => $qa ? [
                        'result' => $qa->result,
                        'notes' => $qa->notes,
                    ] : null,
                ];
            });

            $target = $project->target_done;
            $targetYmd = $target instanceof \DateTimeInterface
                ? $target->format('Y-m-d')
                : ($target ? substr((string) $target, 0, 10) : null);

            return response()->json([
                'can_submit' => true,
                'data' => [
                    'project' => [
                        'id' => $project->id,
                        'code' => $project->code,
                        'title' => $project->title,
                        'project_type' => $project->project_type,
                        'status' => $project->status,
                        'priority' => $project->priority,
                        'target_done' => $targetYmd,
                        'planned_hours' => $project->planned_hours,
                        'actual_hours' => $project->actual_hours,
                        'business_summary' => $project->business_summary,
                        'acceptance_criteria' => $project->acceptance_criteria,
                        'skip_release_checklist' => (bool) $project->skip_release_checklist,
                        'release_channels' => $project->release_channels ?? [],
                    ],
                    'packages' => $packagesOut,
                    'summary' => [
                        'packages_total' => $packages->count(),
                        'packages_done' => $packages->where('status', 'done')->count(),
                    ],
                ],
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function submit(Request $request)
    {
        try {
            $this->ensureItProgramming();

            $project = PrgProject::find($request->project_id);
            if (!$project) {
                return response()->json(['message' => 'Project tidak ditemukan'], 404);
            }
            if ($blocked = $this->frozenProjectMessage($project)) {
                return response()->json(['message' => $blocked], 422);
            }

            if (!in_array($project->status, ['ready_for_qa', 'qa'], true)) {
                return response()->json(['message' => 'Status project tidak valid untuk QA Gate'], 422);
            }

            $passed = filter_var($request->input('passed', false), FILTER_VALIDATE_BOOLEAN);
            $mode = $request->input('mode', 'in_app');
            if (!in_array($mode, ['in_app', 'external', 'uat'], true)) {
                $mode = 'in_app';
            }
            $notes = $request->input('notes');
            $uatName = $request->input('uat_signoff_name');

            $attachmentPath = null;
            if ($request->hasFile('attachment')) {
                $file = $request->file('attachment');
                $ext = strtolower((string) $file->getClientOriginalExtension());
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'pdf', 'webp'], true)) {
                    return response()->json(['message' => 'Lampiran hanya jpg, png, pdf, atau webp'], 422);
                }
                $folder = public_path('uploads/prg-qa-gate');
                if (!is_dir($folder) && !mkdir($folder, 0755, true) && !is_dir($folder)) {
                    return response()->json(['message' => 'Gagal membuat folder lampiran'], 500);
                }
                $fileName = 'qa-' . $project->id . '-' . date('YmdHis') . '.' . $ext;
                if (!$file->move($folder, $fileName)) {
                    return response()->json(['message' => 'Gagal menyimpan lampiran'], 500);
                }
                $attachmentPath = 'uploads/prg-qa-gate/' . $fileName;
            }

            if (!$passed) {
                $packageIds = $this->parseIdList($request->input('rework_package_ids', []));
                if (count($packageIds) < 1) {
                    return response()->json(['message' => 'Pilih minimal satu paket untuk rework'], 422);
                }
                if (trim((string) $notes) === '') {
                    return response()->json(['message' => 'Isi catatan QA agar staff tahu apa yang harus diperbaiki'], 422);
                }
                $this->workflow->reopenPackagesForRework(
                    $project->id,
                    $packageIds,
                    $notes,
                    $this->user_id,
                    $attachmentPath
                );

                return response()->json([
                    'success' => true,
                    'message' => 'Rework dikirim. Staff melihat catatan QA di My Tasks.',
                    'rework_count' => count($packageIds),
                ]);
            }

            $openCount = PrgWorkPackage::query()
                ->where('project_id', $project->id)
                ->where('is_active', true)
                ->where('status', '!=', 'done')
                ->count();
            if ($openCount > 0) {
                return response()->json([
                    'message' => 'Masih ada paket yang belum done. Kirim rework dulu, atau pastikan semua paket selesai.',
                ], 422);
            }

            PrgQaGate::query()
                ->where('project_id', $project->id)
                ->where('is_active', true)
                ->update(['is_active' => false]);

            PrgQaGate::create([
                'project_id' => $project->id,
                'tested_by' => $this->user_id,
                'mode' => $mode,
                'result' => 'passed',
                'notes' => $notes,
                'attachment_path' => $attachmentPath,
                'uat_signoff_name' => $mode === 'uat' ? $uatName : null,
                'tested_at' => Carbon::now(),
                'is_active' => true,
            ]);

            $project->status = 'done';
            $project->updated_by = $this->user_id;
            $project->save();

            $this->workflow->logActivity($project->id, null, 'qa_gate_passed', ['mode' => $mode], $this->user_id);

            return response()->json([
                'success' => true,
                'message' => 'QA Gate lulus. Project siap rilis — belum live.',
                'next' => $this->needsReleaseChecklist($project) ? 'release_checklist' : null,
                'project_id' => $project->id,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    private function parseIdList($raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : preg_split('/[,\s]+/', $raw);
        }
        if (!is_array($raw)) {
            $raw = [$raw];
        }

        return array_values(array_unique(array_filter(array_map('intval', $raw))));
    }

    private function needsReleaseChecklist(PrgProject $project): bool
    {
        if ($project->skip_release_checklist) {
            return false;
        }
        $channels = PrgReleaseChannelCatalog::sanitize($project->release_channels ?? []);
        if (PrgReleaseChannelCatalog::skipsRelease($channels)) {
            return false;
        }

        return true;
    }
}
