<?php

namespace App\Http\Controllers\api;

use App\Models\MasterKaryawan;
use App\Http\Controllers\Controller;
use App\Services\GetAtasan;
use App\Services\GetBawahan;
use App\Models\Hr\HrRequest;
use App\Models\Hr\HrOvertimeDetail;
use App\Models\Hr\HrOvertimeParticipant;
use App\Models\Hr\HrApprovalStep;
use App\Services\Hr\ApprovalService;
use App\Services\Hr\HrApprovalChainService;
use App\Services\Hr\AtasanStepService;
use App\Services\Hr\WorkflowStatus;
use Illuminate\Support\Str;
use App\Services\Hr\Portal\PortalOvertimeDatatableQuery;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\Greatday\FirebaseService;
use App\Services\Greatday\GreatdayOvertimeAccess;
use Illuminate\Support\Facades\Log;
use Yajra\DataTables\DataTables as Datatables;



class LemburController extends Controller
{
    public function indexUnprocessed(Request $request)
    {
        $data = app(PortalOvertimeDatatableQuery::class)->hrdUnprocessed((int) $request->periode);

        return Datatables::of($data)->make(true);
    }

    public function indexProcessed(Request $request)
    {
        $data = app(PortalOvertimeDatatableQuery::class)->hrdProcessed((int) $request->periode);

        return Datatables::of($data)->make(true);
    }

    public function indexUnprocessedFinance(Request $request)
    {
        $data = app(PortalOvertimeDatatableQuery::class)->financeUnprocessed((int) $request->periode);

        return Datatables::of($data)->make(true);
    }

    public function indexProcessedFinance(Request $request)
    {
        $data = app(PortalOvertimeDatatableQuery::class)->financeProcessed((int) $request->periode);

        return Datatables::of($data)->make(true);
    }

    public function indexByOwner(Request $request)
    {
        $bawahan = GetBawahan::where('id', $this->user_id)->get()->pluck('nama_lengkap')->toArray();

        $data = app(PortalOvertimeDatatableQuery::class)->ownerUnprocessed((int) $request->periode, $bawahan);

        return Datatables::of($data)
            ->addColumn('can_approve', function ($row) {
                return $this->grade == 'MANAGER' || $this->grade == 'SENIOR MANAGER';
            })
            ->make(true);
    }

    public function indexByOwnerProcessed(Request $request)
    {
        $bawahan = GetBawahan::where('id', $this->user_id)->get()->pluck('nama_lengkap')->toArray();

        $data = app(PortalOvertimeDatatableQuery::class)->ownerProcessed((int) $request->periode, $bawahan);

        return Datatables::of($data)
            ->addColumn('can_approve', function ($row) {
                return $this->grade == 'MANAGER' || $this->grade == 'SENIOR MANAGER';
            })
            ->make(true);
    }

    private function overtimeBase(int $year)
    {
        return HrRequest::query()->where('request_type', HrRequest::TYPE_OVERTIME)
            ->where('is_active', true)
            ->whereHas('overtimeDetail', fn ($q) => $q->whereYear('start_date', $year));
    }

    public function tabCountsByOwner(Request $request)
    {
        $names = GetBawahan::where('id', $this->user_id)->get()->pluck('nama_lengkap')->toArray();
        $base = $this->overtimeBase((int) ($request->periode ?: date('Y')))->whereIn('created_by_name', $names);
        $done = [WorkflowStatus::APPROVED_HRD, WorkflowStatus::APPROVED_FINANCE,
            WorkflowStatus::REJECTED_ATASAN, WorkflowStatus::REJECTED_HRD, WorkflowStatus::REJECTED_FINANCE];
        return response()->json(['success' => true, 'data' => [
            'on_progress' => (clone $base)->whereNotIn('status', $done)->count(),
            'processed' => (clone $base)->whereIn('status', $done)->count(),
        ]]);
    }

    public function tabCountsHrd(Request $request)
    {
        return response()->json(['success' => true,
            'data' => app(PortalOvertimeDatatableQuery::class)->hrdTabCounts((int) ($request->periode ?: date('Y')))]);
    }

    public function tabCountsFinance(Request $request)
    {
        $base = $this->overtimeBase((int) ($request->periode ?: date('Y')));
        return response()->json(['success' => true, 'data' => [
            'on_progress' => (clone $base)->where('status', WorkflowStatus::APPROVED_HRD)->count(),
            'processed' => (clone $base)->whereIn('status', [WorkflowStatus::APPROVED_FINANCE, WorkflowStatus::REJECTED_FINANCE])->count(),
        ]]);
    }

    public function overtimeSubmitAccess(Request $request)
    {
        $employee = $this->user_id ? MasterKaryawan::find($this->user_id) : null;
        $canCreate = $employee && GreatdayOvertimeAccess::canCreate($employee);

        return response()->json([
            'success' => true,
            'can_create' => $canCreate,
            'message' => $canCreate ? null : GreatdayOvertimeAccess::denyCreateMessage(),
        ], 200);
    }

