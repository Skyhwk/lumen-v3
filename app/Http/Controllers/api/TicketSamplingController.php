<?php

namespace App\Http\Controllers\api;

use App\Models\TicketSampling;
use App\Models\MasterKaryawan;
use App\Http\Controllers\Controller;
use App\Models\QuotationKontrakH;
use App\Models\QuotationNonKontrak;
use App\Services\GetAtasan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Yajra\Datatables\Datatables;
use Carbon\Carbon;
use App\Services\Notification;
use App\Services\GetBawahan;

class TicketSamplingController extends Controller
{
    /**
     * Mapping akses Ticket Sampling setelah tim pindah ke Divisi Teknis (22).
     *
     * - FULL_ACCESS_DEPARTMENTS: lihat daftar penuh ticket aktif
     * - HANDLER_DEPARTMENTS: aksi process/solve/pending/reject
     * - EXCLUDED_USER_IDS: akun pengecualian (tidak ikut full access / notif handler)
     * - FULL_ACCESS_USER_IDS: whitelist individu (Bima, Dedi, Suci, Puspa)
     */
    private const FULL_ACCESS_DEPARTMENTS = [14, 16, 22]; // legacy sampling/TA + TEKNIS
    private const HANDLER_DEPARTMENTS = [14, 16, 22, 7];
    private const EXCLUDED_USER_IDS = [10, 15, 93, 123];
    private const FULL_ACCESS_USER_IDS = [39, 127, 13, 96];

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

        $isHandler = $isWhitelisted || (
            $department !== null
            && in_array((int) $department, self::HANDLER_DEPARTMENTS, true)
            && !$isExcluded
        );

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

