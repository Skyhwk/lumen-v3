<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\Hr\HrRequest;
use App\Models\MasterKaryawan;
use App\Services\Hr\ApprovalService;
use App\Services\Hr\Greatday\AttendanceCorrectionAbsensiApplyService;
use App\Services\Hr\Portal\PortalHrApprovalStepSql;
use App\Services\Hr\Presenters\HrApprovalChainPresenter;
use App\Services\Hr\WorkflowStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendanceCorrectionsController extends Controller
{
    public function index(Request $request)
    {
        $query = HrRequest::query()
            ->join('hr_attendance_correction_detail as acd', 'acd.request_id', '=', 'hr_request.id')
            ->with(['karyawan.jabatan', 'karyawan.department', 'approvalSteps'])
            ->where('hr_request.request_type', HrRequest::TYPE_ATTENDANCE_CORRECTION)
            ->where('hr_request.is_active', true)
            ->select('hr_request.*', 'acd.correction_type as type', 'acd.correction_date as date',
                'acd.correction_time as time', 'acd.attachment_path as attachment', 'hr_request.created_by_name as created_by');

        $stepFields = [
            'approved_atasan_by' => ['atasan', 'approved', 'actor_name'],
            'approved_atasan_at' => ['atasan', 'approved', 'acted_at'],
            'approved_hrd_by' => ['hrd', 'approved', 'actor_name'],
            'approved_hrd_at' => ['hrd', 'approved', 'acted_at'],
            'rejected_atasan_by' => ['atasan', 'rejected', 'actor_name'],
            'rejected_atasan_at' => ['atasan', 'rejected', 'acted_at'],
            'reject_atasan_reason' => ['atasan', 'rejected', 'reason'],
            'rejected_hrd_by' => ['hrd', 'rejected', 'actor_name'],
            'rejected_hrd_at' => ['hrd', 'rejected', 'acted_at'],
            'reject_hrd_reason' => ['hrd', 'rejected', 'reason'],
        ];
        foreach ($stepFields as $alias => [$step, $state, $column]) {
            $query->selectRaw(PortalHrApprovalStepSql::scalar('hr_request', $step, $state, $column) . " as {$alias}");
        }
        if ($request->has('status')) {
            $query->where('hr_request.status', $request->status);
        }

        $table = datatables()->of($query)
            ->addColumn('atasan_steps', fn (HrRequest $row) => HrApprovalChainPresenter::atasanStepsForPortal($row))
            ->addColumn('menunggu_atasan', function (HrRequest $row) {
                foreach (HrApprovalChainPresenter::atasanStepsForPortal($row) as $step) {
                    if ($step['state'] === 'active') {
                        return $step['actor'] ?: '-';
                    }
                }
                return '-';
            })
            ->addColumn('jabatan_karyawan', fn (HrRequest $row) => $row->karyawan->jabatan->nama_jabatan ?? '-')
            ->filterColumn('karyawan', function ($query, $keyword) {
                $query->where(function ($q) use ($keyword) {
                    $q->whereHas('karyawan', fn ($k) => $k->where('nama_lengkap', 'like', "%{$keyword}%"))
                        ->orWhere('hr_request.created_by_name', 'like', "%{$keyword}%");
                });
            })
            ->filterColumn('jabatan_karyawan', function ($query, $keyword) {
                $query->whereHas('karyawan.jabatan', fn ($j) => $j->where('nama_jabatan', 'like', "%{$keyword}%"));
            })
            ->filterColumn('menunggu_atasan', function ($query, $keyword) {
                $query->whereExists(function ($sub) use ($keyword) {
                    $sub->selectRaw('1')->from('hr_approval_step as s')
                        ->leftJoin('master_karyawan as a', 'a.id', '=', 's.expected_karyawan_id')
                        ->whereColumn('s.request_id', 'hr_request.id')
                        ->where('s.step', 'atasan')->where('s.state', 'pending')
                        ->where(function ($q) use ($keyword) {
                            $q->where('s.actor_name', 'like', "%{$keyword}%")
                                ->orWhere('a.nama_lengkap', 'like', "%{$keyword}%");
                        });
                });
            })
            ->filterColumn('atasan_steps', function ($query, $keyword) {
                $query->whereRaw(PortalHrApprovalStepSql::scalar('hr_request', 'atasan', 'approved', 'acted_at') . ' like ?', ["%{$keyword}%"]);
            });

        foreach (['type' => 'acd.correction_type', 'date' => 'acd.correction_date', 'time' => 'acd.correction_time',
            'created_by' => 'hr_request.created_by_name'] as $alias => $column) {
            $table->filterColumn($alias, fn ($q, $value) => $q->where($column, 'like', "%{$value}%"))
                ->orderColumn($alias, fn ($q, $order) => $q->orderBy($column, $order));
        }
        foreach ($stepFields as $alias => [$step, $state, $column]) {
            $sql = PortalHrApprovalStepSql::scalar('hr_request', $step, $state, $column);
            $table->filterColumn($alias, fn ($q, $value) => $q->whereRaw($sql . ' like ?', ["%{$value}%"]))
                ->orderColumn($alias, fn ($q, $order) => $q->orderByRaw($sql . ' ' . ($order === 'desc' ? 'desc' : 'asc')));
        }

        return $table->make(true);
    }

    public function tabCounts(Request $request)
    {
        $counts = [];
        foreach (['approved_atasan' => WorkflowStatus::APPROVED_ATASAN, 'pending' => WorkflowStatus::PENDING,
            'approved_hrd' => WorkflowStatus::APPROVED_HRD, 'rejected_hrd' => WorkflowStatus::REJECTED_HRD] as $key => $status) {
            $counts[$key] = HrRequest::where('request_type', HrRequest::TYPE_ATTENDANCE_CORRECTION)
                ->where('is_active', true)->where('status', $status)->whereHas('attendanceCorrectionDetail')->count();
        }
        return response()->json(['success' => true, 'data' => $counts]);
    }

    public function approve(Request $request)
    {
        return $this->decide((int) $request->id, null);
    }

    public function reject(Request $request)
    {
        $reason = trim((string) ($request->reason ?? $request->keterangan ?? ''));
        if ($reason === '') {
            return response()->json(['message' => 'Alasan penolakan wajib diisi'], 422);
        }
        return $this->decide((int) $request->id, $reason);
    }

    private function decide(int $id, ?string $reason)
    {
        $approver = MasterKaryawan::find($this->user_id);
        if (!$approver) {
            return response()->json(['message' => 'Data karyawan HRD tidak ditemukan'], 403);
        }

        return DB::transaction(function () use ($id, $reason, $approver) {
            $row = HrRequest::where('id', $id)->where('request_type', HrRequest::TYPE_ATTENDANCE_CORRECTION)
                ->where('is_active', true)->lockForUpdate()->first();
            if (!$row) {
                return response()->json(['message' => 'Data koreksi absensi tidak ditemukan di HR'], 404);
            }
            if ($row->status !== WorkflowStatus::APPROVED_ATASAN) {
                return response()->json(['message' => 'Menunggu persetujuan atasan terlebih dahulu'], 422);
            }
            if ($reason !== null) {
                app(ApprovalService::class)->rejectHrd($row, $approver, $reason, $this->karyawan);
                return response()->json(['message' => 'Koreksi absensi berhasil di-reject']);
            }
            $detail = $row->attendanceCorrectionDetail;
            if (!$detail) {
                return response()->json(['message' => 'Detail koreksi absensi tidak ditemukan'], 422);
            }
            app(AttendanceCorrectionAbsensiApplyService::class)->apply(
                (int) $row->karyawan_id, (string) $detail->correction_date,
                (string) $detail->correction_type, (string) $detail->correction_time
            );
            app(ApprovalService::class)->approveHrd($row, $approver, $this->karyawan);
            return response()->json(['message' => 'Absensi berhasil di-approve & diupdate']);
        });
    }
}
