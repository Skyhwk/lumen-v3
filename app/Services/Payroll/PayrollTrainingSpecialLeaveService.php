<?php

namespace App\Services\Payroll;

use App\Models\Greatday\LeaveRequest;
use App\Models\Greatday\PermissionRequest;
use App\Models\Hr\HrRequest;
use App\Models\MasterKaryawan;
use App\Services\Hr\HrTableMode;
use App\Services\Hr\WorkflowStatus;
use Carbon\Carbon;

/**
 * Penyesuaian potongan absen Training untuk cuti dan izin kegiatan yang disetujui HRD.
 */
final class PayrollTrainingSpecialLeaveService
{
    /** Also returns whether ordinary absence adjustments should be skipped. */
    public static function applyTenureExemptionToPreviewRow(object $row, string $periodeYm): bool
    {
        if (($row->status_karyawan ?? '') !== 'Training' || empty($row->karyawan_is_active) || !empty($row->payroll_id)) {
            return false;
        }

        $joinDate = self::formatYmd($row->training_join_date ?? null);
        if ($joinDate === null || !preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/', $joinDate)
            || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodeYm)) {
            return false;
        }

        $periodEnd = PayrollWorkingDaysService::periodBounds($periodeYm, $row->training_grade ?? null)['end'];
        $exemptFrom = Carbon::parse($joinDate)->addYearNoOverflow()->subDay()->toDateString();
        if ($periodEnd < $exemptFrom) {
            return false;
        }

        $row->take_home_pay = round((float) ($row->take_home_pay ?? 0) + (float) ($row->potongan_absen ?? 0), 0);
        $row->potongan_absen = 0;

