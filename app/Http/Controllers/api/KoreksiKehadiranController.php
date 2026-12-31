<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\Hr\HrAttendanceCorrectionDetail;
use App\Models\Hr\HrRequest;
use App\Models\MasterKaryawan;
use App\Services\GetBawahan;
use App\Services\Hr\ApprovalService;
use App\Services\Hr\AtasanStepService;
use App\Services\Hr\FormAtasanSubmitNotificationService;
use App\Services\Hr\HrApprovalChainService;
use App\Services\Hr\Portal\PortalHrApprovalStepSql;
use App\Services\Hr\WorkflowStatus;
use App\Services\Notification;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Yajra\Datatables\Datatables;

class KoreksiKehadiranController extends Controller
{
    private function getOwnerIds()
    {
        $ids = GetBawahan::where('id', $this->user_id)->get()->pluck('id')->toArray();
        if ($this->user_id) {
            $ids[] = $this->user_id;
        }
        return array_values(array_unique(array_filter($ids)));
    }

    private function menuUrl()
    {
        return '/request/permohonan/koreksi-kehadiran';
    }

    private function baseQuery($periode)
    {
        $query = DB::table('hr_request as h')
            ->join('hr_attendance_correction_detail as ac', 'ac.request_id', '=', 'h.id')
            ->leftJoin('master_karyawan as u', 'h.karyawan_id', '=', 'u.id')
            ->leftJoin('master_divisi as d', 'u.id_department', '=', 'd.id')
            ->where('h.request_type', HrRequest::TYPE_ATTENDANCE_CORRECTION)
            ->where('h.is_active', true)
            ->whereIn('h.karyawan_id', $this->getOwnerIds())
            ->select('h.id', 'h.karyawan_id as employee_id', 'ac.correction_type as type',
                'ac.correction_date as date', 'ac.correction_time as time', 'h.description',
                'ac.attachment_path as attachment', 'h.status', 'h.created_by_name as nama_pengaju',
                'h.created_at as diajukan_pada', 'u.nama_lengkap as karyawan', 'd.nama_divisi');
        foreach ([
            'approved_atasan_by' => ['atasan', 'approved', 'actor_name'],
            'approved_atasan_at' => ['atasan', 'approved', 'acted_at'],
            'rejected_atasan_by' => ['atasan', 'rejected', 'actor_name'],
            'rejected_atasan_at' => ['atasan', 'rejected', 'acted_at'],
            'reject_atasan_reason' => ['atasan', 'rejected', 'reason'],
            'approved_hrd_by' => ['hrd', 'approved', 'actor_name'],
            'approved_hrd_at' => ['hrd', 'approved', 'acted_at'],
            'rejected_hrd_by' => ['hrd', 'rejected', 'actor_name'],
            'rejected_hrd_at' => ['hrd', 'rejected', 'acted_at'],
            'reject_hrd_reason' => ['hrd', 'rejected', 'reason'],
        ] as $alias => [$step, $state, $column]) {
            $query->selectRaw(PortalHrApprovalStepSql::scalar('h', $step, $state, $column) . " as {$alias}");
        }
        if ((int) $periode >= 2000) {
            $query->whereYear('ac.correction_date', (int) $periode);
        }
        return $query;
    }

    private function applyStaffFilter($query)
    {
        if ($this->grade === 'STAFF') {
            $query->where('h.karyawan_id', $this->user_id);
        }
        return $query;
    }

    public function tabCounts(Request $request)
    {
        $year = (int) ($request->periode ?: date('Y'));
        $count = fn ($statuses) => $this->applyStaffFilter($this->baseQuery($year))
            ->whereIn('h.status', $statuses)->count();
        return response()->json(['success' => true, 'data' => [
            'on_progress' => $count([WorkflowStatus::PENDING, WorkflowStatus::APPROVED_ATASAN]),
            'processed' => $count([WorkflowStatus::APPROVED_HRD, WorkflowStatus::REJECTED_ATASAN, WorkflowStatus::REJECTED_HRD]),
        ]]);
    }