    public function getListKaryawan(Request $request)
    {
        if ($deny = $this->denyUnlessOvertimeCreator()) {
            return $deny;
        }

        $getBawahan = GetBawahan::where('id', $this->user_id)->get();
        $getAtasan = GetAtasan::where('id', $this->user_id)->get();
        $allKaryawan = collect([$getBawahan, $getAtasan])
            ->flatten()
            ->map(function ($item) {
                return [
                    'id' => $item->id,
                    'nama_lengkap' => $item->nama_lengkap,
                    'jabatan' => $item->grade ?? null,
                ];
            })
            ->unique('id')
            ->values();

        return response()->json(
            [
                'message' => 'get data karyawan success',
                'data' => $allKaryawan
            ],
            200
        );
    }

    public function updateLembur(Request $request)
    {
        if ((int) $request->id <= 0) {
            return response()->json(['success' => false, 'message' => 'Form Lembur tidak ditemukan'], 404);
        }
        return $this->saveHrOvertime($request, (int) $request->id);
    }

    public function createLembur(Request $request)
    {
        return $this->saveHrOvertime($request, null);
    }

    private function saveHrOvertime(Request $request, ?int $id)
    {
        if ($deny = $this->denyUnlessOvertimeCreator()) return $deny;
        $employee = MasterKaryawan::find($this->user_id);
        $members = collect($request->data ?? [])->map(fn ($v) => (int) $v)
            ->filter(fn ($v) => $v > 0)->unique()->values()->all();
        if (!$members || !$request->tanggal_lembur || !$request->jam_mulai || !$request->jam_selesai) {
            return response()->json(['success' => false, 'message' => 'Tanggal, jam, dan anggota lembur wajib diisi'], 422);
        }

        $result = DB::transaction(function () use ($request, $id, $employee, $members) {
            $row = $id ? HrRequest::where('id', $id)->where('request_type', HrRequest::TYPE_OVERTIME)
                ->where('is_active', true)->lockForUpdate()->first() : null;
            if ($id && !$row) return response()->json(['success' => false, 'message' => 'Form Lembur tidak ditemukan'], 404);
            if ($row && ((int) $row->karyawan_id !== (int) $employee->id || $row->status !== WorkflowStatus::PENDING)) {
                return response()->json(['success' => false, 'message' => 'Pengajuan tidak dapat diubah'], 403);
            }
            $conflict = HrRequest::where('request_type', HrRequest::TYPE_OVERTIME)->where('is_active', true)
                ->whereNotIn('status', [WorkflowStatus::REJECTED_ATASAN, WorkflowStatus::REJECTED_HRD, WorkflowStatus::REJECTED_FINANCE])
                ->whereHas('overtimeDetail', fn ($q) => $q->whereDate('start_date', $request->tanggal_lembur))
                ->whereHas('overtimeParticipants', fn ($q) => $q->whereIn('karyawan_id', $members))
                ->when($id, fn ($q) => $q->where('id', '!=', $id))->exists();
            if ($conflict) return response()->json(['success' => false, 'message' => 'Anggota telah memiliki form lembur pada tanggal tersebut'], 400);

            $now = Carbon::now();
            if (!$row) {
                $row = HrRequest::create([
                    'uuid' => (string) Str::uuid(), 'request_type' => HrRequest::TYPE_OVERTIME,
                    'no_document' => str_replace('.', '/', microtime(true)), 'karyawan_id' => $employee->id,
                    'id_cabang' => $employee->id_cabang, 'id_department' => $employee->id_department,
                    'status' => WorkflowStatus::PENDING, 'workflow_code' => 'overtime_3_step_finance',
                    'submitted_at' => $now, 'created_by_karyawan_id' => $employee->id,
                    'created_by_name' => $this->karyawan, 'created_at' => $now, 'is_active' => true,
                ]);
                if (!app(AtasanStepService::class)->seedChainForSubmitter($row->id, $employee, $row->request_type)) {
                    $row->status = WorkflowStatus::APPROVED_ATASAN;
                }
            }
            $row->description = $request->keterangan;
            $row->updated_by_name = $this->karyawan;
            $row->updated_at = $now;
            $row->save();
            HrOvertimeDetail::updateOrCreate(['request_id' => $row->id], [
                'start_date' => $request->tanggal_lembur, 'end_date' => $request->tanggal_selesai ?: $request->tanggal_lembur,
                'start_time' => $request->jam_mulai, 'end_time' => $request->jam_selesai,
            ]);
            HrOvertimeParticipant::where('request_id', $row->id)->update(['is_active' => false]);
            foreach ($members as $member) {
                HrOvertimeParticipant::updateOrCreate(['request_id' => $row->id, 'karyawan_id' => $member],
                    ['is_active' => true, 'updated_at' => $now]);
            }
            return $row;
        });
        if ($result instanceof \Illuminate\Http\JsonResponse) return $result;
        self::sendNotificationLembur([$employee->id], 'Request Lembur', 'Pengajuan lembur berhasil disimpan');
        return response()->json(['success' => true, 'message' => $id ? 'Form Lembur berhasil diperbarui' : 'Form Lembur berhasil dibuat']);
    }

