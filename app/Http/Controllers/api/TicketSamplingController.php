<?php

namespace App\Http\Controllers\api;

use App\Models\TicketSampling;
use App\Models\TicketSamplingConversation;
use App\Services\TicketSamplingConversationService;
use Illuminate\Support\Str;
use App\Models\MasterKaryawan;
use App\Http\Controllers\Controller;
use App\Models\QuotationKontrakH;
use App\Models\QuotationNonKontrak;
use App\Services\GetAtasan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Yajra\DataTables\Facades\DataTables;
use Carbon\Carbon;
use App\Services\Notification;
use App\Services\GetBawahan;

class TicketSamplingController extends Controller
{
    /**
     * Mapping akses Ticket Sampling setelah tim pindah ke Divisi Teknis (22).
     *
     * - FULL_ACCESS_DEPARTMENTS: lihat daftar penuh ticket aktif
     * - HANDLER_DEPARTMENT: aksi process/solve/pending/reject
     * - EXCLUDED_USER_IDS: akun pengecualian (tidak ikut full access / notif handler)
     * - FULL_ACCESS_USER_IDS: whitelist individu (Bima, Dedi, Suci, Puspa)
     */
    private const FULL_ACCESS_DEPARTMENTS = [14, 16, 22]; // legacy sampling/TA + TEKNIS
    private const HANDLER_DEPARTMENT = 22;
    private const EXCLUDED_USER_IDS = [10, 15, 93, 123];
    private const FULL_ACCESS_USER_IDS = [39, 127, 13, 96];
    private const PENDING_SOLVE_LIMIT = 10;
    private const APPROVAL_STATUSES = ['WAITING PROCESS', 'PENDING', 'REOPEN'];
    private const HANDLER_ACTION_STATUSES = [
        'process' => self::APPROVAL_STATUSES,
        'pending' => ['WAITING PROCESS', 'REOPEN'],
        'solve' => ['PROCESS'],
        'reject' => ['WAITING PROCESS', 'PROCESS', 'PENDING', 'REOPEN'],
    ];

    /**
     * @return array{department:int|null,is_full_access:bool,is_handler:bool,bawahan:array}
     */
    private function resolveAccessContext(Request $request): array
    {
        $karyawan = optional(optional($request->attributes->get('user'))->karyawan);
        $department = $karyawan->id_department ?? null;
        $userId = (int) $this->user_id;

        $isExcluded = in_array($userId, self::EXCLUDED_USER_IDS, true);
        $isWhitelisted = in_array($userId, self::FULL_ACCESS_USER_IDS, true);

        $isFullAccess = $isWhitelisted || (
            $department !== null
            && in_array((int) $department, self::FULL_ACCESS_DEPARTMENTS, true)
            && !$isExcluded
        );

        $isHandler = (int) $department === self::HANDLER_DEPARTMENT && !$isExcluded;

        $bawahan = [];
        if (!$isFullAccess) {
            $bawahan = GetBawahan::where('id', $userId)
                ->get()
                ->pluck('nama_lengkap')
                ->filter()
                ->values()
                ->toArray();
        }

        return [
            'department' => $department !== null ? (int) $department : null,
            'is_full_access' => $isFullAccess,
            'is_handler' => $isHandler,
            'bawahan' => $bawahan,
        ];
    }

    /** Penerima notifikasi Add/Process ke tim handler Ticket Sampling. */
    private function getHandlerRecipientIds(): array
    {
        return MasterKaryawan::query()
            ->where('is_active', true)
            ->where(function ($q) {
                $q->where(function ($inner) {
                    $inner->whereIn('id_department', self::FULL_ACCESS_DEPARTMENTS)
                        ->whereNotIn('id', self::EXCLUDED_USER_IDS);
                })->orWhereIn('id', self::FULL_ACCESS_USER_IDS);
            })
            ->pluck('id')
            ->unique()
            ->values()
            ->toArray();
    }

    private function categoryRequiresApproval(?string $category): bool
    {
        $key = strtolower(str_replace(' ', '_', trim((string) $category)));

        return $key !== '' && in_array($key, config('ticket_sampling.approval_categories', []), true);
    }

    private function needsAtasanApproval(TicketSampling $ticket): bool
    {
        return $this->categoryRequiresApproval($ticket->kategori)
            && empty($ticket->approved_by);
    }

