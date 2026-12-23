<?php

namespace App\Services\Hr;

use App\Models\EmployeeAdjustmentApplyLog;
use App\Models\HistoryPerubahanKaryawan;
use App\Models\Payroll;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

final class AttendanceJobHistory
{
    private $hasHistory;
    private $hasAdjustments;

    // One job per payroll month, including a supervisor period crossing into the next month.
    public function resolve(int $employeeId, string $month, ?int $current, ?array $snapshot, bool $regenerating, ?string $updatedAt = null): ?int
    {
        if ($snapshot !== null && array_key_exists('id_jabatan', $snapshot)) {
            return $snapshot['id_jabatan'];
        }

        $next = Carbon::parse($month . '-01')->addMonth()->toDateString();
        if ($next > Carbon::today()->toDateString()) {
            return $current;
        }

        $changes = [];
        $this->hasHistory = $this->hasHistory ?? Schema::hasTable('history_perubahan_karyawan');
        if ($this->hasHistory) {
            $manual = HistoryPerubahanKaryawan::where('id_karyawan', $employeeId)
                ->where('created_at', '>=', $next)
                ->whereRaw('COALESCE(id_jabatan_lama, 0) <> COALESCE(id_jabatan_baru, 0)')
                ->orderBy('created_at')->orderBy('id')->first();
            if ($manual && $manual->id_jabatan_lama != $manual->id_jabatan_baru) {
                $changes[] = [(string) $manual->created_at, $manual->id_jabatan_lama];
            }
        }

        $this->hasAdjustments = $this->hasAdjustments
            ?? (Schema::hasTable('employee_adjustment_apply_logs') && Schema::hasTable('salary_adjustment_requests'));
        if ($this->hasAdjustments) {
            $effective = 'COALESCE(r.tanggal_efektif, employee_adjustment_apply_logs.applied_at)';
            $change = EmployeeAdjustmentApplyLog::join('salary_adjustment_requests as r', 'r.id', '=', 'employee_adjustment_apply_logs.request_id')
                ->where('r.employee_id', $employeeId)
                ->where('employee_adjustment_apply_logs.is_success', 1)
                ->where('employee_adjustment_apply_logs.field_name', 'id_jabatan')
                ->whereRaw($effective . ' >= ?', [$next])
                ->orderByRaw($effective)->orderBy('employee_adjustment_apply_logs.id')
                ->first(['employee_adjustment_apply_logs.old_value', 'employee_adjustment_apply_logs.applied_at', 'r.tanggal_efektif']);
            if ($change) {
                $old = json_decode($change->old_value, true);
                $changes[] = [$change->tanggal_efektif ?: $change->applied_at, $old['id_jabatan'] ?? null];
            }
        }

        if ($changes) {
            usort($changes, static fn ($a, $b) => strcmp($a[0], $b[0]));
            if (isset($changes[1]) && substr($changes[0][0], 0, 10) === substr($changes[1][0], 0, 10)
                && $changes[0][1] != $changes[1][1]) {
                throw new \DomainException("Riwayat mutasi dan perubahan jabatan berbeda untuk periode {$month}.");
            }
            if (!empty($changes[0][1])) {
                return (int) $changes[0][1];
            }
            throw new \DomainException("Riwayat jabatan sebelum mutasi tidak lengkap untuk periode {$month}.");
        }

        if ($regenerating) {
            $stored = Payroll::where('id_karyawan', $employeeId)->where('periode_payroll', $month)
                ->where('is_active', true)->value('id_jabatan');
            if ($stored) {
                return (int) $stored;
            }
            if ($this->hasHistory) {
                $lastKnown = HistoryPerubahanKaryawan::where('id_karyawan', $employeeId)
                    ->where('created_at', '<', $next)->orderByDesc('created_at')->orderByDesc('id')
                    ->value('id_jabatan_baru');
                if ($lastKnown && (int) $lastKnown === $current) {
                    return $current;
                }
            }
            if (!$updatedAt || $updatedAt >= $next) {
                throw new \DomainException("Riwayat jabatan periode {$month} tidak tersedia. Periksa rekap sebelum generate ulang.");
            }
        }

        return $current;
    }
}