    public function approveLembur(Request $request) { return $this->decideHrOvertime($request, 'hrd', true); }
    public function rejectLembur(Request $request) { return $this->decideHrOvertime($request, 'hrd', false); }
    public function approveAtasanLembur(Request $request) { return $this->decideHrOvertime($request, 'atasan', true); }
    public function rejectAtasanLembur(Request $request) { return $this->decideHrOvertime($request, 'atasan', false); }
    public function approveLemburFinance(Request $request) { return $this->decideHrOvertime($request, 'finance', true); }
    public function rejectLemburFinance(Request $request) { return $this->decideHrOvertime($request, 'finance', false); }

    private function decideHrOvertime(Request $request, string $step, bool $approve)
    {
        $actor = MasterKaryawan::find($this->user_id);
        if (!$actor) return response()->json(['success' => false, 'message' => 'Karyawan tidak ditemukan'], 403);
        $reason = $approve ? null : (string) ($request->keterangan ?? $request->reason ?? '');
        $result = DB::transaction(function () use ($request, $step, $approve, $actor, $reason) {
            $row = HrRequest::where('id', $request->id)->where('request_type', HrRequest::TYPE_OVERTIME)
                ->where('is_active', true)->lockForUpdate()->first();
            if (!$row) return response()->json(['success' => false, 'message' => 'Form Lembur tidak ditemukan'], 404);
            $expected = ['atasan' => WorkflowStatus::PENDING, 'hrd' => WorkflowStatus::APPROVED_ATASAN,
                'finance' => WorkflowStatus::APPROVED_HRD][$step];
            if ($row->status !== $expected) return response()->json(['success' => false, 'message' => 'Status lembur sudah berubah'], 422);
            $service = app(ApprovalService::class);
            if ($step === 'atasan') {
                if (!app(HrApprovalChainService::class)->viewerCanApprove($row, $actor))
                    return response()->json(['success' => false, 'message' => 'Bukan giliran Anda'], 403);
                if ($approve) $service->approveAtasan($row, $actor, ApprovalService::CHANNEL_PORTAL);
                else $service->rejectAtasan($row, $actor, $reason, ApprovalService::CHANNEL_PORTAL);
            } elseif ($step === 'hrd') {
                if ($approve) $service->approveHrd($row, $actor, $this->karyawan);
                else $service->rejectHrd($row, $actor, $reason, $this->karyawan);
            } else {
                $row->status = $approve ? WorkflowStatus::APPROVED_FINANCE : WorkflowStatus::REJECTED_FINANCE;
                $row->updated_by_name = $this->karyawan;
                $row->updated_at = Carbon::now();
                $row->save();
                HrApprovalStep::where('request_id', $row->id)->where('step', HrApprovalStep::STEP_FINANCE)->delete();
                HrApprovalStep::create(['request_id' => $row->id, 'step' => HrApprovalStep::STEP_FINANCE,
                    'state' => $approve ? HrApprovalStep::STATE_APPROVED : HrApprovalStep::STATE_REJECTED, 'actor_karyawan_id' => $actor->id,
                    'actor_name' => $this->karyawan, 'acted_at' => Carbon::now(), 'reason' => $reason]);
            }
            return $row;
        });
        if ($result instanceof \Illuminate\Http\JsonResponse) return $result;
        self::sendNotificationLembur([$result->karyawan_id], 'Form Lembur',
            $approve ? 'Pengajuan disetujui ' . strtoupper($step) : 'Pengajuan ditolak ' . strtoupper($step) . ': ' . $reason);
        return response()->json(['success' => true, 'message' => $approve ? 'Form Lembur berhasil disetujui' : 'Form Lembur berhasil ditolak']);
    }

    public function testNotif()
    {
        try {
            self::sendNotificationLembur([601], 'test', 'test');

            return response()->json([
                'success' => true
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan sistem',
                'error' => 'Error: ' . $th->getMessage()
            ], 500);
        }
    }

    private function sendNotificationLembur($users, $title, $body)
    {
        $userIds = array_values(array_unique(array_filter(array_map('intval', (array) $users))));
        if ($userIds === []) {
            return;
        }

        try {
            app(FirebaseService::class)->sendNotifications($userIds, [
                'title' => $title,
                'body' => $body,
                'url' => '/form-lembur',
                'type' => 'lembur',
            ]);
        } catch (\Throwable $e) {
            Log::warning('sendNotificationLembur failed', [
                'users' => $userIds,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function denyUnlessOvertimeCreator()
    {
        if (!$this->user_id) {
            return response()->json([
                'success' => false,
                'message' => 'Akun tidak terhubung ke data karyawan.',
            ], 403);
        }

        $employee = MasterKaryawan::find($this->user_id);
        if (!$employee || !GreatdayOvertimeAccess::canCreate($employee)) {
            return response()->json([
                'success' => false,
                'message' => GreatdayOvertimeAccess::denyCreateMessage(),
            ], 403);
        }

        return null;
    }

}