    /**
     * Guard aksi handler (process/pending/solve/reject) sesuai status + scope jabatan.
     *
     * @return array{ok:bool,status?:int,message?:string,ticket?:TicketSampling,access?:array}
     */
    private function authorizeHandlerAction(Request $request, string $action, $ticketId): array
    {
        $access = $this->resolveAccessContext($request);
        if (!$access['is_handler']) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'Hanya tim Divisi Teknis yang berwenang menjalankan aksi ini.',
            ];
        }

        $ticket = TicketSampling::query()->lockForUpdate()->find($ticketId);
        if (!$ticket || !(bool) $ticket->is_active) {
            return [
                'ok' => false,
                'status' => 404,
                'message' => 'Ticket Sampling tidak ditemukan.',
            ];
        }

        $status = (string) $ticket->status;
        if (!in_array($status, self::HANDLER_ACTION_STATUSES[$action] ?? [], true)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => "Status ticket {$status} tidak memungkinkan aksi {$action}.",
            ];
        }

        if (!$this->canHandleTicket($ticket, $access, $action)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Ticket Sampling menunggu persetujuan atasan sebelum diproses.',
            ];
        }

        return [
            'ok' => true,
            'ticket' => $ticket,
            'access' => $access,
        ];
    }

    /**
     * Guard approve atasan: hanya atasan langsung hierarki requester, bukan handler, bukan orang luar.
     *
     * @return array{ok:bool,status?:int,message?:string,ticket?:TicketSampling}
     */
    private function authorizeAtasanApprove(Request $request, $ticketId): array
    {
        $access = $this->resolveAccessContext($request);
        if ($access['is_handler'] || $access['is_full_access']) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'Persetujuan Ticket Sampling hanya dapat dilakukan oleh atasan pembuat tiket.',
            ];
        }

        $ticket = TicketSampling::query()->lockForUpdate()->find($ticketId);
        if (!$ticket || !(bool) $ticket->is_active) {
            return [
                'ok' => false,
                'status' => 404,
                'message' => 'Ticket Sampling tidak ditemukan.',
            ];
        }

        if (!$this->categoryRequiresApproval($ticket->kategori)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Kategori Ticket Sampling ini tidak memerlukan persetujuan atasan.',
            ];
        }

        if (!empty($ticket->approved_by)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Ticket sudah disetujui sebelumnya.',
            ];
        }

        if (!in_array($ticket->status, self::APPROVAL_STATUSES, true)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Status Ticket Sampling ini tidak memungkinkan persetujuan atasan.',
            ];
        }

        $bawahan = $access['bawahan'];
        if (
            $this->karyawan === $ticket->created_by
            || !in_array($ticket->created_by, $bawahan, true)
        ) {
            return [
                'ok' => false,
                'status' => 403,
                'message' => 'Anda tidak berwenang menyetujui ticket ini (di luar cakupan bawahan).',
            ];
        }

        return [
            'ok' => true,
            'ticket' => $ticket,
        ];
    }

    private function baseTicketListQuery(array $access)
    {
        return TicketSampling::query()
            ->where('is_active', true)
            ->when(!$access['is_full_access'], function ($query) use ($access) {
                $query->whereIn('request_by', $access['bawahan']);
            });
    }

    private function applyStatusTabFilter($query, ?string $tab)
    {
        $statusesByTab = [
            'waiting_approval' => self::APPROVAL_STATUSES,
            'waiting_process' => ['WAITING PROCESS', 'REOPEN'],
            'process' => ['PROCESS', 'PENDING'],
            'solve' => ['SOLVE'],
            'done' => ['DONE'],
            'reject' => ['REJECT'],
        ];

        if (!isset($statusesByTab[$tab])) {
            return $query;
        }

        $query->whereIn('status', $statusesByTab[$tab]);
        $categories = array_filter(config('ticket_sampling.approval_categories', []));
        if ($tab === 'waiting_approval' || $tab === 'waiting_process' || $tab === 'process') {
            $category = DB::raw("LOWER(REPLACE(TRIM(COALESCE(kategori, '')), ' ', '_'))");

            if ($tab === 'waiting_approval') {
                $query->whereIn($category, $categories)
                    ->where(function ($approval) {
                        $approval->whereNull('approved_by')->orWhere('approved_by', '');
                    });
            } else {
                $query->where(function ($approval) use ($category, $categories, $tab) {
                    $approval->whereNotIn($category, $categories)
                        ->orWhere(function ($approved) {
                            $approved->whereNotNull('approved_by')->where('approved_by', '!=', '');
                        });
                    if ($tab === 'process') {
                        $approval->orWhere('status', 'PROCESS');
                    }
                });
            }
        }

        return $query;
    }

    private function readTicketDetails(TicketSampling $ticket): string
    {
        $filename = $ticket->filename;
        $path = public_path('ticket_sampling/' . basename((string) $filename));

        return $filename && is_file($path) ? (string) file_get_contents($path) : 'File not found';
    }

    private function canApproveTicket(TicketSampling $ticket, array $access): bool
    {
        return !$access['is_full_access']
            && !$access['is_handler']
            && in_array($ticket->created_by, $access['bawahan'], true)
            && $this->karyawan !== $ticket->created_by
            && $this->isAwaitingApproval($ticket);
    }

    private function isAwaitingApproval(TicketSampling $ticket): bool
    {
        return in_array($ticket->status, self::APPROVAL_STATUSES, true)
            && $this->needsAtasanApproval($ticket);
    }

    private function canHandleTicket(TicketSampling $ticket, array $access, string $action): bool
    {
        return $access['is_handler']
            && in_array($ticket->status, self::HANDLER_ACTION_STATUSES[$action] ?? [], true)
            && !$this->isAwaitingApproval($ticket);
    }

    public function index(Request $request)
    {
        $access = $this->resolveAccessContext($request);
        $tab = $request->input('status_tab');
        $query = $this->applyStatusTabFilter(
            $this->baseTicketListQuery($access),
            $tab
        )->addSelect(['unread_count' => TicketSamplingConversationService::unreadCountQuery((int) $this->user_id)])
            ->orderByDesc('id');

        $datatable = Datatables::of($query)
            ->addColumn('awaiting_approval', fn ($row) => $this->isAwaitingApproval($row))
            ->addColumn('can_approve', fn ($row) => $this->canApproveTicket($row, $access))
            ->addColumn('is_handler_dept', fn () => $access['is_handler']);

        if ($tab === null) {
            $datatable->addColumn('reff', fn ($row) => $this->readTicketDetails($row));
            foreach (['process', 'pending', 'solve', 'reject'] as $action) {
                $datatable->addColumn('can_' . $action, fn ($row) => $this->canHandleTicket($row, $access, $action));
            }
        }

        return $datatable->make(true);
    }

    public function tabCounts(Request $request)
    {
        $access = $this->resolveAccessContext($request);
        $counts = [];
        foreach (['waiting_approval', 'waiting_process', 'process', 'solve', 'done', 'reject'] as $tab) {
            $counts[$tab] = $this->applyStatusTabFilter($this->baseTicketListQuery($access), $tab)->count();
        }

        return response()->json(['success' => true, 'data' => $counts]);
    }

    public function show(Request $request)
    {
        $id = filter_var($request->input('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            return response()->json(['message' => 'ID Ticket Sampling wajib diisi.'], 422);
        }

        $access = $this->resolveAccessContext($request);
        $ticket = $this->baseTicketListQuery($access)->find($id);
        if (!$ticket) {
            return response()->json(['message' => 'Ticket Sampling tidak ditemukan'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $ticket->toArray() + [
                'reff' => $this->readTicketDetails($ticket),
                'awaiting_approval' => $this->isAwaitingApproval($ticket),
                'can_approve' => $this->canApproveTicket($ticket, $access),
                'is_handler_dept' => $access['is_handler'],
                'can_process' => $this->canHandleTicket($ticket, $access, 'process'),
                'can_pending' => $this->canHandleTicket($ticket, $access, 'pending'),
                'can_solve' => $this->canHandleTicket($ticket, $access, 'solve'),
                'can_reject' => $this->canHandleTicket($ticket, $access, 'reject'),
            ],
        ]);
    }

    private function pendingSolveResult(): array
    {
        $count = TicketSampling::where('created_by', $this->karyawan)
            ->where('status', 'SOLVE')
            ->where('is_active', true)
            ->count();
        $blocked = $count > self::PENDING_SOLVE_LIMIT;

        return [
            'success' => !$blocked,
            'count' => $count,
            'limit' => self::PENDING_SOLVE_LIMIT,
            'is_blocked' => $blocked,
            'message' => $blocked ? 'Terdapat lebih dari 10 ticket belum diselesaikan. Buka ticket berstatus Solve dan klik Done jika sudah selesai.' : null,
        ];
    }

    public function checkPendingSolveTickets(Request $request)
    {
        return response()->json(['success' => true] + $this->pendingSolveResult());
    }

    public function getAllMenu(Request $request)
    {
        $allType = [
            "perubahan Jadwal",
            "perubahan Team",
            "perubahan Kategori",
            "Split Jadwal",
            "Request Khusus"
        ];

        return response()->json([
            'success' => true,
            'data' => $allType,
            'message' => 'Available type data retrieved successfully',
        ], 200);
    }


    public function void(Request $request)
    {
        // dd($request->all());
        DB::beginTransaction();
        try {
            $data = TicketSampling::query()->lockForUpdate()->find($request->id);
            if (!$data || !$this->canManageRequesterTicket($request, $data, ['WAITING PROCESS', 'REJECT', 'REOPEN'])) {
                DB::rollBack();
                return response()->json(['message' => 'Ticket Sampling tidak dapat diubah pada status ini.'], 403);
            }
            $data->status = 'VOID';
            $data->void_by = $this->karyawan;
            $data->void_time = Carbon::now();
            $data->void_notes = $request->input('notes', $request->input('reason'));
            // $data->is_active = false;
            $message = 'Ticket Sampling telah di void';

            $data->save();

            if ($this->karyawan == $data->created_by) {
                Notification::whereIn('id', $this->getHandlerRecipientIds())
                    ->title('Ticket Sampling Update')
                    ->message($message . ' Oleh ' . $this->karyawan)
                    ->url('/request/ticket-sampling?ticket_id=' . $data->id)
                    ->send();
            } else {
                Notification::where('nama_lengkap', $data->created_by)
                    ->title('Ticket Sampling Update')
                    ->message($message . ' Oleh ' . $this->karyawan)
                    ->url('/request/ticket-sampling?ticket_id=' . $data->id)
                    ->send();
            }

            DB::commit();
            $this->publishTicketStatus($data);
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses void Ticket Sampling: ' . $th->getMessage()
            ], 500);
        }
    }

    // Done By Client
    public function approve(Request $request)
    {
        // dd($request->all());
        DB::beginTransaction();
        try {
            $data = TicketSampling::query()->lockForUpdate()->find($request->id);
            if (!$data || !$this->canChangeOwnTicket($data, ['SOLVE'])) {
                DB::rollBack();
                return response()->json(['message' => 'Ticket Sampling tidak dapat diubah pada status ini.'], 403);
            }
            $data->status = 'DONE';
            $data->done_by = $this->karyawan;
            $data->done_time = Carbon::now();
            // $data->is_active = false;
            $message = 'Ticket Sampling telah dinyatakan selesai';

            $data->save();

            // $user_programming = MasterKaryawan::where('id_department', 7)
            //     ->whereNotIn('id', [10, 15, 93, 123])
            //     ->where('is_active', true)
            //     ->pluck('id')
            //     ->toArray();

            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket Sampling Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-sampling?ticket_id=' . $data->id)
                ->send();

            DB::commit();
            $this->publishTicketStatus($data);
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses menyelesaikan Ticket Sampling: ' . $th->getMessage()
            ], 500);
        }
    }

    // Done by Worker
    public function solve(Request $request)
    {
        DB::beginTransaction();
        try {
            $auth = $this->authorizeHandlerAction($request, 'solve', $request->id);
            if (!$auth['ok']) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => $auth['message'],
                ], $auth['status'] ?? 403);
            }

            $data = $auth['ticket'];
            $data->status = 'SOLVE';
            $data->solve_by = $this->karyawan;
            $data->solve_time = Carbon::now();
            $message = 'Ticket Sampling dinyatakan selesai';

            $data->save();

            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket Sampling Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-sampling?ticket_id=' . $data->id)
                ->send();

            DB::commit();
            $this->publishTicketStatus($data);
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses solve Ticket Sampling: ' . $th->getMessage()
            ], 500);
        }
    }

    // Reject by Worker
    public function reject(Request $request)
    {
        DB::beginTransaction();
        try {
            $auth = $this->authorizeHandlerAction($request, 'reject', $request->id);
            if (!$auth['ok']) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => $auth['message'],
                ], $auth['status'] ?? 403);
            }

            $data = $auth['ticket'];
            $data->status = 'REJECT';
            $data->rejected_by = $this->karyawan;
            $data->rejected_time = Carbon::now();
            $data->rejected_notes = $request->notes;
            $message = 'Ticket Sampling telah di reject';

            $data->save();

            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket Sampling Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-sampling?ticket_id=' . $data->id)
                ->send();

            DB::commit();
            $this->publishTicketStatus($data);
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses reject Ticket Sampling: ' . $th->getMessage()
            ], 500);
        }
    }

    public function reOpen(Request $request)
    {
        // dd($request->all());
        DB::beginTransaction();
        try {
            $data = TicketSampling::query()->lockForUpdate()->find($request->id);
            if (!$data || !$this->canManageRequesterTicket($request, $data, ['SOLVE'])) {
                DB::rollBack();
                return response()->json(['message' => 'Ticket Sampling tidak dapat diubah pada status ini.'], 403);
            }
            $data->status = 'REOPEN';
            $data->reopened_by = $this->karyawan;
            $data->reopened_time = Carbon::now();
            $data->reopened_notes = $request->notes;
            // $data->is_active = false;
            $message = 'Ticket Sampling telah di re-open';

            $data->save();

            Notification::where('nama_lengkap', $data->solve_by)
                ->title('Ticket Sampling Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-sampling?ticket_id=' . $data->id)
                ->send();

            DB::commit();
            $this->publishTicketStatus($data);
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses reject Ticket Sampling: ' . $th->getMessage()
            ], 500);
        }
    }

    // Pending by Worker
    public function pending(Request $request)
    {
        DB::beginTransaction();
        try {
            $auth = $this->authorizeHandlerAction($request, 'pending', $request->id);
            if (!$auth['ok']) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => $auth['message'],
                ], $auth['status'] ?? 403);
            }

            $data = $auth['ticket'];
            $data->status = 'PENDING';
            $data->pending_by = $this->karyawan;
            $data->pending_time = Carbon::now();
            $data->pending_notes = $request->notes;
            $message = 'Ticket Sampling telah di pending';

            $data->save();

            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket Sampling Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-sampling?ticket_id=' . $data->id)
                ->send();

            DB::commit();
            $this->publishTicketStatus($data);
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses pending Ticket Sampling: ' . $th->getMessage()
            ], 500);
        }
    }

    // Process by Worker
    public function process(Request $request)
    {
        DB::beginTransaction();
        try {
            $auth = $this->authorizeHandlerAction($request, 'process', $request->id);
            if (!$auth['ok']) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => $auth['message'],
                ], $auth['status'] ?? 403);
            }

            $data = $auth['ticket'];
            $data->status = 'PROCESS';
            $data->process_by = $this->karyawan;
            $data->process_time = Carbon::now();
            $message = 'Ticket Sampling sedang di process';

            $data->save();
            DB::commit();
            $this->publishTicketStatus($data);

            // Notif Process: requester selalu diinformasikan; jika self-process, tim handler ikut dapat notif.
            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket Sampling Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-sampling?ticket_id=' . $data->id)
                ->send();

            if ($this->karyawan == $data->created_by) {
                Notification::whereIn('id', $this->getHandlerRecipientIds())
                    ->title('Ticket Sampling Update')
                    ->message($message . ' Oleh ' . $this->karyawan)
                    ->url('/request/ticket-sampling?ticket_id=' . $data->id)
                    ->send();
            }

            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses process Ticket Sampling: ' . $th->getMessage(),
                'line' => $th->getLine(),
                'file' => $th->getFile()
            ], 500);
        }
    }

    public function store(Request $request)
    {
        DB::beginTransaction();
        try {
            if (empty($request->id)) {
                MasterKaryawan::query()->lockForUpdate()->find($this->user_id);
                $pendingSolve = $this->pendingSolveResult();
                if ($pendingSolve['is_blocked']) {
                    DB::rollBack();
                    return response()->json($pendingSolve, 422);
                }

                $data = new TicketSampling();
                $data->is_active = true;
                $data->kategori = $request->kategori;
                $data->no_quotation = $request->no_quotation;
                $data->periode_kontrak = $request->periode_kontrak ?? null;
                $data->type_quotation = $request->type_quotation;
                $data->request_by = $this->karyawan;
                $data->created_by = $this->karyawan;
                $data->created_at = Carbon::now();
                $data->request_time = Carbon::now();

                $microtime = str_replace(".", "", microtime(true));
                $uniq_id = $microtime;
                $filename = $microtime . '.txt';
                $content = $request->details;
                $contentDir = 'ticket_sampling';

                if (!file_exists(public_path($contentDir))) {
                    mkdir(public_path($contentDir), 0777, true);
                }

                file_put_contents(public_path($contentDir . '/' . $filename), $content);

                if ($request->hasFile('dokumentasi')) {
                    $dir_dokumentasi = "ticket";

                    if (!file_exists(public_path($dir_dokumentasi))) {
                        mkdir(public_path($dir_dokumentasi), 0777, true);
                    }

                    $file = $request->file('dokumentasi');
                    $extTicket = $file->getClientOriginalExtension();
                    $filenameDok = "SAMPLING_" . $uniq_id . '.' . $extTicket;

                    // simpan ke folder public/ticket
                    $file->move(public_path($dir_dokumentasi), $filenameDok);

                    $data->dokumentasi = $filenameDok;
                } else {
                    $data->dokumentasi = null;
                }

                $data->nomor_ticket = $uniq_id;
                $data->filename = $filename;
                $message = 'Ticket Sampling Telah Ditambahkan';
            } else {
                $data = TicketSampling::query()->lockForUpdate()->find($request->id);
                if (!$data) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'message' => 'Ticket Sampling tidak ditemukan'
                    ], 404);
                }

                if (!$this->canChangeOwnTicket($data, ['WAITING PROCESS', 'REJECT'])) {
                    DB::rollBack();
                    return response()->json(['message' => 'Ticket Sampling tidak dapat diubah pada status ini.'], 403);
                }

                if ($request->hasFile('dokumentasi')) {
                    $dir_dokumentasi = "ticket";

                    if (!file_exists(public_path($dir_dokumentasi))) {
                        mkdir(public_path($dir_dokumentasi), 0777, true);
                    }

                    $file = $request->file('dokumentasi');
                    $extTicket = $file->getClientOriginalExtension();
                    $filenameDok = "SAMPLING_" . $data->nomor_ticket . '.' . $extTicket;

                    // simpan ke folder public/ticket
                    $file->move(public_path($dir_dokumentasi), $filenameDok);
                    $data->dokumentasi = $filenameDok;
                }

                $data->updated_by = $this->karyawan;
                $data->updated_at = Carbon::now();

                $contentDir = 'ticket_sampling';
                if (!file_exists(public_path($contentDir))) {
                    mkdir(public_path($contentDir), 0777, true);
                }

                $content = $request->details;
                file_put_contents(public_path($contentDir . '/' . $data->filename), $content);
                $message = 'Ticket Sampling Telah Diperbarui';
            }

            $data->status = 'WAITING PROCESS';
            if (!$data->exists && $this->grade === 'MANAGER' && $this->needsAtasanApproval($data)) {
                $data->approved_by = $this->karyawan;
                $data->approved_at = Carbon::now()->format('Y-m-d H:i:s');
            }

            $data->save();

            $kategoriLabel = str_replace('_', ' ', (string) ($data->kategori ?? ''));
            $waitingAtasan = $this->needsAtasanApproval($data);

            // Handler tetap diberi notifikasi saat tiket menunggu persetujuan.
            Notification::whereIn('id', $this->getHandlerRecipientIds())
                ->title('Ticket Sampling !')
                ->message(
                    $message . ' Oleh ' . $this->karyawan
                    . ' Tingkat Masalah ' . $kategoriLabel
                    . ($waitingAtasan ? ' (menunggu approve atasan)' : '')
                )
                ->url('/request/ticket-sampling?ticket_id=' . $data->id)
                ->send();

            if ($waitingAtasan) {
                $getAtasan = GetAtasan::where('nama_lengkap', $data->created_by)->get()->pluck('id');
                Notification::whereIn('id', $getAtasan)
                    ->title('Ticket Sampling Menunggu Approve Atasan')
                    ->message(
                        $message . ' Oleh ' . $this->karyawan
                        . ' Tingkat Masalah ' . $kategoriLabel
                        . ' Yang Harus Disetujui Oleh Atasan'
                    )
                    ->url('/request/ticket-sampling?ticket_id=' . $data->id)
                    ->send();
            }

            DB::commit();
            $this->publishTicketStatus($data);
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses Ticket Sampling: ' . $e->getMessage()
            ], 500);
        }
    }

    public function approveTicket(Request $request)
    {
        DB::beginTransaction();
        try {
            $auth = $this->authorizeAtasanApprove($request, $request->id);
            if (!$auth['ok']) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => $auth['message'],
                ], $auth['status'] ?? 403);
            }

            $data = $auth['ticket'];
            $data->approved_by = $this->karyawan;
            $data->approved_at = Carbon::now()->format('Y-m-d H:i:s');
            $data->save();

            $message = 'Ticket Sampling telah diapprove oleh ' . $this->karyawan
                . ' dan siap untuk diproses oleh tim Teknis';

            Notification::whereIn('id', $this->getHandlerRecipientIds())
                ->title('Ticket Sampling Siap Diproses!')
                ->message($message)
                ->url('/request/ticket-sampling?ticket_id=' . $data->id)
                ->send();

            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket Sampling Update')
                ->message($message)
                ->url('/request/ticket-sampling?ticket_id=' . $data->id)
                ->send();

            DB::commit();
            $this->publishTicketStatus($data);
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'success' => false,
                'message' => 'Gagal Proses Ticket Sampling: ' . $e->getMessage()
            ], 500);
        }
    }

    private function canChangeOwnTicket(TicketSampling $ticket, array $statuses): bool
    {
        return (bool) $ticket->is_active
            && $ticket->created_by === $this->karyawan
            && in_array($ticket->status, $statuses, true);
    }

    private function canManageRequesterTicket(Request $request, TicketSampling $ticket, array $statuses): bool
    {
        if ($this->canChangeOwnTicket($ticket, $statuses)) {
            return true;
        }

        $access = $this->resolveAccessContext($request);

        return (bool) $ticket->is_active
            && !$access['is_handler']
            && in_array($ticket->request_by, $access['bawahan'], true)
            && in_array($ticket->status, $statuses, true);
    }

    private function publishTicketStatus(TicketSampling $ticket): void
    {
        TicketSamplingConversationService::publish($ticket, $this->getHandlerRecipientIds(), [
            'type' => 'ticket_sampling_conversation_status',
            'status' => $ticket->status,
        ], (int) $this->user_id);
    }

    public function delete(Request $request)
    {
        $ticket = TicketSampling::where('id', $request->input('id'))
            ->where('is_active', true)
            ->where('created_by', $this->karyawan)
            ->where('status', 'WAITING PROCESS')
            ->first();

        if (!$ticket || !TicketSampling::whereKey($ticket->id)->where('is_active', true)
            ->where('status', 'WAITING PROCESS')->update(['is_active' => false])) {
            return response()->json(['message' => 'Ticket Sampling tidak dapat dihapus pada status ini.'], 403);
        }

        TicketSamplingConversationService::publish($ticket, $this->getHandlerRecipientIds(), [
            'type' => 'ticket_sampling_conversation_status',
            'status' => 'VOID',
            'deleted' => true,
        ], (int) $this->user_id);

        return response()->json(['success' => true, 'message' => 'Ticket Sampling telah dihapus']);
    }

    public function getConversations(Request $request)
    {
        $id = filter_var($request->input('ticket_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            return response()->json(['message' => 'ID Ticket Sampling wajib diisi.'], 422);
        }

        $ticket = $this->baseTicketListQuery($this->resolveAccessContext($request))->find($id);
        if (!$ticket) {
            return response()->json(['message' => 'Ticket Sampling tidak ditemukan'], 404);
        }

        $conversations = TicketSamplingConversation::where('ticket_sampling_id', $ticket->id)
            ->orderBy('id')
            ->get()
            ->map(fn ($item) => TicketSamplingConversationService::format($item, (int) $this->user_id));

        return response()->json([
            'success' => true,
            'data' => $conversations,
            'is_closed' => TicketSamplingConversationService::isClosed($ticket),
            'is_open' => TicketSamplingConversationService::isOpen($ticket) && !$this->isAwaitingApproval($ticket),
        ]);
    }

    public function sendConversation(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ticket_id' => 'required|integer|min:1',
            'message' => 'nullable|string',
            'attachment' => 'nullable|file|mimes:jpg,jpeg,png,gif,webp|max:2048',
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $message = trim((string) $request->input('message'));
        if ($message === '' && !$request->hasFile('attachment')) {
            return response()->json(['message' => 'Pesan atau lampiran wajib diisi.'], 422);
        }

        $access = $this->resolveAccessContext($request);
        $attachmentPath = null;
        try {
            $result = DB::transaction(function () use ($request, $access, $message, &$attachmentPath) {
                $ticket = $this->baseTicketListQuery($access)->lockForUpdate()->find($request->input('ticket_id'));
                if (!$ticket) {
                    return response()->json(['message' => 'Ticket Sampling tidak ditemukan.'], 404);
                }
                if (!TicketSamplingConversationService::isOpen($ticket) || $this->isAwaitingApproval($ticket)) {
                    return response()->json(['message' => 'Percakapan tersedia setelah tiket diproses dan sebelum ditutup.'], 422);
                }

                $attachment = null;
                if ($request->hasFile('attachment')) {
                    $file = $request->file('attachment');
                    $directory = public_path('ticket_sampling/conversation');
                    $attachment = Str::uuid() . '.' . $file->guessExtension();
                    $file->move($directory, $attachment);
                    $attachmentPath = $directory . DIRECTORY_SEPARATOR . $attachment;
                }

                $conversation = TicketSamplingConversation::create([
                    'ticket_sampling_id' => $ticket->id,
                    'sender_id' => $this->user_id,
                    'sender_name' => $this->karyawan,
                    'sender_role' => $access['is_handler'] ? 'admin' : 'requester',
                    'message' => $message === '' ? '[Lampiran gambar]' : $message,
                    'attachment' => $attachment,
                    'created_at' => Carbon::now(),
                ]);

                return [$ticket, $conversation];
            });
        } catch (\Throwable $error) {
            if ($attachmentPath && is_file($attachmentPath)) {
                unlink($attachmentPath);
            }
            throw $error;
        }

        if ($result instanceof \Illuminate\Http\JsonResponse) {
            return $result;
        }

        [$ticket, $conversation] = $result;
        $formatted = TicketSamplingConversationService::format($conversation, (int) $this->user_id);
        TicketSamplingConversationService::publish($ticket, $this->getHandlerRecipientIds(), [
            'type' => 'ticket_sampling_conversation',
            'conversation' => array_replace($formatted, ['is_own' => false]),
        ], (int) $this->user_id);

        return response()->json(['success' => true, 'data' => $formatted, 'message' => 'Pesan berhasil dikirim']);
    }

    public function markConversationRead(Request $request)
    {
        $id = filter_var($request->input('ticket_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            return response()->json(['message' => 'ID Ticket Sampling wajib diisi.'], 422);
        }

        $access = $this->resolveAccessContext($request);
        return DB::transaction(function () use ($id, $access) {
            $ticket = $this->baseTicketListQuery($access)->lockForUpdate()->find($id);
            if (!$ticket) {
                return response()->json(['message' => 'Ticket Sampling tidak ditemukan.'], 404);
            }
            TicketSamplingConversationService::markAsRead($ticket, (int) $this->user_id);

            return response()->json(['success' => true, 'message' => 'Percakapan ditandai sudah dibaca']);
        });
    }

    public function getQuotation(Request $request) 
    {
        $search = $request->search ?? '';

        if ($request->type_quot == 'kontrak') {
            $data = QuotationKontrakH::with('detail')->select('no_document', 'id')
                ->where('is_active', true)
                ->where('no_document', 'like', '%' . $search . '%')
                ->limit(20)
                ->get();
        } else {
            $data = QuotationNonKontrak::select('no_document', 'id')
                ->where('no_document', 'like', '%' . $search . '%')
                ->where('is_active', true)
                ->limit(20)
                ->get();
        }

        return response()->json([
            'results' => $data->map(fn($v) => [
                'id' => $v->no_document,
                'text' => $v->no_document,
                'periode' => $v->detail ? $v->detail->pluck('periode_kontrak') : [],
            ])
        ], 200);
    }

}
