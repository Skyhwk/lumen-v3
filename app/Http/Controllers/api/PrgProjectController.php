<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\api\Concerns\PrgProjectAccess;
use App\Models\MasterKaryawan;
use App\Models\PrgActivityLog;
use App\Models\PrgProject;
use App\Models\PrgQaGate;
use App\Models\PrgTimeLog;
use App\Models\PrgWorkPackage;
use App\Models\TicketProgramming;
use App\Services\PrgProjectNotifier;
use App\Services\PrgProjectWorkflowService;
use App\Services\PrgReleaseChannelCatalog;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Yajra\DataTables\DataTables;

class PrgProjectController extends Controller
{
    use PrgProjectAccess;

    /** @var PrgProjectWorkflowService */
    protected $workflow;

    public function __construct(Request $request, PrgProjectWorkflowService $workflow)
    {
        parent::__construct($request);
        $this->workflow = $workflow;
    }

    /** @var array<string, string[]> */
    private const BACKLOG_TAB_STATUSES = [
        'not_started' => ['draft', 'ready'],
        'in_progress' => ['in_progress', 'on_hold'],
        'uat' => ['ready_for_qa', 'qa'],
        'ready_release' => ['done'],
        'finished' => ['released', 'closed', 'cancelled'],
    ];

    private function applyBacklogVisibilityScope($query): void
    {
        if (!$this->isProgrammingSpv() && $this->user_id) {
            $query->where(function ($q) {
                $q->where('manager_karyawan_id', $this->user_id)
                    ->orWhere('spv_karyawan_id', $this->user_id)
                    ->orWhereIn('id', function ($sub) {
                        $sub->select('project_id')
                            ->from('prg_work_packages')
                            ->where('assignee_karyawan_id', $this->user_id)
                            ->where('is_active', true);
                    });
            });
        }
    }

    public function backlogTabCounts(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();

            $query = PrgProject::query()->where('is_active', true);
            $this->applyBacklogVisibilityScope($query);

            $byStatus = $query
                ->selectRaw('status, COUNT(*) as aggregate')
                ->groupBy('status')
                ->pluck('aggregate', 'status');

            $counts = [];
            foreach (self::BACKLOG_TAB_STATUSES as $tabKey => $statuses) {
                $total = 0;
                foreach ($statuses as $status) {
                    $total += (int) ($byStatus[$status] ?? 0);
                }
                $counts[$tabKey] = $total;
            }

            return response()->json([
                'success' => true,
                'counts' => $counts,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function index(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();

            $query = PrgProject::query()
                ->where('is_active', true)
                ->select([
                    'id',
                    'code',
                    'title',
                    'project_type',
                    'status',
                    'priority',
                    'process_owner_divisi',
                    'target_done',
                    'manager_karyawan_id',
                    'spv_karyawan_id',
                    'linked_ticket_id',
                    'linked_menu_label',
                    'created_at',
                ])
                ->orderByDesc('id');

            $backlogTab = trim((string) $request->input('backlog_tab', ''));
            if ($backlogTab !== '' && isset(self::BACKLOG_TAB_STATUSES[$backlogTab])) {
                $query->whereIn('status', self::BACKLOG_TAB_STATUSES[$backlogTab]);
            }

            $this->applyBacklogVisibilityScope($query);

            return DataTables::of($query)
                ->addColumn('packages_count', function (PrgProject $row) {
                    return PrgWorkPackage::query()
                        ->where('project_id', $row->id)
                        ->where('is_active', true)
                        ->count();
                })
                ->addColumn('manager_name', function (PrgProject $row) {
                    return MasterKaryawan::where('id', $row->manager_karyawan_id)->value('nama_lengkap') ?? '-';
                })
                ->addColumn('ticket_label', function (PrgProject $row) {
                    if (!$row->linked_ticket_id) {
                        return '';
                    }
                    if ($row->linked_menu_label) {
                        return $row->linked_menu_label;
                    }
                    $summary = $this->ticketSummary($row->linked_ticket_id);

                    return $summary['nomor_ticket'] ?? '';
                })
                ->editColumn('target_done', function (PrgProject $row) {
                    return $row->target_done ? Carbon::parse($row->target_done)->format('Y-m-d') : '-';
                })
                ->editColumn('created_at', function (PrgProject $row) {
                    return $row->created_at ? Carbon::parse($row->created_at)->format('Y-m-d H:i') : '-';
                })
                ->make(true);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => $th->getMessage(),
            ], 500);
        }
    }

