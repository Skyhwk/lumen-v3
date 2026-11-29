<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\api\Concerns\PrgProjectAccess;
use App\Models\MasterKaryawan;
use App\Models\PrgProject;
use App\Models\PrgPackageQa;
use App\Models\PrgTimeLog;
use App\Models\PrgWorkPackage;
use App\Services\PrgProjectNotifier;
use App\Services\PrgProjectRules;
use App\Services\PrgProjectWorkflowService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Yajra\DataTables\DataTables;

class PrgWorkPackageController extends Controller
{
    use PrgProjectAccess;

    protected $workflow;

    public function __construct(Request $request, PrgProjectWorkflowService $workflow)
    {
        parent::__construct($request);
        $this->workflow = $workflow;
    }

    public function indexByProject(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();
            $projectId = (int) $request->input('project_id');
            if ($projectId < 1) {
                return response()->json(['message' => 'project_id wajib'], 422);
            }

            $query = PrgWorkPackage::query()
                ->where('project_id', $projectId)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('sequence');

            $depLabels = [];

            return DataTables::of($query)
                ->addColumn('assignee_name', function (PrgWorkPackage $row) {
                    if (!$row->assignee_karyawan_id) {
                        return '-';
                    }

                    return MasterKaryawan::where('id', $row->assignee_karyawan_id)->value('nama_lengkap') ?? '-';
                })
                ->addColumn('depends_on_label', function (PrgWorkPackage $row) use (&$depLabels) {
                    $depId = (int) ($row->depends_on_package_id ?? 0);
                    if ($depId < 1) {
                        return 'Paralel';
                    }
                    if (!isset($depLabels[$depId])) {
                        $dep = PrgWorkPackage::query()->find($depId, ['code', 'title']);
                        $depLabels[$depId] = $dep
                            ? ('Setelah ' . $dep->code)
                            : '—';
                    }

                    return $depLabels[$depId];
                })
                ->editColumn('planned_start', fn (PrgWorkPackage $row) => $this->ymd($row->planned_start))
                ->editColumn('planned_end', fn (PrgWorkPackage $row) => $this->ymd($row->planned_end))
                ->make(true);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function show(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();
            $pkg = PrgWorkPackage::query()
                ->where('is_active', true)
                ->find($request->id);

            if (!$pkg) {
                return response()->json(['message' => 'Work package tidak ditemukan'], 404);
            }

            $data = $pkg->toArray();
            $data['planned_start'] = $this->ymd($pkg->planned_start);
            $data['planned_end'] = $this->ymd($pkg->planned_end);
            $data['assignee_name'] = $pkg->assignee_karyawan_id
                ? MasterKaryawan::query()->where('id', $pkg->assignee_karyawan_id)->value('nama_lengkap')
                : null;
            $data['depends_on'] = $this->dependencySummary($pkg);

            return response()->json(['data' => $data]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function myTasks(Request $request)
    {
        try {
            $this->ensureItProgramming();
            if (!$this->user_id) {
                return response()->json(['message' => 'User tidak valid'], 401);
            }

            $query = PrgWorkPackage::query()
                ->where('is_active', true)
                ->where('assignee_karyawan_id', $this->user_id)
                ->whereNotIn('status', ['done'])
                ->with(['project:id,code,title,status'])
                ->orderByDesc('updated_at');

            return DataTables::of($query)
                ->addColumn('project_code', fn (PrgWorkPackage $row) => $row->project->code ?? '-')
                ->addColumn('project_title', fn (PrgWorkPackage $row) => $row->project->title ?? '-')
                ->addColumn('project_status', fn (PrgWorkPackage $row) => $row->project->status ?? '-')
                ->make(true);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function myTaskList(Request $request)
    {
        try {
            $this->ensureItProgramming();
            if (!$this->user_id) {
                return response()->json(['message' => 'User tidak valid'], 401);
            }

            $query = PrgWorkPackage::query()
                ->where('is_active', true)
                ->where('assignee_karyawan_id', $this->user_id)
                ->with(['project:id,code,title,status,priority'])
                ->orderByRaw("FIELD(status, 'rework', 'in_dev', 'in_test', 'todo', 'done')")
                ->orderBy('planned_end')
                ->orderBy('sequence');

            if (!$request->boolean('include_done')) {
                $query->where('status', '!=', 'done');
            }

            $rows = $query->get();
            $depIds = $rows->pluck('depends_on_package_id')->filter()->unique()->values()->all();
            $deps = $depIds
                ? PrgWorkPackage::query()
                    ->whereIn('id', $depIds)
                    ->get(['id', 'code', 'title', 'status'])
                    ->keyBy('id')
                : collect();
            $packageIds = $rows->pluck('id')->filter()->all() ?: [0];
            $openLogs = PrgTimeLog::query()
                ->whereIn('work_package_id', $packageIds)
                ->whereNull('ended_at')
                ->orderByDesc('id')
                ->get()
                ->keyBy('work_package_id');
            $latestQa = PrgPackageQa::query()
                ->whereIn('work_package_id', $packageIds)
                ->orderByDesc('id')
                ->get()
                ->unique('work_package_id')
                ->keyBy('work_package_id');

            $data = $rows->map(function (PrgWorkPackage $pkg) use ($openLogs, $latestQa, $deps) {
                $log = $openLogs->get($pkg->id);
                $project = $pkg->project;
                $qa = $latestQa->get($pkg->id);
                $depId = (int) ($pkg->depends_on_package_id ?? 0);
                $dep = $depId > 0 ? $deps->get($depId) : null;
                $blockedByDependency = !PrgProjectRules::isDependencySatisfied(
                    $depId > 0 ? $depId : null,
                    $dep->status ?? null
                );

                return [
                    'id' => $pkg->id,
                    'code' => $pkg->code,
                    'title' => $pkg->title,
                    'status' => $pkg->status,
                    'description' => $pkg->description,
                    'technical_flow' => $pkg->technical_flow,
                    'test_checklist' => $pkg->test_checklist,
                    'planned_start' => $this->ymd($pkg->planned_start),
                    'planned_end' => $this->ymd($pkg->planned_end),
                    'planned_hours' => $pkg->planned_hours,
                    'handoff_note' => $pkg->handoff_note,
                    'dev_started_at' => $pkg->dev_started_at,
                    'test_started_at' => $pkg->test_started_at,
                    'project' => [
                        'id' => $project->id ?? null,
                        'code' => $project->code ?? '-',
                        'title' => $project->title ?? '-',
                        'status' => $project->status ?? '-',
                    ],
                    'open_log' => $log ? [
                        'id' => $log->id,
                        'log_type' => $log->log_type,
                        'started_at' => $log->started_at,
                    ] : null,
                    'last_test' => $qa ? [
                        'result' => $qa->result,
                        'notes' => $qa->notes,
                    ] : null,
                    'depends_on_package_id' => $depId > 0 ? $depId : null,
                    'depends_on' => $dep ? [
                        'id' => $dep->id,
                        'code' => $dep->code,
                        'title' => $dep->title,
                        'status' => $dep->status,
                    ] : null,
                    'blocked_by_dependency' => $blockedByDependency,
                ];
            });

            return response()->json(['data' => $data]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function store(Request $request)
    {
        try {
            $this->ensureItProgramming();
            if (!$this->isProgrammingSpv()) {
                return response()->json(['message' => 'Hanya SPV/Manager'], 403);
            }

            $this->normalizePackageOptionalInput($request);
            $validator = Validator::make($request->all(), [
                'project_id' => 'required|integer',
                'title' => 'required|string|max:255',
                'description' => 'nullable|string',
                'technical_flow' => 'nullable|string',
                'test_checklist' => 'nullable|string',
                'assignee_karyawan_id' => 'nullable|integer',
                'depends_on_package_id' => 'nullable|integer',
                'planned_start' => 'nullable|date',
                'planned_end' => 'nullable|date',
                'planned_hours' => 'nullable|numeric',
                'sequence' => 'nullable|integer|min:1',
            ]);

            if ($validator->fails()) {
                return response()->json(['message' => $validator->errors()->first()], 422);
            }

            $data = $validator->validated();
            $project = PrgProject::find($data['project_id']);
            if (!$project) {
                return response()->json(['message' => 'Project tidak ditemukan'], 404);
            }
            if ($blocked = $this->frozenProjectMessage($project)) {
                return response()->json(['message' => $blocked], 422);
            }

            $dependsOn = $this->resolveDependsOn($project->id, $data['depends_on_package_id'] ?? null, null);
            if (is_string($dependsOn)) {
                return response()->json(['message' => $dependsOn], 422);
            }

            $pkg = PrgWorkPackage::create([
                'project_id' => $project->id,
                'code' => $this->workflow->generatePackageCode($project->id),
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'technical_flow' => $data['technical_flow'] ?? null,
                'test_checklist' => $data['test_checklist'] ?? null,
                'sequence' => $data['sequence'] ?? 1,
                'sort_order' => $data['sequence'] ?? 1,
                'depends_on_package_id' => $dependsOn,
                'assignee_karyawan_id' => $data['assignee_karyawan_id'] ?? null,
                'planned_start' => !empty($data['planned_start']) ? $data['planned_start'] : null,
                'planned_end' => !empty($data['planned_end']) ? $data['planned_end'] : null,
                'planned_hours' => $data['planned_hours'] ?? null,
                'status' => 'todo',
                'created_by' => $this->user_id,
                'updated_by' => $this->user_id,
            ]);

            $this->workflow->markProjectInProgressIfNeeded($project->id, $this->user_id);
            $this->workflow->logActivity($project->id, $pkg->id, 'package_created', null, $this->user_id);
            if ($pkg->assignee_karyawan_id) {
                app(PrgProjectNotifier::class)->notifyPackageAssigned($project, $pkg, $this->user_id);
            }

            return response()->json(['success' => true, 'data' => $pkg]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function assign(Request $request)
    {
        try {
            $this->ensureItProgramming();
            if (!$this->isProgrammingSpv()) {
                return response()->json(['message' => 'Hanya SPV/Manager'], 403);
            }

            $pkg = PrgWorkPackage::find($request->id);
            if (!$pkg) {
                return response()->json(['message' => 'Work package tidak ditemukan'], 404);
            }
            if ($blocked = $this->frozenProjectMessage(PrgProject::find($pkg->project_id))) {
                return response()->json(['message' => $blocked], 422);
            }

            $pkg->assignee_karyawan_id = $request->input('assignee_karyawan_id');
            $pkg->updated_by = $this->user_id;
            $pkg->save();

            $this->workflow->logActivity($pkg->project_id, $pkg->id, 'package_assigned', [
                'assignee_karyawan_id' => $pkg->assignee_karyawan_id,
            ], $this->user_id);
            $project = PrgProject::find($pkg->project_id);
            if ($project) {
                app(PrgProjectNotifier::class)->notifyPackageAssigned($project, $pkg, $this->user_id);
            }

            return response()->json(['success' => true, 'message' => 'Assignee diperbarui']);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function update(Request $request)
    {
        try {
            $this->ensureItProgramming();
            if (!$this->isProgrammingSpv()) {
                return response()->json(['message' => 'Hanya SPV/Manager'], 403);
            }

            $pkg = PrgWorkPackage::query()->where('is_active', true)->find($request->id);
            if (!$pkg) {
                return response()->json(['message' => 'Work package tidak ditemukan'], 404);
            }
            if ($blocked = $this->frozenProjectMessage(PrgProject::find($pkg->project_id))) {
                return response()->json(['message' => $blocked], 422);
            }

            if (!in_array($pkg->status, ['todo', 'rework'], true)) {
                return response()->json([
                    'message' => 'Paket hanya bisa diubah saat status todo atau rework',
                ], 422);
            }

            $this->normalizePackageOptionalInput($request);
            $validator = Validator::make($request->all(), [
                'title' => 'required|string|max:255',
                'description' => 'nullable|string',
                'technical_flow' => 'nullable|string',
                'test_checklist' => 'nullable|string',
                'assignee_karyawan_id' => 'nullable|integer',
                'depends_on_package_id' => 'nullable|integer',
                'planned_start' => 'nullable|date',
                'planned_end' => 'nullable|date',
                'planned_hours' => 'nullable|numeric',
                'sequence' => 'nullable|integer|min:1',
            ]);

            if ($validator->fails()) {
                return response()->json(['message' => $validator->errors()->first()], 422);
            }

            $data = $validator->validated();
            $dependsOn = $this->resolveDependsOn($pkg->project_id, $data['depends_on_package_id'] ?? null, (int) $pkg->id);
            if (is_string($dependsOn)) {
                return response()->json(['message' => $dependsOn], 422);
            }

            $prevAssignee = (int) ($pkg->assignee_karyawan_id ?? 0);

            $pkg->title = $data['title'];
            $pkg->description = $data['description'] ?? null;
            $pkg->technical_flow = $data['technical_flow'] ?? null;
            $pkg->test_checklist = $data['test_checklist'] ?? null;
            $pkg->sequence = $data['sequence'] ?? $pkg->sequence;
            $pkg->sort_order = $data['sequence'] ?? $pkg->sort_order;
            $pkg->depends_on_package_id = $dependsOn;
            $pkg->assignee_karyawan_id = $data['assignee_karyawan_id'] ?? null;
            $pkg->planned_start = !empty($data['planned_start']) ? $data['planned_start'] : null;
            $pkg->planned_end = !empty($data['planned_end']) ? $data['planned_end'] : null;
            $pkg->planned_hours = $data['planned_hours'] ?? null;
            $pkg->updated_by = $this->user_id;
            $pkg->save();

            $nextAssignee = (int) ($pkg->assignee_karyawan_id ?? 0);
            if ($prevAssignee !== $nextAssignee) {
                $this->workflow->logActivity($pkg->project_id, $pkg->id, 'package_assigned', [
                    'assignee_karyawan_id' => $pkg->assignee_karyawan_id,
                ], $this->user_id);
                if ($nextAssignee > 0) {
                    $project = PrgProject::find($pkg->project_id);
                    if ($project) {
                        app(PrgProjectNotifier::class)->notifyPackageAssigned($project, $pkg, $this->user_id);
                    }
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Work package diperbarui',
                'data' => $pkg,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function destroy(Request $request)
    {
        try {
            $this->ensureItProgramming();
            if (!$this->isProgrammingSpv()) {
                return response()->json(['message' => 'Hanya SPV/Manager'], 403);
            }

            $pkg = PrgWorkPackage::find($request->id);
            if (!$pkg || $pkg->status !== 'todo') {
                return response()->json(['message' => 'Hanya paket berstatus todo yang bisa dihapus'], 422);
            }
            if ($blocked = $this->frozenProjectMessage(PrgProject::find($pkg->project_id))) {
                return response()->json(['message' => $blocked], 422);
            }

            PrgWorkPackage::query()
                ->where('depends_on_package_id', $pkg->id)
                ->update(['depends_on_package_id' => null]);

            $pkg->is_active = false;
            $pkg->updated_by = $this->user_id;
            $pkg->save();

            return response()->json(['success' => true, 'message' => 'Work package dihapus']);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function boardData(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();

            $activeProjectStatuses = ['ready', 'in_progress', 'ready_for_qa', 'qa', 'on_hold'];
            $projectId = (int) $request->input('project_id');

            $query = PrgWorkPackage::query()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('sequence');

            $projectMeta = null;
            if ($projectId > 0) {
                $projectMeta = PrgProject::query()
                    ->where('is_active', true)
                    ->find($projectId, ['id', 'code', 'title', 'status']);
                if (!$projectMeta) {
                    return response()->json(['message' => 'Project tidak ditemukan'], 404);
                }
                $query->where('project_id', $projectId);
            } else {
                $query->whereIn('project_id', function ($sub) use ($activeProjectStatuses) {
                    $sub->select('id')
                        ->from('prg_projects')
                        ->where('is_active', true)
                        ->whereIn('status', $activeProjectStatuses);
                });
            }

            $assigneeId = $request->input('assignee_karyawan_id');
            if ($assigneeId !== null && $assigneeId !== '') {
                $query->where('assignee_karyawan_id', (int) $assigneeId);
            }

            $excludeDone = filter_var($request->input('exclude_done', false), FILTER_VALIDATE_BOOLEAN);
            if ($excludeDone) {
                $query->where('status', '!=', 'done');
            }

            $rows = $query->get([
                'id',
                'project_id',
                'code',
                'title',
                'status',
                'assignee_karyawan_id',
                'depends_on_package_id',
                'planned_end',
                'planned_hours',
                'sequence',
                'handoff_note',
            ]);

            $projectMap = PrgProject::query()
                ->whereIn('id', $rows->pluck('project_id')->unique()->filter())
                ->get(['id', 'code', 'title', 'status'])
                ->keyBy('id');

            $names = MasterKaryawan::query()
                ->whereIn('id', $rows->pluck('assignee_karyawan_id')->filter()->unique())
                ->pluck('nama_lengkap', 'id');

            $openLogs = [];
            $pkgIds = $rows->pluck('id')->all();
            if ($pkgIds) {
                $openRows = PrgTimeLog::query()
                    ->whereIn('work_package_id', $pkgIds)
                    ->whereNull('ended_at')
                    ->orderByDesc('id')
                    ->get(['work_package_id', 'log_type', 'started_at']);
                foreach ($openRows as $log) {
                    $pid = (int) $log->work_package_id;
                    if (!isset($openLogs[$pid])) {
                        $openLogs[$pid] = [
                            'log_type' => $log->log_type,
                            'started_at' => $log->started_at,
                        ];
                    }
                }
            }

            $depIds = $rows->pluck('depends_on_package_id')->filter()->unique();
            $depMap = $depIds->isEmpty()
                ? collect()
                : PrgWorkPackage::query()
                    ->whereIn('id', $depIds)
                    ->get(['id', 'code', 'title', 'status'])
                    ->keyBy('id');

            $today = date('Y-m-d');
            $data = $rows->map(function (PrgWorkPackage $row) use ($names, $projectMap, $openLogs, $today, $depMap) {
                $plannedEnd = $this->ymd($row->planned_end);
                $overdue = $plannedEnd
                    && $plannedEnd < $today
                    && $row->status !== 'done';
                $project = $projectMap->get($row->project_id);
                $depId = (int) ($row->depends_on_package_id ?? 0);
                $dep = $depId > 0 ? $depMap->get($depId) : null;
                $blockedByDependency = $row->status !== 'done' && !PrgProjectRules::isDependencySatisfied(
                    $depId > 0 ? $depId : null,
                    $dep->status ?? null
                );

                return [
                    'id' => $row->id,
                    'project_id' => $row->project_id,
                    'project_code' => $project->code ?? null,
                    'project_title' => $project->title ?? null,
                    'project_status' => $project->status ?? null,
                    'code' => $row->code,
                    'title' => $row->title,
                    'status' => $row->status,
                    'assignee_karyawan_id' => $row->assignee_karyawan_id,
                    'assignee_name' => $row->assignee_karyawan_id
                        ? ($names[$row->assignee_karyawan_id] ?? '-')
                        : 'Belum assign',
                    'planned_end' => $plannedEnd,
                    'planned_hours' => $row->planned_hours,
                    'sequence' => $row->sequence,
                    'overdue' => $overdue,
                    'depends_on_package_id' => $depId > 0 ? $depId : null,
                    'depends_on_code' => $dep->code ?? null,
                    'blocked_by_dependency' => $blockedByDependency,
                    'handoff_preview' => $row->status === 'rework' ? $this->plainPreview($row->handoff_note) : null,
                    'open_log' => $openLogs[(int) $row->id] ?? null,
                ];
            })->values();

            $summary = [
                'total' => $data->count(),
                'rework' => $data->where('status', 'rework')->count(),
                'todo' => $data->where('status', 'todo')->count(),
                'in_dev' => $data->where('status', 'in_dev')->count(),
                'in_test' => $data->where('status', 'in_test')->count(),
                'done' => $data->where('status', 'done')->count(),
                'overdue' => $data->where('overdue', true)->count(),
                'unassigned' => $data->filter(fn ($row) => empty($row['assignee_karyawan_id']))->count(),
            ];

            return response()->json([
                'success' => true,
                'data' => $data,
                'summary' => $summary,
                'project' => $projectMeta ? [
                    'id' => $projectMeta->id,
                    'code' => $projectMeta->code,
                    'title' => $projectMeta->title,
                    'status' => $projectMeta->status,
                ] : null,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function optionsByProject(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();
            $projectId = (int) $request->input('project_id');
            if ($projectId < 1) {
                return response()->json(['message' => 'project_id wajib'], 422);
            }

            $excludeId = (int) $request->input('exclude_id');
            $query = PrgWorkPackage::query()
                ->where('project_id', $projectId)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('sequence');
            if ($excludeId > 0) {
                $query->where('id', '!=', $excludeId);
            }

            $rows = $query->get(['id', 'code', 'title', 'status'])->map(function (PrgWorkPackage $row) {
                return [
                    'id' => $row->id,
                    'code' => $row->code,
                    'title' => $row->title,
                    'status' => $row->status,
                    'label' => $row->code . ' — ' . $row->title,
                ];
            })->values();

            return response()->json(['data' => $rows]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function programmingStaffOptions(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();

            $rows = $this->programmingTeamQuery()
                ->orderBy('nama_lengkap')
                ->get(['id', 'nama_lengkap', 'grade']);

            return response()->json(['data' => $rows]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    private function plainPreview($html, int $max = 120): ?string
    {
        $text = trim(html_entity_decode(strip_tags((string) $html), ENT_QUOTES, 'UTF-8'));
        $text = preg_replace('/\s+/', ' ', $text) ?? '';
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > $max) {
            return mb_substr($text, 0, $max - 1) . '…';
        }

        return $text;
    }

    private function normalizePackageOptionalInput(Request $request): void
    {
        $nullable = [
            'assignee_karyawan_id',
            'depends_on_package_id',
            'planned_start',
            'planned_end',
            'planned_hours',
        ];
        $patch = [];
        foreach ($nullable as $field) {
            if (!$request->exists($field)) {
                continue;
            }
            $raw = $request->input($field);
            if ($raw === '' || $raw === null) {
                $patch[$field] = null;
            }
        }
        if ($patch) {
            $request->merge($patch);
        }
    }

    /**
     * @return int|null|string null = paralel, int = id prasyarat, string = pesan error
     */
    private function resolveDependsOn(int $projectId, $rawId, ?int $selfId)
    {
        $id = (int) $rawId;
        if ($id < 1) {
            return null;
        }
        if ($selfId && $id === (int) $selfId) {
            return 'Paket tidak bisa menunggu dirinya sendiri';
        }

        $dep = PrgWorkPackage::query()
            ->where('is_active', true)
            ->where('project_id', $projectId)
            ->find($id);
        if (!$dep) {
            return 'Paket prasyarat harus dari project yang sama';
        }
        if ($selfId && $this->wouldCreateDependencyCycle($projectId, (int) $selfId, $id)) {
            return 'Urutan paket membentuk siklus. Pilih prasyarat lain, atau biarkan paralel.';
        }

        return $id;
    }

    private function wouldCreateDependencyCycle(int $projectId, int $fromId, int $dependsOnId): bool
    {
        $seen = [];
        $current = $dependsOnId;
        while ($current > 0) {
            if ($current === $fromId) {
                return true;
            }
            if (isset($seen[$current])) {
                return true;
            }
            $seen[$current] = true;
            $current = (int) PrgWorkPackage::query()
                ->where('project_id', $projectId)
                ->where('is_active', true)
                ->where('id', $current)
                ->value('depends_on_package_id');
        }

        return false;
    }

    private function dependencySummary(PrgWorkPackage $pkg): ?array
    {
        $depId = (int) ($pkg->depends_on_package_id ?? 0);
        if ($depId < 1) {
            return null;
        }
        $dep = PrgWorkPackage::query()->find($depId, ['id', 'code', 'title', 'status']);
        if (!$dep) {
            return null;
        }

        return [
            'id' => $dep->id,
            'code' => $dep->code,
            'title' => $dep->title,
            'status' => $dep->status,
        ];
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
}