    public function indexUnprocessed(Request $request)
    {
        return $this->listByStatuses($request, [WorkflowStatus::PENDING, WorkflowStatus::APPROVED_ATASAN]);
    }

    public function indexProcessed(Request $request)
    {
        return $this->listByStatuses($request, [WorkflowStatus::APPROVED_HRD, WorkflowStatus::REJECTED_ATASAN, WorkflowStatus::REJECTED_HRD]);
    }

    private function listByStatuses(Request $request, array $statuses)
    {
        $rows = $this->applyStaffFilter($this->baseQuery((int) $request->periode))
            ->whereIn('h.status', $statuses)->get()->map(fn ($row) => $this->decorate($row));
        return Datatables::of($rows)->make(true);
    }

    public function create(Request $request)
    {
        $employee = MasterKaryawan::find($this->user_id);
        if (!$employee) {
            return response()->json(['success' => false, 'message' => 'Data karyawan tidak ditemukan'], 404);
        }
        $validation = $this->validatePayload($request);
        if ($validation !== true) return $validation;
        $attachment = $this->handleAttachmentUpload($request);
        if ($attachment instanceof \Illuminate\Http\JsonResponse) return $attachment;

        $row = DB::transaction(function () use ($request, $employee, $attachment) {
            $now = Carbon::now();
            $row = HrRequest::create([
                'uuid' => (string) Str::uuid(), 'request_type' => HrRequest::TYPE_ATTENDANCE_CORRECTION,
                'no_document' => 'AC/' . str_replace('.', '/', microtime(true)),
                'karyawan_id' => $employee->id, 'id_cabang' => $employee->id_cabang,
                'id_department' => $employee->id_department, 'status' => WorkflowStatus::PENDING,
                'workflow_code' => 'default_2_step', 'description' => $request->description,
                'submitted_at' => $now, 'created_by_karyawan_id' => $employee->id,
                'created_by_name' => $this->karyawan, 'created_at' => $now,
                'updated_by_name' => $this->karyawan, 'updated_at' => $now, 'is_active' => true,
            ]);
            HrAttendanceCorrectionDetail::create([
                'request_id' => $row->id, 'correction_type' => $request->type,
                'correction_date' => $request->date, 'correction_time' => $this->normalizeTime($request->time),
                'attachment_path' => $attachment ?: null,
            ]);
            if (!app(AtasanStepService::class)->seedChainForSubmitter($row->id, $employee, $row->request_type)) {
                $row->update(['status' => WorkflowStatus::APPROVED_ATASAN]);
            }
            return $row;
        });
        if ($row->status === WorkflowStatus::PENDING) {
            try {
                $ids = app(FormAtasanSubmitNotificationService::class)
                    ->initialApproverIds($employee, HrRequest::TYPE_ATTENDANCE_CORRECTION);
                if ($ids !== []) {
                    Notification::whereIn('id', $ids)->title('Koreksi Kehadiran Baru')
                        ->message('Permintaan koreksi kehadiran dari ' . $this->karyawan . ' menunggu persetujuan Anda')
                        ->url($this->menuUrl())->send();
                }
            } catch (\Throwable $e) {
                // Pengajuan tetap tersimpan jika notifikasi gagal.
            }
        }
        return response()->json(['success' => true, 'message' => 'Permintaan koreksi kehadiran berhasil diajukan']);
    }