    public function options(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();

            $rows = PrgProject::query()
                ->where('is_active', true)
                ->whereNotIn('status', ['cancelled', 'closed'])
                ->orderByDesc('id')
                ->get(['id', 'code', 'title', 'status']);

            return response()->json(['data' => $rows]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function show(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();
            $project = PrgProject::with(['packages' => function ($q) {
                $q->where('is_active', true)->orderBy('sort_order')->orderBy('sequence');
            }])->find($request->id);

            if (!$project) {
                return response()->json(['message' => 'Project tidak ditemukan'], 404);
            }

            $withOverview = filter_var($request->input('with_overview', false), FILTER_VALIDATE_BOOLEAN);
            if ($withOverview) {
                if (!$this->canViewProjectDetail($project)) {
                    return response()->json(['message' => 'Tidak berwenang melihat detail project'], 403);
                }

                return response()->json([
                    'success' => true,
                    'data' => $this->composeDetailOverview($project),
                ]);
            }

            $payload = $project->toArray();
            $payload['linked_ticket'] = $this->ticketSummary($project->linked_ticket_id);

            return response()->json(['data' => $payload]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function searchTickets(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();
            if (!Schema::hasTable('ticket_programming')) {
                return response()->json(['data' => [], 'pagination' => ['more' => false]]);
            }

            $search = trim((string) $request->input('search', ''));
            $page = max(1, (int) $request->input('page', 1));
            $perPage = 15;

            $query = TicketProgramming::query()
                ->where('is_active', true)
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', '!=', 'VOID');
                });

            if ($search !== '') {
                $like = '%' . $search . '%';
                $query->where(function ($q) use ($like) {
                    $q->where('nomor_ticket', 'like', $like)
                        ->orWhere('nama_menu', 'like', $like)
                        ->orWhere('request_by', 'like', $like);
                });
            }

            $rows = $query
                ->orderByDesc('id')
                ->skip(($page - 1) * $perPage)
                ->take($perPage + 1)
                ->get(['id', 'nomor_ticket', 'nama_menu', 'status', 'kategori', 'request_by']);

            $hasMore = $rows->count() > $perPage;
            $data = $rows->take($perPage)->map(function ($row) {
                return [
                    'id' => $row->id,
                    'nomor_ticket' => $row->nomor_ticket,
                    'nama_menu' => $row->nama_menu,
                    'status' => $row->status,
                    'request_by' => $row->request_by,
                    'label' => trim($row->nomor_ticket . ' — ' . $row->nama_menu),
                ];
            })->values();

            return response()->json([
                'data' => $data,
                'pagination' => ['more' => $hasMore],
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function store(Request $request)
    {
        try {
            $this->ensureItProgramming();
            if (!$this->canCharterProject()) {
                return response()->json(['message' => 'Hanya Manager atau SPV yang dapat membuat charter project'], 403);
            }

            $this->normalizeOptionalCharterInput($request);
            $validator = Validator::make($request->all(), [
                'title' => 'required|string|max:255',
                'project_type' => 'required|in:feature,enhancement,bugfix,hotfix,tech_debt,chore',
                'priority' => 'nullable|in:low,normal,high,critical',
                'business_summary' => 'nullable|string',
                'business_flow' => 'nullable|string',
                'acceptance_criteria' => 'nullable|string',
                'technical_notes' => 'nullable|string',
                'process_owner_divisi' => 'nullable|string|max:120',
                'process_owner_name' => 'nullable|string|max:120',
                'release_channels' => 'nullable|array',
                'target_start' => 'nullable|date',
                'target_done' => 'nullable|date',
                'linked_ticket_id' => 'nullable|integer',
                'linked_menu_label' => 'nullable|string|max:120',
                'planned_hours' => 'nullable|numeric',
            ]);

            if ($validator->fails()) {
                return response()->json(['message' => $validator->errors()->first()], 422);
            }

            $data = $validator->validated();
            $data['release_channels'] = PrgReleaseChannelCatalog::sanitize(
                $request->input('release_channels', $data['release_channels'] ?? [])
            );
            $isManagerCharter = $this->isProgrammingManager();
            $managerId = $isManagerCharter
                ? (int) $this->user_id
                : $this->resolveProgrammingManagerKaryawanId();
            $spvId = $isManagerCharter ? null : (int) $this->user_id;

            $project = PrgProject::create(array_merge($data, [
                'code' => $this->workflow->generateProjectCode(),
                'status' => 'ready',
                'priority' => $data['priority'] ?? 'normal',
                'manager_karyawan_id' => $managerId,
                'spv_karyawan_id' => $spvId,
                'release_channels' => $data['release_channels'] ?? [],
                'created_by' => $this->user_id,
                'updated_by' => $this->user_id,
            ]));

            $this->applyLinkedTicketSnapshot($project);
            $project->save();

            $event = $spvId ? 'project_charter_spv' : 'project_created';
            $payload = $spvId ? ['sponsor_manager_id' => $managerId] : null;
            $this->workflow->logActivity($project->id, null, $event, $payload, $this->user_id);
            app(PrgProjectNotifier::class)->notifyProjectReady($project, $this->user_id);

            return response()->json([
                'success' => true,
                'message' => 'Charter dibuat (siap pecah Work Packages & assign staff)',
                'data' => $project,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function update(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();
            $project = PrgProject::find($request->id);
            if (!$project) {
                return response()->json(['message' => 'Project tidak ditemukan'], 404);
            }

            if (!$this->canEditProjectCharter($project)) {
                return response()->json(['message' => 'Tidak berwenang mengubah project ini'], 403);
            }

            if (!in_array($project->status, ['draft', 'ready', 'on_hold'], true)) {
                return response()->json(['message' => 'Project tidak dapat diubah pada status ini'], 422);
            }

            $this->normalizeOptionalCharterInput($request);

            $fillable = [
                'title', 'project_type', 'priority', 'business_summary', 'business_flow',
                'acceptance_criteria', 'technical_notes', 'process_owner_divisi', 'process_owner_name',
                'release_channels', 'target_start', 'target_done', 'linked_ticket_id', 'linked_menu_label', 'planned_hours',
            ];

            foreach ($fillable as $field) {
                if ($field === 'release_channels') {
                    continue;
                }
                if ($request->has($field)) {
                    $project->{$field} = $request->input($field);
                }
            }
            if ($request->exists('release_channels') || $request->has('release_channels')) {
                $project->release_channels = PrgReleaseChannelCatalog::sanitize(
                    $request->input('release_channels', [])
                );
            }
            $project->updated_by = $this->user_id;
            $this->applyLinkedTicketSnapshot($project);
            $project->save();

            return response()->json(['success' => true, 'message' => 'Project diperbarui', 'data' => $project]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    /** @deprecated Charter baru langsung `ready`; endpoint hanya untuk data lama berstatus draft */
    public function submitToSpv(Request $request)
    {
        try {
            $this->ensureItProgramming();
            $project = PrgProject::find($request->id);
            if (!$project || $project->status !== 'draft') {
                return response()->json(['message' => 'Project tidak valid untuk submit'], 422);
            }

            if (!$this->isProgrammingManager() && (int) $project->manager_karyawan_id !== (int) $this->user_id) {
                return response()->json(['message' => 'Submit ke SPV hanya dari Manager pemilik charter'], 403);
            }

            $project->status = 'ready';
            $project->updated_by = $this->user_id;
            $project->save();

            $this->workflow->logActivity($project->id, null, 'project_submitted', null, $this->user_id);

            return response()->json(['success' => true, 'message' => 'Status diperbarui ke ready']);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function approvePlanning(Request $request)
    {
        try {
            $this->ensureItProgramming();
            if (!$this->isProgrammingSpv()) {
                return response()->json(['message' => 'Hanya SPV/Manager yang dapat approve planning'], 403);
            }

            $project = PrgProject::find($request->id);
            if (!$project || !in_array($project->status, ['ready', 'draft'], true)) {
                return response()->json(['message' => 'Status project tidak valid'], 422);
            }

            $packageCount = PrgWorkPackage::where('project_id', $project->id)->where('is_active', true)->count();
            if ($packageCount < 1) {
                return response()->json(['message' => 'Tambahkan minimal satu work package terlebih dahulu'], 422);
            }

            $project->status = 'in_progress';
            $project->spv_karyawan_id = $this->user_id;
            $project->approved_for_planning_at = Carbon::now();
            $project->updated_by = $this->user_id;
            $project->save();

            $this->workflow->logActivity($project->id, null, 'project_planning_approved', null, $this->user_id);

            return response()->json(['success' => true, 'message' => 'Planning disetujui, project in progress']);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function closeProject(Request $request)
    {
        try {
            $this->ensureItProgramming();
            if (!$this->isProgrammingManager()) {
                return response()->json(['message' => 'Hanya Manager yang boleh menutup project'], 403);
            }

            $project = PrgProject::find($request->input('id') ?: $request->input('project_id'));
            if (!$project) {
                return response()->json(['message' => 'Project tidak ditemukan'], 404);
            }
            if ($project->status === 'closed') {
                return response()->json(['success' => true, 'message' => 'Project sudah ditutup']);
            }
            if ($project->status !== 'released') {
                return response()->json(['message' => 'Tutup project hanya setelah status Released'], 422);
            }

            $project->status = 'closed';
            $project->closed_at = Carbon::now();
            $project->updated_by = $this->user_id;
            $project->save();

            $this->workflow->logActivity($project->id, null, 'project_closed', null, $this->user_id);

            return response()->json(['success' => true, 'message' => 'Project ditutup (closed)']);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function hold(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();
            $project = PrgProject::find($request->input('id') ?: $request->input('project_id'));
            if (!$project) {
                return response()->json(['message' => 'Project tidak ditemukan'], 404);
            }
            if ($project->status === 'on_hold') {
                return response()->json(['success' => true, 'message' => 'Project sudah on hold']);
            }
            if (!in_array($project->status, ['ready', 'in_progress', 'ready_for_qa', 'qa'], true)) {
                return response()->json(['message' => 'Hold hanya untuk project yang masih berjalan / UAT'], 422);
            }

            $from = $project->status;
            $project->status = 'on_hold';
            $project->updated_by = $this->user_id;
            $project->save();
            $this->workflow->freezeOpenTimeLogsForProject($project->id, $this->user_id);

            $this->workflow->logActivity($project->id, null, 'project_held', [
                'from_status' => $from,
                'reason' => trim((string) $request->input('reason', '')) ?: null,
            ], $this->user_id);

            return response()->json(['success' => true, 'message' => 'Project ditahan (on hold)', 'status' => 'on_hold']);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function resume(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();
            $project = PrgProject::find($request->input('id') ?: $request->input('project_id'));
            if (!$project) {
                return response()->json(['message' => 'Project tidak ditemukan'], 404);
            }
            if ($project->status !== 'on_hold') {
                return response()->json(['message' => 'Hanya project on hold yang bisa di-resume'], 422);
            }

            $next = $this->statusAfterResume($project);
            $project->status = $next;
            $project->updated_by = $this->user_id;
            $project->save();

            $this->workflow->logActivity($project->id, null, 'project_resumed', [
                'to_status' => $next,
            ], $this->user_id);

            return response()->json([
                'success' => true,
                'message' => 'Project dilanjutkan',
                'status' => $next,
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function cancel(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();
            $project = PrgProject::find($request->input('id') ?: $request->input('project_id'));
            if (!$project) {
                return response()->json(['message' => 'Project tidak ditemukan'], 404);
            }
            if ($project->status === 'cancelled') {
                return response()->json(['success' => true, 'message' => 'Project sudah dibatalkan']);
            }
            if (in_array($project->status, ['released', 'closed'], true)) {
                return response()->json(['message' => 'Project yang sudah released tidak bisa dibatalkan'], 422);
            }

            $reason = trim((string) $request->input('reason', ''));
            if ($reason === '') {
                return response()->json(['message' => 'Alasan pembatalan wajib diisi'], 422);
            }

            $from = $project->status;
            $project->status = 'cancelled';
            $project->updated_by = $this->user_id;
            $project->save();
            $this->workflow->freezeOpenTimeLogsForProject($project->id, $this->user_id);

            $this->workflow->logActivity($project->id, null, 'project_cancelled', [
                'from_status' => $from,
                'reason' => $reason,
            ], $this->user_id);

            return response()->json(['success' => true, 'message' => 'Project dibatalkan', 'status' => 'cancelled']);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    private function statusAfterResume(PrgProject $project): string
    {
        $log = PrgActivityLog::query()
            ->where('project_id', $project->id)
            ->where('event', 'project_held')
            ->orderByDesc('id')
            ->first();
        $from = '';
        if ($log && is_array($log->payload)) {
            $from = (string) ($log->payload['from_status'] ?? '');
        }
        if (in_array($from, ['ready', 'in_progress', 'ready_for_qa', 'qa'], true)) {
            return $from;
        }

        return 'in_progress';
    }

    public function activityTimeline(Request $request)
    {
        try {
            $this->ensureItProgramming();
            $projectId = (int) $request->input('project_id');
            if ($projectId < 1) {
                return response()->json(['message' => 'project_id wajib'], 422);
            }

            $limit = min(100, max(10, (int) $request->input('limit', 30)));
            $orderAsc = filter_var($request->input('order_asc', false), FILTER_VALIDATE_BOOLEAN);

            $logs = PrgActivityLog::query()
                ->where('project_id', $projectId)
                ->orderBy('id', $orderAsc ? 'asc' : 'desc')
                ->limit($limit)
                ->get();

            return response()->json([
                'success' => true,
                'data' => $this->mapActivityLogs($logs),
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function detailOverview(Request $request)
    {
        try {
            $this->ensureProjectLeadAccess();
            $projectId = (int) $request->input('id', $request->input('project_id'));
            if ($projectId < 1) {
                return response()->json(['message' => 'id project wajib'], 422);
            }

            $project = PrgProject::query()->where('is_active', true)->find($projectId);
            if (!$project) {
                return response()->json(['message' => 'Project tidak ditemukan'], 404);
            }

            if (!$this->canViewProjectDetail($project)) {
                return response()->json(['message' => 'Tidak berwenang melihat detail project'], 403);
            }

            return response()->json([
                'success' => true,
                'data' => $this->composeDetailOverview($project),
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    private function composeDetailOverview(PrgProject $project): array
    {
        $projectId = (int) $project->id;

        $packages = PrgWorkPackage::query()
                ->where('project_id', $projectId)
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->orderBy('sequence')
                ->get();

            $assigneeIds = $packages->pluck('assignee_karyawan_id')->filter()->unique()->values();
            $peopleIds = $assigneeIds
                ->merge([$project->manager_karyawan_id, $project->spv_karyawan_id])
                ->filter()
                ->unique();
            $people = $this->pluckKaryawanNames($peopleIds);

            $packageIds = $packages->pluck('id');
            $timeByPackage = [];
            if ($packageIds->isNotEmpty() && Schema::hasTable('prg_time_logs')) {
                $timeRows = PrgTimeLog::query()
                    ->whereIn('work_package_id', $packageIds)
                    ->selectRaw('work_package_id, log_type, SUM(COALESCE(duration_minutes, 0)) as total_minutes')
                    ->groupBy('work_package_id', 'log_type')
                    ->get();

                foreach ($timeRows as $tr) {
                    $pid = (int) $tr->work_package_id;
                    $type = (string) $tr->log_type;
                    $timeByPackage[$pid][$type] = (int) $tr->total_minutes;
                }

                $openLogs = PrgTimeLog::query()
                    ->whereIn('work_package_id', $packageIds)
                    ->whereNull('ended_at')
                    ->get(['work_package_id', 'log_type', 'started_at']);
                foreach ($openLogs as $open) {
                    $pid = (int) $open->work_package_id;
                    $extra = max(0, Carbon::parse($open->started_at)->diffInMinutes(Carbon::now()));
                    $type = (string) $open->log_type;
                    $timeByPackage[$pid][$type] = ($timeByPackage[$pid][$type] ?? 0) + $extra;
                }
            }

            $packagesOut = [];
            $staffAgg = [];
            $packageCodeById = $packages->pluck('code', 'id');

            foreach ($packages as $pkg) {
                $pid = (int) $pkg->id;
                $devLogged = (int) ($timeByPackage[$pid]['dev'] ?? 0);
                $testLogged = (int) ($timeByPackage[$pid]['test'] ?? 0);
                $devSpan = $this->minutesBetween($pkg->dev_started_at, $pkg->dev_finished_at);
                $testSpan = $this->minutesBetween($pkg->test_started_at, $pkg->test_finished_at);
                $assigneeName = $pkg->assignee_karyawan_id
                    ? ($people[$pkg->assignee_karyawan_id] ?? '-')
                    : 'Belum di-assign';

                $packagesOut[] = [
                    'id' => $pkg->id,
                    'code' => $pkg->code,
                    'title' => $pkg->title,
                    'status' => $pkg->status,
                    'sequence' => (int) $pkg->sequence,
                    'assignee_karyawan_id' => $pkg->assignee_karyawan_id,
                    'assignee_name' => $assigneeName,
                    'depends_on_package_id' => $pkg->depends_on_package_id,
                    'depends_on_code' => $pkg->depends_on_package_id
                        ? ($packageCodeById[$pkg->depends_on_package_id] ?? null)
                        : null,
                    'planned_hours' => $pkg->planned_hours,
                    'created_at' => $this->fmtDateTime($pkg->created_at),
                    'dev_started_at' => $this->fmtDateTime($pkg->dev_started_at),
                    'dev_finished_at' => $this->fmtDateTime($pkg->dev_finished_at),
                    'test_started_at' => $this->fmtDateTime($pkg->test_started_at),
                    'test_finished_at' => $this->fmtDateTime($pkg->test_finished_at),
                    'dev_minutes_logged' => $devLogged,
                    'test_minutes_logged' => $testLogged,
                    'dev_minutes_span' => $devSpan,
                    'test_minutes_span' => $testSpan,
                    'total_minutes_logged' => $devLogged + $testLogged,
                ];

                $staffKey = (string) ($pkg->assignee_karyawan_id ?: 'unassigned');
                if (!isset($staffAgg[$staffKey])) {
                    $staffAgg[$staffKey] = [
                        'assignee_karyawan_id' => $pkg->assignee_karyawan_id,
                        'assignee_name' => $assigneeName,
                        'packages_count' => 0,
                        'packages_done' => 0,
                        'dev_minutes' => 0,
                        'test_minutes' => 0,
                        'total_minutes' => 0,
                    ];
                }
                $staffAgg[$staffKey]['packages_count']++;
                if ($pkg->status === 'done') {
                    $staffAgg[$staffKey]['packages_done']++;
                }
                $staffAgg[$staffKey]['dev_minutes'] += $devLogged;
                $staffAgg[$staffKey]['test_minutes'] += $testLogged;
                $staffAgg[$staffKey]['total_minutes'] += $devLogged + $testLogged;
            }

            $firstPkgAt = $packages->min('created_at');
            $firstDevAt = $packages->min('dev_started_at');
            $allPkgDoneAt = $packages->isNotEmpty() && $packages->every(function ($p) {
                return $p->status === 'done';
            })
                ? $packages->max('test_finished_at')
                : null;

            $qaGate = Schema::hasTable('prg_qa_gates')
                ? PrgQaGate::query()
                    ->where('project_id', $projectId)
                    ->orderByDesc('id')
                    ->first()
                : null;

            $pipeline = $this->buildProjectPipeline($project, $firstPkgAt, $firstDevAt, $allPkgDoneAt, $qaGate);

            $activityLogs = Schema::hasTable('prg_activity_logs')
                ? PrgActivityLog::query()
                    ->where('project_id', $projectId)
                    ->orderBy('id')
                    ->limit(80)
                    ->get()
                : collect();

            $createdAt = Carbon::parse($project->created_at);
            $leadEnd = $project->closed_at
                ? Carbon::parse($project->closed_at)
                : Carbon::now();

        return [
            'project' => [
                'id' => $project->id,
                'code' => $project->code,
                'title' => $project->title,
                'project_type' => $project->project_type,
                'status' => $project->status,
                'priority' => $project->priority,
                'process_owner_divisi' => $project->process_owner_divisi,
                'process_owner_name' => $project->process_owner_name,
                'target_done' => $project->target_done
                    ? Carbon::parse($project->target_done)->format('Y-m-d')
                    : null,
                'planned_hours' => $project->planned_hours,
                'actual_hours' => $project->actual_hours,
                'manager_name' => $people[$project->manager_karyawan_id] ?? '-',
                'spv_name' => $project->spv_karyawan_id
                    ? ($people[$project->spv_karyawan_id] ?? '-')
                    : '-',
                'created_at' => $this->fmtDateTime($project->created_at),
                'approved_for_planning_at' => $this->fmtDateTime($project->approved_for_planning_at),
                'business_summary' => $project->business_summary,
                'acceptance_criteria' => $project->acceptance_criteria,
                'linked_ticket_id' => $project->linked_ticket_id,
                'linked_menu_label' => $project->linked_menu_label,
                'linked_ticket' => $this->ticketSummary($project->linked_ticket_id),
            ],
            'summary' => [
                'packages_total' => $packages->count(),
                'packages_done' => $packages->where('status', 'done')->count(),
                'assignees_count' => $assigneeIds->count(),
                'lead_time_days' => max(0, $createdAt->diffInDays($leadEnd)),
                'planned_hours' => $project->planned_hours,
                'actual_hours' => $project->actual_hours,
            ],
            'pipeline' => $pipeline,
            'packages' => $packagesOut,
            'staff_summary' => array_values($staffAgg),
            'activity' => $this->mapActivityLogs($activityLogs),
        ];
    }

    private function pluckKaryawanNames($ids)
    {
        $idList = collect($ids)->filter()->unique()->values();
        if ($idList->isEmpty()) {
            return collect();
        }

        return MasterKaryawan::query()
            ->whereIn('id', $idList->all())
            ->pluck('nama_lengkap', 'id');
    }

    private function canViewProjectDetail(PrgProject $project): bool
    {
        if ($this->isProgrammingSpv()) {
            return true;
        }

        $uid = (int) $this->user_id;
        if ($uid < 1) {
            return false;
        }

        if ((int) $project->manager_karyawan_id === $uid) {
            return true;
        }

        if ((int) ($project->spv_karyawan_id ?? 0) === $uid) {
            return true;
        }

        return PrgWorkPackage::query()
            ->where('project_id', $project->id)
            ->where('is_active', true)
            ->where('assignee_karyawan_id', $uid)
            ->exists();
    }

    private function mapActivityLogs($logs): array
    {
        $actorIds = $logs->pluck('actor_karyawan_id')->filter()->unique();
        $actors = $this->pluckKaryawanNames($actorIds);

        return $logs->map(function (PrgActivityLog $row) use ($actors) {
            return [
                'id' => $row->id,
                'event' => $row->event,
                'payload' => $row->payload,
                'work_package_id' => $row->work_package_id,
                'actor_name' => $row->actor_karyawan_id
                    ? ($actors[$row->actor_karyawan_id] ?? '-')
                    : 'System',
                'created_at' => $this->fmtDateTime($row->created_at),
            ];
        })->values()->all();
    }

    private function buildProjectPipeline(
        PrgProject $project,
        $firstPkgAt,
        $firstDevAt,
        $allPkgDoneAt,
        ?PrgQaGate $qaGate
    ): array {
        $steps = [
            [
                'key' => 'charter',
                'label' => 'Charter',
                'at' => $this->fmtDateTime($project->created_at),
                'done' => true,
            ],
            [
                'key' => 'packages',
                'label' => 'Pecah paket',
                'at' => $this->fmtDateTime($firstPkgAt),
                'done' => $firstPkgAt !== null,
            ],
            [
                'key' => 'in_progress',
                'label' => 'Mulai develop',
                'at' => $this->fmtDateTime($firstDevAt ?? $project->approved_for_planning_at),
                'done' => $firstDevAt !== null || in_array($project->status, ['in_progress', 'ready_for_qa', 'qa', 'done', 'released', 'closed'], true),
            ],
            [
                'key' => 'ready_for_qa',
                'label' => 'Siap QA',
                'at' => $this->fmtDateTime($allPkgDoneAt),
                'done' => in_array($project->status, ['ready_for_qa', 'qa', 'done', 'released', 'closed'], true),
            ],
            [
                'key' => 'qa',
                'label' => 'QA Gate',
                'at' => $qaGate && $qaGate->tested_at
                    ? $this->fmtDateTime($qaGate->tested_at)
                    : ($qaGate ? 'Menunggu' : '-'),
                'done' => $qaGate && in_array($qaGate->result, ['passed', 'failed', 'waived'], true),
            ],
            [
                'key' => 'ready_release',
                'label' => 'Siap rilis',
                'at' => $qaGate && $qaGate->result === 'passed'
                    ? $this->fmtDateTime($qaGate->tested_at)
                    : (in_array($project->status, ['done', 'released', 'closed'], true)
                        ? $this->fmtDateTime($project->updated_at)
                        : '-'),
                'done' => in_array($project->status, ['done', 'released', 'closed'], true),
            ],
            [
                'key' => 'released',
                'label' => 'Released',
                'at' => in_array($project->status, ['released', 'closed'], true)
                    ? $this->fmtDateTime($project->closed_at ?: $project->updated_at)
                    : '-',
                'done' => in_array($project->status, ['released', 'closed'], true),
            ],
        ];

        $prevAt = null;
        foreach ($steps as &$step) {
            $step['gap_minutes'] = null;
            $step['gap_label'] = null;
            if ($prevAt && $step['done'] && $step['at'] && $step['at'] !== '-' && $step['at'] !== 'Menunggu') {
                try {
                    $cur = Carbon::parse($step['at']);
                    $gap = max(0, $prevAt->diffInMinutes($cur));
                    $step['gap_minutes'] = $gap;
                    $step['gap_label'] = $this->formatDurationMinutes($gap);
                } catch (\Throwable $e) {
                    // ignore parse error
                }
            }
            if ($step['done'] && $step['at'] && $step['at'] !== '-' && $step['at'] !== 'Menunggu') {
                try {
                    $prevAt = Carbon::parse($step['at']);
                } catch (\Throwable $e) {
                    $prevAt = null;
                }
            }
        }
        unset($step);

        return $steps;
    }

    private function normalizeOptionalCharterInput(Request $request): void
    {
        $nullable = [
            'target_start',
            'target_done',
            'linked_ticket_id',
            'linked_menu_label',
            'process_owner_divisi',
            'process_owner_name',
            'planned_hours',
            'business_summary',
            'business_flow',
            'acceptance_criteria',
            'technical_notes',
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

        $this->normalizeLinkedTicketInput($request);
    }

    private function normalizeLinkedTicketInput(Request $request): void
    {
        if (!$request->exists('linked_ticket_id')) {
            return;
        }

        $raw = $request->input('linked_ticket_id');
        if ($raw === '' || $raw === null) {
            $request->merge([
                'linked_ticket_id' => null,
                'linked_menu_label' => null,
            ]);

            return;
        }

        $id = (int) $raw;
        $request->merge(['linked_ticket_id' => $id > 0 ? $id : null]);
        if ($id < 1) {
            $request->merge(['linked_menu_label' => null]);
        }
    }

    private function applyLinkedTicketSnapshot(PrgProject $project): void
    {
        $ticketId = (int) ($project->linked_ticket_id ?? 0);
        if ($ticketId < 1) {
            $project->linked_ticket_id = null;
            $project->linked_menu_label = null;

            return;
        }

        $summary = $this->ticketSummary($ticketId);
        if (!$summary) {
            $project->linked_ticket_id = null;
            $project->linked_menu_label = null;

            return;
        }

        $label = trim(($summary['nomor_ticket'] ?? '') . ' — ' . ($summary['nama_menu'] ?? ''));
        if ($label === '—' || $label === '') {
            $label = (string) ($summary['nomor_ticket'] ?? '');
        }

        $project->linked_ticket_id = $ticketId;
        $project->linked_menu_label = mb_substr($label, 0, 120);
    }

    private function ticketSummary($ticketId): ?array
    {
        $id = (int) $ticketId;
        if ($id < 1 || !Schema::hasTable('ticket_programming')) {
            return null;
        }

        $row = TicketProgramming::query()->find($id, [
            'id',
            'nomor_ticket',
            'nama_menu',
            'status',
            'kategori',
            'request_by',
        ]);
        if (!$row) {
            return null;
        }

        return [
            'id' => $row->id,
            'nomor_ticket' => $row->nomor_ticket,
            'nama_menu' => $row->nama_menu,
            'status' => $row->status,
            'request_by' => $row->request_by,
            'label' => trim($row->nomor_ticket . ' — ' . $row->nama_menu),
        ];
    }

    private function fmtDateTime($value): ?string
    {
        if (!$value) {
            return null;
        }

        return Carbon::parse($value)->format('Y-m-d H:i');
    }

    private function minutesBetween($start, $end): ?int
    {
        if (!$start || !$end) {
            return null;
        }

        return max(0, Carbon::parse($start)->diffInMinutes(Carbon::parse($end)));
    }

    private function formatDurationMinutes(int $minutes): string
    {
        if ($minutes < 1) {
            return '< 1 menit';
        }
        if ($minutes < 60) {
            return $minutes . ' menit';
        }

        $hours = intdiv($minutes, 60);
        $mins = $minutes % 60;
        if ($mins === 0) {
            return $hours . ' jam';
        }

        return $hours . 'j ' . $mins . 'm';
    }
}