        return true;
    }

    /**
     * @param  list<int>  $karyawanIds
     * @return array<int, int> karyawan_id => jumlah hari cuti khusus dalam bulan periode
     */
    public static function mapApprovedSpecialLeaveDayCounts(array $karyawanIds, string $periodeYm): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $karyawanIds), fn ($id) => $id > 0)));
        if ($ids === [] || !preg_match('/^\d{4}-\d{2}$/', $periodeYm)) {
            return [];
        }

        $parts = explode('-', $periodeYm);
        $monthStart = sprintf('%s-%s-01', $parts[0], $parts[1]);
        $monthEnd = date('Y-m-t', strtotime($monthStart));

        /** @var array<int, array<string, true>> $datesByKaryawan */
        $datesByKaryawan = [];

        if (HrTableMode::usesLegacyHrTables()) {
            self::collectLegacySpecialLeaveDates($ids, $monthStart, $monthEnd, $datesByKaryawan);
        } else {
            self::collectHrSpecialLeaveDates($ids, $monthStart, $monthEnd, $datesByKaryawan);
        }

        $counts = [];
        foreach ($datesByKaryawan as $karyawanId => $dates) {
            $counts[$karyawanId] = count($dates);
        }

        return $counts;
    }

    /** @return array<int, list<string>> Tanggal per pengajuan izin kegiatan yang disetujui HRD. */
    public static function mapApprovedEventLeaveDates(array $karyawanIds, string $periodeYm): array
    {
        if ($karyawanIds === [] || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodeYm)) {
            return [];
        }

        $start = $periodeYm . '-01';
        $end = date('Y-m-t', strtotime($start));
        if (HrTableMode::usesLegacyHrTables()) {
            $requests = PermissionRequest::query()
                ->whereIn('employee_id', $karyawanIds)
                ->where('type', 'Event Leave')
                ->where('is_active', true)
                ->where('status', WorkflowStatus::APPROVED_HRD)
                ->whereBetween('start_date', [$start, $end])
                ->get(['employee_id as karyawan_id', 'start_date']);
        } else {
            $requests = HrRequest::query()
                ->join('hr_permission_detail as permission', 'permission.request_id', '=', 'hr_request.id')
                ->whereIn('hr_request.karyawan_id', $karyawanIds)
                ->where('hr_request.request_type', HrRequest::TYPE_PERMISSION)
                ->where('hr_request.is_active', true)
                ->where('hr_request.status', WorkflowStatus::APPROVED_HRD)
                ->where('permission.permission_kind', 'event')
                ->whereBetween('permission.start_date', [$start, $end])
                ->get(['hr_request.karyawan_id', 'permission.start_date']);
        }

        $dates = [];
        foreach ($requests as $request) {
            $dates[(int) $request->karyawan_id][] = substr((string) $request->start_date, 0, 10);
        }
        return $dates;
    }

    /** @return array<int, list<string>> Tanggal cuti tahunan/mendesak di hari kerja sejak genap 12 bulan. */
    public static function mapApprovedAnnualLeaveDates(array $karyawanIds, string $periodeYm): array
    {
        if ($karyawanIds === [] || !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodeYm)) {
            return [];
        }

        $employees = MasterKaryawan::query()->whereIn('id', $karyawanIds)
            ->where('status_karyawan', 'Training')
            ->whereNotNull('tgl_mulai_kerja')
            ->get(['id', 'tgl_mulai_kerja', 'grade', 'id_jabatan', 'id_department'])->keyBy('id');

        $periods = [];
        foreach ($employees as $employee) {
            $join = self::formatYmd($employee->tgl_mulai_kerja);
            if ($join === null || !preg_match('/^[1-9]\d{3}-\d{2}-\d{2}$/', $join)) {
                continue;
            }

            $bounds = PayrollWorkingDaysService::periodBounds($periodeYm, $employee->grade);
            $anniversary = Carbon::parse($join)->addYearNoOverflow()->toDateString();
            if ($anniversary <= $bounds['end']) {
                $periods[$employee->id] = ['start' => max($bounds['start'], $anniversary), 'end' => $bounds['end']];
            }
        }

        if ($periods === []) {
            return [];
        }

        if (HrTableMode::usesLegacyHrTables()) {
            $table = 'leave_requests';
            $query = LeaveRequest::query()->whereIn('employee_id', array_keys($periods))
                ->whereIn('type', ['Annual Leave', 'Urgent Leave'])
                ->where('is_active', true)->where('status', WorkflowStatus::APPROVED_HRD)
                ->select('employee_id as karyawan_id', 'start_date', 'end_date');
        } else {
            $table = 'leave_detail';
            $query = HrRequest::query()->join('hr_leave_detail as leave_detail', 'leave_detail.request_id', '=', 'hr_request.id')
                ->whereIn('hr_request.karyawan_id', array_keys($periods))
                ->where('hr_request.request_type', HrRequest::TYPE_LEAVE)
                ->where('hr_request.is_active', true)->where('hr_request.status', WorkflowStatus::APPROVED_HRD)
                ->whereIn('leave_detail.leave_kind', ['annual', 'urgent'])
                ->select('hr_request.karyawan_id', 'leave_detail.start_date', 'leave_detail.end_date');
        }

        $leaves = $query->where($table . '.start_date', '<=', max(array_column($periods, 'end')))
            ->whereRaw("COALESCE({$table}.end_date, {$table}.start_date) >= ?", [min(array_column($periods, 'start'))])
            ->get();

        $dates = [];
        foreach ($leaves as $leave) {
            $period = $periods[$leave->karyawan_id];
            $start = self::formatYmd($leave->start_date);
            self::addDatesInRange(
                $dates, (int) $leave->karyawan_id, $start, self::formatYmd($leave->end_date) ?? $start,
                $period['start'], $period['end']
            );
        }

        $workDates = PayrollWorkingDaysService::mapExpectedWorkDateIndexes($employees->only(array_keys($dates)), $periodeYm);
        foreach ($dates as $id => $leaveDates) {
            $dates[$id] = array_keys(array_intersect_key($leaveDates, $workDates[$id] ?? []));
        }

        return $dates;
    }

    public static function applyToPreviewRow(object $row, int $specialLeaveDays, array $eventDates = [], ?array $presentDates = null, array $annualLeaveDates = []): void
    {
        if (($row->status_karyawan ?? '') !== 'Training' || !empty($row->payroll_id)) {
            return;
        }

        $hariKerja = (float) ($row->hari_kerja ?? 0);
        $tidakHadir = (float) ($row->tidak_hadir ?? 0);
        if ($hariKerja <= 0) {
            return;
        }

        $annualLeaveDays = $presentDates === null ? 0 : count(array_diff($annualLeaveDates, $presentDates));
        $annualExcuse = min($annualLeaveDays, $tidakHadir);
        $tidakHadir -= $annualExcuse;

        $eventDays = 0.0;
        $eventDates = array_diff($eventDates, $annualLeaveDates);
        if ($eventDates !== [] && $presentDates !== null) {
            // Ganti satu hari absen penuh jika tanggal izin sudah masuk hitungan tidak hadir.
            $eventAbsences = count(array_diff(array_unique($eventDates), $presentDates));
            $tidakHadir = max(0, $tidakHadir - $eventAbsences);
            $eventDays = count($eventDates) * 0.5;
        }

        $excuse = min($specialLeaveDays, $tidakHadir);
        if ($excuse <= 0 && $eventDays <= 0 && $annualExcuse <= 0) {
            return;
        }

        $fullAbsences = $tidakHadir - $excuse;
        $gajiPokok = (float) ($row->gaji_pokok ?? 0);
        $tunjangan = (float) ($row->tunjangan_kerja ?? 0);
        $eventDeduction = round(($gajiPokok + $tunjangan) / $hariKerja * $eventDays, 0);
        $newPotongan = self::calcPotonganAbsen($gajiPokok, $tunjangan, $hariKerja, $fullAbsences) + $eventDeduction;
        $oldPotongan = (float) ($row->potongan_absen ?? 0);
        $row->tidak_hadir = $fullAbsences + $eventDays;
        $row->potongan_absen = $newPotongan;
        $row->take_home_pay = round((float) ($row->take_home_pay ?? 0) + ($oldPotongan - $newPotongan), 0);
        if ($excuse > 0) {
            $row->cuti_khusus_tidak_dipotong = $excuse;
        }
    }

    public static function calcPotonganAbsen(float $gajiPokok, float $tunjangan, float $hariKerja, float $tidakHadir): float
    {
        if ($hariKerja <= 0 || $tidakHadir <= 0) {
            return 0.0;
        }

        $daily = ($gajiPokok + $tunjangan) / $hariKerja * $tidakHadir;

        return (float) (floor(max(1000, round($daily, 0)) / 1000) * 1000);
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, array<string, true>>  $datesByKaryawan
     */
    private static function collectHrSpecialLeaveDates(
        array $ids,
        string $monthStart,
        string $monthEnd,
        array &$datesByKaryawan
    ): void {
        $leaves = HrRequest::query()
            ->with('leaveDetail')
            ->whereIn('karyawan_id', $ids)
            ->where('request_type', HrRequest::TYPE_LEAVE)
            ->where('is_active', true)
            ->where('status', WorkflowStatus::APPROVED_HRD)
            ->get();

        $maternityTypeIds = MaternityLeavePayrollService::hrMaternityTypeIds();

        foreach ($leaves as $request) {
            $detail = $request->leaveDetail;
            if (!$detail || (string) ($detail->leave_kind ?? '') !== 'special') {
                continue;
            }
            if ($maternityTypeIds !== [] && in_array((int) ($detail->special_leave_type_id ?? 0), $maternityTypeIds, true)) {
                continue;
            }
            $karyawanId = (int) $request->karyawan_id;
            self::addDatesInRange(
                $datesByKaryawan,
                $karyawanId,
                self::formatYmd($detail->start_date ?? null),
                self::formatYmd($detail->end_date ?? null),
                $monthStart,
                $monthEnd
            );
        }
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, array<string, true>>  $datesByKaryawan
     */
    private static function collectLegacySpecialLeaveDates(
        array $ids,
        string $monthStart,
        string $monthEnd,
        array &$datesByKaryawan
    ): void {
        $leaves = LeaveRequest::query()
            ->whereIn('employee_id', $ids)
            ->where('is_active', true)
            ->where('status', WorkflowStatus::APPROVED_HRD)
            ->where('type', 'Special Leave')
            ->get();

        $maternityTypeIds = MaternityLeavePayrollService::legacyMaternityTypeIds();

        foreach ($leaves as $row) {
            if ($maternityTypeIds !== [] && in_array((int) ($row->special_leave_id ?? 0), $maternityTypeIds, true)) {
                continue;
            }
            $karyawanId = (int) $row->employee_id;
            self::addDatesInRange(
                $datesByKaryawan,
                $karyawanId,
                self::formatYmd($row->start_date ?? null),
                self::formatYmd($row->end_date ?? null),
                $monthStart,
                $monthEnd
            );
        }
    }

    /**
     * @param  array<int, array<string, true>>  $datesByKaryawan
     */
    private static function addDatesInRange(
        array &$datesByKaryawan,
        int $karyawanId,
        ?string $start,
        ?string $end,
        string $monthStart,
        string $monthEnd
    ): void {
        if ($start === null || $end === null || $start === '' || $end === '') {
            return;
        }
        if ($end < $monthStart || $start > $monthEnd) {
            return;
        }

        $from = $start < $monthStart ? $monthStart : $start;
        $to = $end > $monthEnd ? $monthEnd : $end;

        try {
            $cursor = Carbon::parse($from)->startOfDay();
            $last = Carbon::parse($to)->startOfDay();
        } catch (\Throwable $e) {
            return;
        }

        while ($cursor->lte($last)) {
            $datesByKaryawan[$karyawanId][$cursor->toDateString()] = true;
            $cursor->addDay();
        }
    }

    /** @param mixed $value */
    private static function formatYmd($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        try {
            return Carbon::parse((string) $value)->toDateString();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