    private function needsAtasanApproval($ticket): bool
    {
        return strtoupper((string) ($ticket->kategori ?? '')) === 'PERUBAHAN_DATA'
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
                'message' => 'Hanya tim handler Ticket Sampling yang berwenang menjalankan aksi ini.',
            ];
        }

        $ticket = TicketSampling::find($ticketId);
        if (!$ticket || !(bool) $ticket->is_active) {
            return [
                'ok' => false,
                'status' => 404,
                'message' => 'Ticket Sampling tidak ditemukan.',
            ];
        }

        $status = (string) $ticket->status;
        $allowedByAction = [
            'process' => ['PENDING', 'WAITING PROCESS', 'REOPEN'],
            'pending' => ['WAITING PROCESS', 'REOPEN'],
            'solve' => ['PROCESS'],
            'reject' => ['WAITING PROCESS', 'PROCESS', 'PENDING', 'REOPEN'],
        ];

        if (!in_array($status, $allowedByAction[$action] ?? [], true)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => "Status ticket {$status} tidak memungkinkan aksi {$action}.",
            ];
        }

        if (in_array($action, ['process', 'pending'], true) && $this->needsAtasanApproval($ticket)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Ticket PERUBAHAN_DATA menunggu persetujuan atasan sebelum diproses.',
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
                'message' => 'Approve PERUBAHAN_DATA hanya untuk atasan requester, bukan tim handler.',
            ];
        }

        $ticket = TicketSampling::find($ticketId);
        if (!$ticket || !(bool) $ticket->is_active) {
            return [
                'ok' => false,
                'status' => 404,
                'message' => 'Ticket Sampling tidak ditemukan.',
            ];
        }

        if (strtoupper((string) ($ticket->kategori ?? '')) !== 'PERUBAHAN_DATA') {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Hanya ticket PERUBAHAN_DATA yang memerlukan approve atasan.',
            ];
        }

        if (!empty($ticket->approved_by)) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Ticket sudah disetujui sebelumnya.',
            ];
        }

        if ((string) $ticket->status !== 'WAITING PROCESS') {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'Ticket hanya bisa diapprove saat status WAITING PROCESS.',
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

    public function index(Request $request)
    {
        try {
            $access = $this->resolveAccessContext($request);
            $isFullAccess = $access['is_full_access'];
            $isHandlerDept = $access['is_handler'];
            $bawahan = $access['bawahan'];

            if ($isFullAccess) {
                $data = TicketSampling::where('is_active', true)->orderBy('id', 'desc');
            } else {
                $data = TicketSampling::whereIn('request_by', $bawahan ?: ['__none__'])
                    ->where('is_active', true)
                    ->orderBy('id', 'desc');
            }

            return Datatables::of($data)
                ->addColumn('reff', function ($row) {
                    $filePath = public_path('ticket_sampling/' . $row->filename);
                    return file_exists($filePath) && is_file($filePath)
                        ? file_get_contents($filePath)
                        : 'File not found';
                })
                ->addColumn('can_approve', function ($row) use ($isFullAccess, $isHandlerDept, $bawahan) {
                    // Approve PERUBAHAN_DATA = jalur atasan requester, bukan handler tim Teknis.
                    if ($isFullAccess || $isHandlerDept) {
                        return false;
                    }
                    return in_array($row->created_by, $bawahan, true)
                        && $this->karyawan != $row->created_by
                        && $this->needsAtasanApproval($row);
                })
                ->addColumn('is_handler_dept', function () use ($isHandlerDept) {
                    return $isHandlerDept;
                })
                ->addColumn('can_process', function ($row) use ($isHandlerDept) {
                    if (!$isHandlerDept || $row->status === 'VOID') {
                        return false;
                    }
                    if (!in_array($row->status, ['PENDING', 'WAITING PROCESS', 'REOPEN'], true)) {
                        return false;
                    }
                    // PERUBAHAN_DATA harus disetujui atasan dulu.
                    if ($this->needsAtasanApproval($row)) {
                        return false;
                    }
                    return true;
                })
                ->addColumn('can_solve', function ($row) use ($isHandlerDept) {
                    return $isHandlerDept
                        && $row->status === 'PROCESS';
                })
                ->addColumn('can_pending', function ($row) use ($isHandlerDept) {
                    return $isHandlerDept
                        && in_array($row->status, ['WAITING PROCESS', 'REOPEN'], true)
                        && !$this->needsAtasanApproval($row);
                })
                ->addColumn('can_reject', function ($row) use ($isHandlerDept) {
                    return $isHandlerDept
                        && !in_array($row->status, ['DONE', 'SOLVE', 'REJECT', 'VOID'], true);
                })
                ->make(true);

        } catch (\Exception $e) {
            return response()->json(['data' => [], 'message' => $e->getMessage()], 201);
        }
    }

    public function getAllMenu(Request $request)
    {
        $allType = [
            "perubahan Jadwal",
            "perubahan Team",
            "perubahan Kategori",
            "Split Jadwal"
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
            $data = TicketSampling::find($request->id);
            $data->status = 'VOID';
            $data->void_by = $this->karyawan;
            $data->void_time = Carbon::now();
            $data->void_notes = $request->notes;
            // $data->is_active = false;
            $message = 'Ticket Sampling telah di void';

            $data->save();

            if ($this->karyawan == $data->created_by) {
                Notification::whereIn('id', $this->getHandlerRecipientIds())
                    ->title('Ticket Sampling Update')
                    ->message($message . ' Oleh ' . $this->karyawan)
                    ->url('/request/ticket-sampling')
                    ->send();
            } else {
                Notification::where('nama_lengkap', $data->created_by)
                    ->title('Ticket Sampling Update')
                    ->message($message . ' Oleh ' . $this->karyawan)
                    ->url('/request/ticket-sampling')
                    ->send();
            }

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => $message
            ], 200);
        } catch (\Throwable $th) {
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
            $data = TicketSampling::find($request->id);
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
                ->url('/request/ticket-sampling')
                ->send();

            DB::commit();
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
                ->url('/request/ticket-sampling')
                ->send();

            DB::commit();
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
                ->url('/request/ticket-sampling')
                ->send();

            DB::commit();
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
            $data = TicketSampling::find($request->id);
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
                ->url('/request/ticket-sampling')
                ->send();

            DB::commit();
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
                ->url('/request/ticket-sampling')
                ->send();

            DB::commit();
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

            // Notif Process: requester selalu diinformasikan; jika self-process, tim handler ikut dapat notif.
            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket Sampling Update')
                ->message($message . ' Oleh ' . $this->karyawan)
                ->url('/request/ticket-sampling')
                ->send();

            if ($this->karyawan == $data->created_by) {
                Notification::whereIn('id', $this->getHandlerRecipientIds())
                    ->title('Ticket Sampling Update')
                    ->message($message . ' Oleh ' . $this->karyawan)
                    ->url('/request/ticket-sampling')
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
                $data = new TicketSampling();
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
                $data = TicketSampling::find($request->id);
                if (!$data) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Ticket Sampling tidak ditemukan'
                    ], 404);
                }

                if ($request->hasFile('dokumentasi')) {
                    $dir_dokumentasi = "ticket";

                    if (!file_exists(public_path($dir_dokumentasi))) {
                        mkdir(public_path($dir_dokumentasi), 0777, true);
                    }

                    $file = $request->file('dokumentasi');
                    $extTicket = $file->getClientOriginalExtension();
                    $filenameDok = "PROGRAMMING_" . $data->nomor_ticket . '.' . $extTicket;

                    // simpan ke folder public/ticket
                    $file->move(public_path($dir_dokumentasi), $filenameDok);
                } else {
                    $data->dokumentasi = null;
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
            $data->no_quotation = $request->no_quotation;
            $data->periode_kontrak = $request->periode_kontrak ?? null;
            $data->type_quotation = $request->type_quotation;
            $data->kategori = $request->kategori;

            if($this->grade == 'MANAGER' && $data->kategori == 'PERUBAHAN_DATA') {
                $data->approved_by = $this->karyawan;
                $data->approved_time = Carbon::now()->format('Y-m-d H:i:s');
            }

            $data->save();

            $kategoriLabel = str_replace('_', ' ', (string) ($data->kategori ?? ''));
            $isPerubahanData = strtoupper((string) ($data->kategori ?? '')) === 'PERUBAHAN_DATA';
            $waitingAtasan = $isPerubahanData && empty($data->approved_by);

            // Notif ke tim handler (TEKNIS/legacy). Untuk PERUBAHAN_DATA yang masih menunggu atasan,
            // handler tetap diinformasikan tapi belum boleh process.
            Notification::whereIn('id', $this->getHandlerRecipientIds())
                ->title('Ticket Sampling !')
                ->message(
                    $message . ' Oleh ' . $this->karyawan
                    . ' Tingkat Masalah ' . $kategoriLabel
                    . ($waitingAtasan ? ' (menunggu approve atasan)' : '')
                )
                ->url('/request/ticket-sampling')
                ->send();

            // Jalur persetujuan atasan khusus PERUBAHAN_DATA.
            if ($waitingAtasan) {
                $getAtasan = GetAtasan::where('nama_lengkap', $this->karyawan)->get()->pluck('id');
                Notification::whereIn('id', $getAtasan)
                    ->title('Ticket Sampling Menunggu Approve Atasan')
                    ->message(
                        $message . ' Oleh ' . $this->karyawan
                        . ' Tingkat Masalah ' . $kategoriLabel
                        . ' Yang Harus Disetujui Oleh Atasan'
                    )
                    ->url('/request/ticket-sampling')
                    ->send();
            }

            DB::commit();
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
                ->url('/request/ticket-sampling')
                ->send();

            Notification::where('nama_lengkap', $data->created_by)
                ->title('Ticket Sampling Update')
                ->message($message)
                ->url('/request/ticket-sampling')
                ->send();

            DB::commit();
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