    public function update(Request $request)
    {
        return DB::transaction(function () use ($request) {
            $row = $this->findLocked($request->id);
            if (!$row) return response()->json(['success' => false, 'message' => 'Data koreksi kehadiran tidak ditemukan'], 404);
            if ((int) $row->karyawan_id !== (int) $this->user_id)
                return response()->json(['success' => false, 'message' => 'Anda tidak memiliki akses'], 403);
            if ($row->status !== WorkflowStatus::PENDING || $row->approvalSteps()->where('step', 'atasan')->where('state', 'approved')->exists())
                return response()->json(['success' => false, 'message' => 'Koreksi kehadiran sudah diproses'], 400);
            $validation = $this->validatePayload($request);
            if ($validation !== true) return $validation;
            $detail = $row->attendanceCorrectionDetail;
            if (!$detail) return response()->json(['success' => false, 'message' => 'Detail tidak ditemukan'], 404);
            $attachment = $this->handleAttachmentUpload($request, $detail->attachment_path);
            if ($attachment instanceof \Illuminate\Http\JsonResponse) return $attachment;
            $detail->update(['correction_type' => $request->type, 'correction_date' => $request->date,
                'correction_time' => $this->normalizeTime($request->time), 'attachment_path' => $attachment ?: null]);
            $row->update(['description' => $request->description, 'updated_by_name' => $this->karyawan, 'updated_at' => Carbon::now()]);
            return response()->json(['success' => true, 'message' => 'Permintaan koreksi kehadiran berhasil diperbarui']);
        });
    }

    private function findLocked($id)
    {
        return HrRequest::where('id', $id)->where('request_type', HrRequest::TYPE_ATTENDANCE_CORRECTION)
            ->where('is_active', true)->lockForUpdate()->first();
    }

    public function approveAtasan(Request $request)
    {
        return $this->decideAtasan((int) $request->id, null);
    }

    public function rejectAtasan(Request $request)
    {
        $reason = trim((string) ($request->keterangan ?: $request->reason ?: $request->reject_atasan_reason));
        if ($reason === '') return response()->json(['success' => false, 'message' => 'Alasan penolakan wajib diisi'], 422);
        return $this->decideAtasan((int) $request->id, $reason);
    }

