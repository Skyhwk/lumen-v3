<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\api\Concerns\PrgProjectAccess;
use App\Models\PrgProject;
use App\Models\PrgReleaseChecklist;
use App\Services\PrgProjectNotifier;
use App\Services\PrgProjectWorkflowService;
use App\Services\PrgReleaseChannelCatalog;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PrgReleaseChecklistController extends Controller
{
    use PrgProjectAccess;

    protected $workflow;

    public function __construct(Request $request, PrgProjectWorkflowService $workflow)
    {
        parent::__construct($request);
        $this->workflow = $workflow;
    }

    public function queueList(Request $request)
    {
        try {
            $this->ensureItProgramming();

            $includeReleased = filter_var($request->input('include_released', false), FILTER_VALIDATE_BOOLEAN);
            $statuses = $includeReleased ? ['done', 'released'] : ['done'];

            $projects = PrgProject::query()
                ->where('is_active', true)
                ->whereIn('status', $statuses)
                ->orderByRaw("FIELD(status, 'done', 'released')")
                ->orderByDesc('updated_at')
                ->get([
                    'id',
                    'code',
                    'title',
                    'project_type',
                    'status',
                    'priority',
                    'skip_release_checklist',
                    'release_channels',
                    'updated_at',
                ]);

            $this->pruneUnplannedRows($projects);

            $ids = $projects->pluck('id');
            $rows = $ids->isEmpty()
                ? collect()
                : PrgReleaseChecklist::query()
                    ->whereIn('project_id', $ids)
                    ->get(['id', 'project_id', 'channel', 'is_done', 'is_required']);

            $grouped = $rows->groupBy('project_id');

            $data = $projects->map(function (PrgProject $project) use ($grouped) {
                $items = $grouped->get($project->id, collect());
                $channels = $items->map(function ($row) {
                    return [
                        'channel' => $row->channel,
                        'label' => PrgReleaseChannelCatalog::label($row->channel),
                        'is_done' => (bool) $row->is_done,
                        'is_required' => (bool) $row->is_required,
                        'marker_only' => PrgReleaseChannelCatalog::isMarkerOnly($row->channel),
                    ];
                })->values();

                return [
                    'id' => $project->id,
                    'code' => $project->code,
                    'title' => $project->title,
                    'project_type' => $project->project_type,
                    'status' => $project->status,
                    'priority' => $project->priority,
                    'skip_release_checklist' => (bool) $project->skip_release_checklist,
                    'channels_total' => $items->count(),
                    'channels_done' => $items->where('is_done', true)->count(),
                    'pending_required' => $items->where('is_required', true)->where('is_done', false)->count(),
                    'channels' => $channels,
                    'updated_at' => $project->updated_at,
                ];
            });

            return response()->json([
                'data' => $data,
                'can_manage' => true,
                'can_finalize' => $this->isProgrammingSpv(),
                'is_manager' => $this->isProgrammingManager(),
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function indexByProject(Request $request)
    {
        try {
            $this->ensureItProgramming();
            $projectId = (int) $request->input('project_id');
            if ($projectId < 1) {
                return response()->json(['message' => 'project_id wajib'], 422);
            }

            $project = PrgProject::find($projectId);
            if (!$project) {
                return response()->json(['message' => 'Project tidak ditemukan'], 404);
            }

            if (in_array($project->status, ['done', 'released'], true)) {
                $this->pruneUnplannedRows(collect([$project]));
                $this->ensureChecklistRows($project);
            }

            $items = PrgReleaseChecklist::query()
                ->where('project_id', $projectId)
                ->get();

            $order = array_flip(PrgReleaseChannelCatalog::keys());
            $items = $items->sortBy(function ($row) use ($order) {
                return $order[$row->channel] ?? 999;
            })->values();

            $present = $items->pluck('channel')->all();
            $available = [];
            foreach (PrgReleaseChannelCatalog::all() as $key => $meta) {
                if ($key === 'none' || in_array($key, $present, true)) {
                    continue;
                }
                $available[] = $this->channelPublicMeta($key, $meta);
            }

            return response()->json([
                'success' => true,
                'project' => $this->projectPayload($project),
                'data' => $items->map(function (PrgReleaseChecklist $item) {
                    return $this->itemPayload($item);
                })->values(),
                'available_channels' => $available,
                'can_manage' => true,
                'can_finalize' => $this->isProgrammingSpv(),
                'is_manager' => $this->isProgrammingManager(),
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function generateDefaults(Request $request)
    {
        try {
            $this->ensureItProgramming();

            $project = PrgProject::find($request->input('project_id'));
            if (!$project) {
                return response()->json(['message' => 'Project tidak ditemukan'], 404);
            }

            if (!in_array($project->status, ['done', 'released'], true)) {
                return response()->json(['message' => 'Checklist rilis hanya untuk project yang sudah lulus QA (siap rilis, belum live)'], 422);
            }

            $created = $this->ensureChecklistRows($project, true);
            $message = $created < 1
                ? 'Checklist sudah ada, atau belum ada aplikasi yang dipilih'
                : 'Checklist aplikasi dibuat';

            return response()->json(['success' => true, 'message' => $message]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function addChannel(Request $request)
    {
        try {
            $this->ensureItProgramming();

            $project = PrgProject::find($request->input('project_id'));
            if (!$project) {
                return response()->json(['message' => 'Project tidak ditemukan'], 404);
            }
            if ($project->status === 'released') {
                return response()->json(['message' => 'Project sudah released'], 422);
            }
            if (!in_array($project->status, ['done', 'released'], true)) {
                return response()->json(['message' => 'Pilih aplikasi rilis setelah project lulus QA Gate'], 422);
            }

            $parsed = PrgReleaseChannelCatalog::sanitize([$request->input('channel')]);
            if (count($parsed) !== 1 || ($parsed[0] ?? null) === 'none') {
                return response()->json(['message' => 'Aplikasi tidak dikenali'], 422);
            }
            $channel = $parsed[0];

            $current = PrgReleaseChannelCatalog::sanitize($project->release_channels ?? []);
            $current = array_values(array_filter($current, fn ($c) => $c !== 'none'));
            if (!in_array($channel, $current, true)) {
                $current[] = $channel;
            }
            $project->release_channels = $current;
            $project->skip_release_checklist = false;
            $project->updated_by = $this->user_id;
            $project->save();

            $exists = PrgReleaseChecklist::query()
                ->where('project_id', $project->id)
                ->where('channel', $channel)
                ->exists();

            if (!$exists) {
                PrgReleaseChecklist::create([
                    'project_id' => $project->id,
                    'channel' => $channel,
                    'is_required' => true,
                    'is_done' => false,
                ]);
                $this->workflow->logActivity($project->id, null, 'release_channel_added', [
                    'channel' => $channel,
                ], $this->user_id);
            }

            return response()->json([
                'success' => true,
                'message' => PrgReleaseChannelCatalog::label($channel) . ' ditambahkan ke rilis',
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function removeChannel(Request $request)
    {
        try {
            $this->ensureItProgramming();

            $item = PrgReleaseChecklist::find($request->input('id'));
            if (!$item) {
                return response()->json(['message' => 'Item tidak ditemukan'], 404);
            }

            $project = PrgProject::find($item->project_id);
            if ($project && $project->status === 'released') {
                return response()->json(['message' => 'Project sudah released'], 422);
            }
            if ($item->is_done) {
                return response()->json(['message' => 'Buka tandaan rilis dulu sebelum menghapus aplikasi ini'], 422);
            }

            $channel = $item->channel;
            $projectId = (int) $item->project_id;
            $item->delete();

            if ($project) {
                $current = PrgReleaseChannelCatalog::sanitize($project->release_channels ?? []);
                $project->release_channels = array_values(array_filter($current, fn ($c) => $c !== $channel));
                $project->updated_by = $this->user_id;
                $project->save();
            }

            $this->workflow->logActivity($projectId, null, 'release_channel_removed', [
                'channel' => $channel,
            ], $this->user_id);

            return response()->json([
                'success' => true,
                'message' => PrgReleaseChannelCatalog::label($channel) . ' dihapus dari rilis',
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function toggleItem(Request $request)
    {
        try {
            $this->ensureItProgramming();

            $item = PrgReleaseChecklist::find($request->input('id'));
            if (!$item) {
                return response()->json(['message' => 'Item tidak ditemukan'], 404);
            }

            $project = PrgProject::find($item->project_id);
            if ($project && $project->status === 'released') {
                return response()->json(['message' => 'Project sudah released'], 422);
            }

            $isDone = filter_var($request->input('is_done', false), FILTER_VALIDATE_BOOLEAN);
            $item->is_done = $isDone;
            $item->release_note = $request->input('release_note');
            $item->version_tag = $request->input('version_tag');
            if ($isDone) {
                $item->done_by = $this->user_id;
                $item->done_at = Carbon::now();
            } else {
                $item->done_by = null;
                $item->done_at = null;
            }
            $item->save();

            return response()->json(['success' => true, 'message' => $isDone ? 'Aplikasi ditandai sudah rilis' : 'Tandaan rilis dibuka lagi']);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function deployChannel(Request $request)
    {
        try {
            $this->ensureItProgramming();

            $item = PrgReleaseChecklist::find($request->input('id'));
            if (!$item) {
                return response()->json(['message' => 'Item tidak ditemukan'], 404);
            }

            $project = PrgProject::find($item->project_id);
            if (!$project) {
                return response()->json(['message' => 'Project tidak ditemukan'], 404);
            }
            if ($project->status === 'released') {
                return response()->json(['message' => 'Project sudah released'], 422);
            }
            if ($project->status !== 'done') {
                return response()->json(['message' => 'Project harus lulus QA Gate dulu (siap rilis, belum live)'], 422);
            }
            if ($item->is_done) {
                return response()->json(['message' => 'Aplikasi ini sudah ditandai rilis'], 422);
            }

            $target = PrgReleaseChannelCatalog::deployTarget($item->channel);
            if (!$target) {
                return response()->json([
                    'message' => 'Aplikasi ini belum punya pipeline rilis otomatis. Deploy di server lalu tandai manual.',
                ], 422);
            }

            [$class, $method] = $target;
            $ctrl = new $class($request);
            $inner = $ctrl->{$method}($request);

            $status = method_exists($inner, 'getStatusCode') ? (int) $inner->getStatusCode() : 200;
            $payload = method_exists($inner, 'getData') ? (array) $inner->getData(true) : [];
            $ok = $status < 400 && (($payload['success'] ?? true) !== false);

            if (!$ok) {
                return $inner;
            }

            $note = trim((string) $request->input('release_note', ''));
            if ($note === '') {
                $note = (string) ($payload['message'] ?? 'Deploy via Release Checklist');
                if (!empty($payload['duration'])) {
                    $note .= ' (' . $payload['duration'] . ')';
                }
            }

            $item->is_done = true;
            $item->release_note = $note;
            $item->version_tag = $request->input('version_tag') ?: $item->version_tag;
            $item->done_by = $this->user_id;
            $item->done_at = Carbon::now();
            $item->save();

            $this->workflow->logActivity($project->id, null, 'release_channel_deployed', [
                'channel' => $item->channel,
                'duration' => $payload['duration'] ?? null,
            ], $this->user_id);

            return response()->json([
                'success' => true,
                'message' => $payload['message'] ?? (PrgReleaseChannelCatalog::label($item->channel) . ' berhasil dirilis'),
                'duration' => $payload['duration'] ?? null,
                'logs' => $payload['logs'] ?? [],
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function finalizeRelease(Request $request)
    {
        try {
            $this->ensureItProgramming();
            if (!$this->isProgrammingSpv()) {
                return response()->json(['message' => 'Hanya SPV/Manager'], 403);
            }

            $project = PrgProject::find($request->input('project_id'));
            if (!$project) {
                return response()->json(['message' => 'Project tidak ditemukan'], 404);
            }

            if ($project->status === 'released') {
                return response()->json(['success' => true, 'message' => 'Project sudah released']);
            }
            if ($project->status !== 'done') {
                return response()->json(['message' => 'Project harus lulus QA Gate dulu (siap rilis, belum live)'], 422);
            }

            if (!$project->skip_release_checklist) {
                $this->ensureChecklistRows($project);
                $pending = PrgReleaseChecklist::query()
                    ->where('project_id', $project->id)
                    ->where('is_required', true)
                    ->where('is_done', false)
                    ->count();
                if ($pending > 0) {
                    return response()->json([
                        'message' => "Masih ada {$pending} aplikasi wajib yang belum ditandai rilis",
                    ], 422);
                }
                $total = PrgReleaseChecklist::query()->where('project_id', $project->id)->count();
                $planned = PrgReleaseChannelCatalog::sanitize($project->release_channels ?? []);
                if ($total < 1 && !PrgReleaseChannelCatalog::skipsRelease($planned)) {
                    return response()->json([
                        'message' => 'Pilih minimal satu aplikasi yang ikut rilis, atau waive checklist (Manager)',
                    ], 422);
                }
            }

            $project->status = 'released';
            $project->updated_by = $this->user_id;
            $project->save();

            $this->workflow->logActivity($project->id, null, 'project_released', null, $this->user_id);
            app(PrgProjectNotifier::class)->notifyReleased($project, $this->user_id);

            return response()->json(['success' => true, 'message' => 'Project released']);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function waiveChecklist(Request $request)
    {
        try {
            $this->ensureItProgramming();
            if (!$this->isProgrammingManager()) {
                return response()->json(['message' => 'Hanya Manager yang boleh waive checklist'], 403);
            }

            $project = PrgProject::find($request->input('project_id'));
            if (!$project) {
                return response()->json(['message' => 'Project tidak ditemukan'], 404);
            }

            $project->skip_release_checklist = true;
            $project->updated_by = $this->user_id;
            $project->save();

            $this->workflow->logActivity($project->id, null, 'release_checklist_waived', null, $this->user_id);

            return response()->json(['success' => true, 'message' => 'Checklist di-waive. Bisa langsung finalize release.']);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    /**
     * Baris FE/BE dulu di-auto-isi jika charter kosong. Hapus sisa itu
     * kecuali aplikasi memang dipilih di charter / picker, atau sudah ditandai rilis.
     *
     * @param \Illuminate\Support\Collection<int, PrgProject> $projects
     */
    private function pruneUnplannedRows($projects): void
    {
        foreach ($projects as $project) {
            if (!$project || $project->status === 'released' || $project->skip_release_checklist) {
                continue;
            }

            $planned = PrgReleaseChannelCatalog::sanitize($project->release_channels ?? []);
            $query = PrgReleaseChecklist::query()
                ->where('project_id', $project->id)
                ->where('is_done', false);

            if (count($planned) < 1 || PrgReleaseChannelCatalog::skipsRelease($planned)) {
                $query->delete();
                continue;
            }

            $query->whereNotIn('channel', $planned)->delete();
        }
    }

    private function ensureChecklistRows(PrgProject $project, bool $log = false): int
    {
        if ($project->skip_release_checklist) {
            return 0;
        }

        $channels = PrgReleaseChannelCatalog::sanitize($project->release_channels ?? []);
        if (PrgReleaseChannelCatalog::skipsRelease($channels) || count($channels) < 1) {
            return 0;
        }

        $created = 0;

        DB::transaction(function () use ($project, $channels, &$created) {
            foreach ($channels as $channel) {
                $exists = PrgReleaseChecklist::query()
                    ->where('project_id', $project->id)
                    ->where('channel', $channel)
                    ->exists();
                if ($exists) {
                    continue;
                }
                PrgReleaseChecklist::create([
                    'project_id' => $project->id,
                    'channel' => $channel,
                    'is_required' => true,
                    'is_done' => false,
                ]);
                $created++;
            }
        });

        if ($log && $created > 0) {
            $this->workflow->logActivity($project->id, null, 'release_checklist_generated', [
                'channels' => $channels,
            ], $this->user_id);
        }

        return $created;
    }

    private function projectPayload(PrgProject $project): array
    {
        return [
            'id' => $project->id,
            'code' => $project->code,
            'title' => $project->title,
            'project_type' => $project->project_type,
            'status' => $project->status,
            'skip_release_checklist' => (bool) $project->skip_release_checklist,
            'release_channels' => PrgReleaseChannelCatalog::sanitize($project->release_channels ?? []),
        ];
    }

    private function itemPayload(PrgReleaseChecklist $item): array
    {
        $meta = PrgReleaseChannelCatalog::get($item->channel) ?: [];

        return array_merge($item->toArray(), $this->channelPublicMeta($item->channel, $meta));
    }

    private function channelPublicMeta(string $channel, array $meta): array
    {
        return [
            'channel' => $channel,
            'label' => $meta['label'] ?? $channel,
            'group' => $meta['group'] ?? '',
            'group_label' => PrgReleaseChannelCatalog::GROUPS[$meta['group'] ?? ''] ?? '',
            'icon' => $meta['icon'] ?? 'fa-cube',
            'legacy_menu' => $meta['legacy'] ?? '',
            'can_deploy' => PrgReleaseChannelCatalog::isDeployable($channel),
            'marker_only' => PrgReleaseChannelCatalog::isMarkerOnly($channel),
        ];
    }
}
