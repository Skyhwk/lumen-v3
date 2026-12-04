<?php

namespace App\Services;

use App\Models\HiredLog;
use App\Models\MasterKaryawan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class HiredLogService
{
    public const SENSITIVE_KEYS = [
        'gaji_pokok',
        'tunjangan_kerja',
        'potongan_bpjs_tk',
        'potongan_bpjs_kes',
        'pot_pph21',
        'pencadangan_upah',
        'nama_bank',
        'cabang_bank',
        'nomor_rekening',
        'no_rekening',
        'nama_pemilik_rekening',
        'nominal_sumber_potongan_bpjs_tk',
        'nominal_sumber_potongan_bpjs_kes',
    ];

    public function tableReady(): bool
    {
        return Schema::hasTable('hired_log');
    }

    /**
     * Simpan snapshot isian Step Payroll apa adanya (sebelum transform ke tabel payroll).
     * Setiap aksi sukses menambah baris riwayat baru.
     */
    public function record(
        int $newRecruitmentId,
        string $action,
        $payrollPayload,
        $createdBy = null,
        $karyawanId = null,
        $createdAt = null
    ): ?HiredLog {
        if (!$this->tableReady()) {
            return null;
        }

        $payload = $this->normalizePayrollPayload($payrollPayload);
        $now = $createdAt ?: date('Y-m-d H:i:s');

        $id = DB::table('hired_log')->insertGetId([
            'new_recruitment_id' => $newRecruitmentId,
            'karyawan_id' => $karyawanId ? (int) $karyawanId : null,
            'action' => $action,
            'payroll_payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_by' => $createdBy !== null && $createdBy !== '' ? (string) $createdBy : null,
            'created_at' => $now,
        ]);

        return HiredLog::query()->find($id);
    }

    public function normalizePayrollPayload($payrollPayload): array
    {
        if (is_string($payrollPayload) && trim($payrollPayload) !== '') {
            $decoded = json_decode($payrollPayload, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        if (!is_array($payrollPayload)) {
            return [];
        }

        // Pertahankan key termasuk nilai 0, false, '', null — jangan array_filter.
        return $payrollPayload;
    }

    public function listByRecruitment(int $newRecruitmentId)
    {
        if (!$this->tableReady()) {
            return collect();
        }

        return HiredLog::query()
            ->where('new_recruitment_id', $newRecruitmentId)
            ->orderByDesc('id')
            ->get();
    }

    public function canAccessPayrollLog($grade = null, $departmentId = null, $userId = null): bool
    {
        $gradeNorm = strtoupper(trim(str_replace('_', ' ', (string) $grade)));
        if (in_array($gradeNorm, ['MANAGER', 'SENIOR MANAGER', 'DIRECTOR'], true)) {
            return true;
        }

        $departmentName = '';
        if ($departmentId) {
            $departmentName = (string) (DB::table('master_divisi')->where('id', $departmentId)->value('nama_divisi') ?? '');
        }
        if ($departmentName === '' && $userId) {
            $employee = MasterKaryawan::query()->where('id', $userId)->first(['department', 'id_department', 'grade']);
            if ($employee) {
                $departmentName = (string) ($employee->department ?? '');
                $gradeNorm = strtoupper(trim(str_replace('_', ' ', (string) ($employee->grade ?? ''))));
                if (in_array($gradeNorm, ['MANAGER', 'SENIOR MANAGER', 'DIRECTOR'], true)) {
                    return true;
                }
            }
        }

        return (bool) preg_match('/\b(hrd|hr|payroll|finance|people|people\s*ops|hc)\b/i', $departmentName);
    }

    public function presentLog(HiredLog $log, bool $canViewSensitive): array
    {
        $payload = $log->payroll_payload;
        if (!$canViewSensitive) {
            $payload = $this->maskSensitivePayload($payload);
        }

        return [
            'id' => $log->id,
            'new_recruitment_id' => $log->new_recruitment_id,
            'karyawan_id' => $log->karyawan_id,
            'action' => $log->action,
            'payroll_payload' => $payload,
            'created_by' => $log->created_by,
            'created_at' => optional($log->created_at)->format('Y-m-d H:i:s') ?: $log->getAttributes()['created_at'] ?? null,
        ];
    }

    public function maskSensitivePayload(array $payload): array
    {
        foreach (self::SENSITIVE_KEYS as $key) {
            if (array_key_exists($key, $payload)) {
                $payload[$key] = null;
            }
        }

        return $payload;
    }
}