    private function decideAtasan(int $id, ?string $reason)
    {
        $approver = MasterKaryawan::find($this->user_id);
        if (!$approver) return response()->json(['success' => false, 'message' => 'Karyawan tidak ditemukan'], 403);
        $response = DB::transaction(function () use ($id, $reason, $approver) {
            $row = $this->findLocked($id);
            if (!$row) return response()->json(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
            if (!app(HrApprovalChainService::class)->viewerCanApprove($row, $approver))
                return response()->json(['success' => false, 'message' => 'Bukan giliran Anda'], 403);
            $service = app(ApprovalService::class);
            if ($reason === null) $service->approveAtasan($row, $approver, ApprovalService::CHANNEL_PORTAL);
            else $service->rejectAtasan($row, $approver, $reason, ApprovalService::CHANNEL_PORTAL);
            return response()->json(['success' => true, 'message' => $reason === null ? 'Koreksi kehadiran berhasil disetujui' : 'Koreksi kehadiran berhasil ditolak']);
        });
        if ($response->getStatusCode() === 200) {
            try {
                $employeeId = HrRequest::where('id', $id)->value('karyawan_id');
                Notification::where('id', $employeeId)->title('Koreksi Kehadiran')
                    ->message($reason === null
                        ? 'Permintaan koreksi kehadiran Anda telah disetujui atasan oleh ' . $this->karyawan
                        : 'Permintaan koreksi kehadiran Anda ditolak atasan. Alasan: ' . $reason)
                    ->url($this->menuUrl())->send();
            } catch (\Throwable $e) {
                // Keputusan tetap tersimpan jika notifikasi gagal.
            }
        }
        return $response;
    }

    private function decorate($item)
    {
        $item->karyawan = $item->karyawan ?: $item->nama_pengaju ?: '-';
        $item->nama_divisi = $item->nama_divisi ?: '-';
        $item->status_label = $this->mapStatusLabel($item->status);
        $item->type_label = $this->mapTypeLabel($item->type);
        $item->can_approve = $item->status === WorkflowStatus::PENDING && (int) $item->employee_id !== (int) $this->user_id
            && app(HrApprovalChainService::class)->viewerCanApprove(
                HrRequest::findOrFail($item->id), MasterKaryawan::findOrFail($this->user_id)
            );
        $item->can_edit = $item->status === WorkflowStatus::PENDING && (int) $item->employee_id === (int) $this->user_id;
        return $item;
    }


    private function mapStatusLabel($status)
    {
        $map = [
            'Pending' => 'Menunggu Atasan',
            'Approved Atasan' => 'Disetujui Atasan',
            'Rejected Atasan' => 'Ditolak Atasan',
            'Approved HRD' => 'Disetujui HRD',
            'Rejected HRD' => 'Ditolak HRD',
        ];

        return $map[$status] ?? $status;
    }

    private function mapTypeLabel($type)
    {
        $map = [
            'Check In' => 'Masuk',
            'Check Out' => 'Keluar',
        ];

        return $map[$type] ?? ($type ?: '-');
    }

    private function normalizeType($type)
    {
        $value = strtolower(trim((string) $type));
        if (in_array($value, ['masuk', 'check in', 'checkin'], true)) {
            return 'Check In';
        }
        if (in_array($value, ['keluar', 'check out', 'checkout'], true)) {
            return 'Check Out';
        }

        return trim((string) $type);
    }

    private function normalizeTime($time)
    {
        $value = trim((string) $time);
        if ($value === '') {
            return $value;
        }
        if (preg_match('/^\d{2}:\d{2}$/', $value)) {
            return $value . ':00';
        }
        return $value;
    }

    private function validatePayload(Request $request)
    {
        $request->merge(['type' => $this->normalizeType($request->type)]);
        $allowedTypes = ['Check In', 'Check Out'];

        if (!$request->type || !in_array($request->type, $allowedTypes, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Tipe absen harus Check In atau Check Out',
            ], 422);
        }

        if (!$request->date) {
            return response()->json([
                'success' => false,
                'message' => 'Tanggal wajib diisi',
            ], 422);
        }

        if (!$request->time) {
            return response()->json([
                'success' => false,
                'message' => 'Jam wajib diisi',
            ], 422);
        }

        if (!$request->description) {
            $request->merge(['description' => $request->keterangan]);
        }

        if (!$request->description) {
            return response()->json([
                'success' => false,
                'message' => 'Alasan / deskripsi wajib diisi',
            ], 422);
        }

        return true;
    }

    private function handleAttachmentUpload(Request $request, $existing = '')
    {
        $file = $request->file('attachment');
        if (!$file instanceof \Illuminate\Http\UploadedFile && $request->attachment instanceof \Illuminate\Http\UploadedFile) {
            $file = $request->attachment;
        }

        if (!$file instanceof \Illuminate\Http\UploadedFile) {
            return $existing ?: '';
        }

        if (!$file->isValid()) {
            return response()->json([
                'success' => false,
                'message' => 'Lampiran gagal diunggah. Periksa ukuran file lalu coba lagi.',
            ], 422);
        }

        $allowed = ['pdf', 'jpg', 'jpeg', 'png'];
        $extension = strtolower($file->getClientOriginalExtension());

        if (!in_array($extension, $allowed, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Format lampiran harus PDF, JPG, JPEG, atau PNG',
            ], 422);
        }

        $uploadPath = public_path('attendance_corrections');
        if (!is_dir($uploadPath) && !@mkdir($uploadPath, 0777, true) && !is_dir($uploadPath)) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan lampiran. Folder upload tidak dapat dibuat.',
            ], 500);
        }

        if (!is_writable($uploadPath)) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan lampiran. Folder upload tidak dapat ditulis.',
            ], 500);
        }

        $filename = str_replace('.', '', (string) microtime(true)) . '.' . $extension;

        try {
            $file->move($uploadPath, $filename);
        } catch (\Exception $ex) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan lampiran',
                'error' => $ex->getMessage(),
            ], 500);
        }

        return $filename;
    }
}
