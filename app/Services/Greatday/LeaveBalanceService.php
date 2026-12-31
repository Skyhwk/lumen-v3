<?php

namespace App\Services\Greatday;

use App\Models\Greatday\LeaveRequest;
use App\Models\Hr\HrLeaveBalanceLedger;
use App\Models\Hr\HrLeaveBalancePeriod;
use App\Models\Hr\HrRequest;
use App\Models\Hr\HrSpecialLeaveType;
use App\Models\MasterKaryawan;
use App\Services\Greatday\LeaveAlpaAttendanceScope;
use App\Services\Hr\HrLeaveBalanceLedgerService;
use App\Services\Hr\HrRequestResolver;
use App\Services\Hr\HrTableMode;
use App\Services\Hr\WorkflowStatus;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Database\QueryException;

class LeaveBalanceService
{
    public const FULL_ANNUAL_QUOTA = 12;

    /** @var list<string> */
    private const ELIGIBLE_STATUS_KEYS = [
        'contract',
        'permanent',
        'khusus',
    ];

    /** Cuti yang memotong kuota/saldo cuti tahunan setelah disetujui HRD */
    public static function countsTowardAnnualBalance(?string $leaveKind): bool
    {
        $kind = $leaveKind ?? 'annual';

        return $kind === 'annual' || $kind === 'urgent';
    }

    public function leaveYearBounds(MasterKaryawan $employee, ?Carbon $asOf = null): array
    {
        $join = $this->joinDate($employee) ?? ($asOf ?? Carbon::now())->copy()->startOfYear();
        $today = ($asOf ?? Carbon::now())->copy()->startOfDay();
        $currentYear = $today->year;

        $anniversaryThisYear = $join->copy()->year($currentYear)->startOfDay();

        if ($today->lt($anniversaryThisYear)) {
            $from = $join->copy()->year($currentYear - 1)->startOfDay();
            $to = $anniversaryThisYear->copy()->subSecond();
        } else {
            $from = $anniversaryThisYear;
            $to = $join->copy()->year($currentYear + 1)->endOfDay();
        }

        return [$from, $to];
    }

    public function isEligibleForAnnualLeave(MasterKaryawan $employee, ?Carbon $asOf = null): bool
    {
        $key = $this->normalizeStatusKey($employee->status_karyawan ?? '');
        if ($key === 'training') {
            $join = $this->joinDate($employee);
            $date = ($asOf ?? Carbon::now())->copy()->startOfDay();

            return $join !== null && $date->gt($join->addYearNoOverflow());
        }

        return in_array($key, self::ELIGIBLE_STATUS_KEYS, true);
    }

    /**
     * Kuota otomatis: Permanent/Khusus dan Training yang sudah berhak = 12.
     * Kontrak: pro-rata bulan penuh masa kerja di periode pertama (<12 bln sebelum period_start), else 12.
     */
    public function computeQuotaDays(MasterKaryawan $employee, Carbon $periodStart, Carbon $periodEnd, ?Carbon $asOf = null): int
    {
        $asOf = ($asOf ?? Carbon::now())->copy()->startOfDay();
        $status = $this->normalizeStatusKey($employee->status_karyawan ?? '');
        $eligibilityDate = $status === 'training' ? $asOf->min($periodEnd->copy()->startOfDay()) : $asOf;
        if (!$this->isEligibleForAnnualLeave($employee, $eligibilityDate)) {
            return 0;
        }

        $join = $this->joinDate($employee);
        if (!$join) {
            return 0;
        }

        if (in_array($status, ['permanent', 'khusus', 'training'], true)) {
            return self::FULL_ANNUAL_QUOTA;
        }

        if ($join->copy()->addMonthsNoOverflow(12)->lte($periodStart)) {
            return self::FULL_ANNUAL_QUOTA;
        }

        $months = $this->completeMonthsBetween($join, $asOf->min($periodEnd->copy()->startOfDay()));
        $months = max(0, min(12, $months));

        return min(self::FULL_ANNUAL_QUOTA, $months);
    }

    public function ensureActivePeriod(MasterKaryawan $employee, ?Carbon $asOf = null): HrLeaveBalancePeriod
    {
        [$from, $to] = $this->leaveYearBounds($employee, $asOf);
        $periodStart = $from->copy()->startOfDay()->toDateString();
        $periodEnd = $to->copy()->startOfDay()->toDateString();
        $request = app()->bound('request') ? app('request') : null;
        $cacheKey = 'leave_balance_period:' . $employee->id . ':' . $periodStart . ':' . ($asOf ? $asOf->toDateString() : 'now');
        if ($request && $request->attributes->has($cacheKey)) {
            return $request->attributes->get($cacheKey);
        }

        $existing = HrLeaveBalancePeriod::query()
            ->where('karyawan_id', $employee->id)
            ->where('period_start', $periodStart)
            ->first();

        if (!$existing) {
            try {
                $existing = HrLeaveBalancePeriod::create([
                    'karyawan_id' => $employee->id,
                    'period_start' => $periodStart,
                    'period_end' => $periodEnd,
                    'quota_days' => $this->computeQuotaDays($employee, $from, $to->copy()->startOfDay(), $asOf),
                    'opening_used_days' => 0,
                    'is_active' => true,
                ]);
            } catch (QueryException $e) {
                if (!self::isDuplicatePeriodException($e)) {
                    throw $e;
                }
                // Request lain mungkin sudah membuat periode yang sama.
                $existing = HrLeaveBalancePeriod::query()->useWritePdo()->lockForUpdate()
                    ->where('karyawan_id', $employee->id)
                    ->where('period_start', $periodStart)->first();
                if (!$existing) {
                    throw $e;
                }
            }
        }

        if ($existing) {
            HrLeaveBalancePeriod::query()
                ->where('karyawan_id', $employee->id)
                ->where('id', '!=', $existing->id)
                ->where('is_active', true)
                ->update(['is_active' => false]);

            if (!$existing->is_active) {
                $existing->is_active = true;
                $existing->save();
            }

            $needsTrainingQuota = (int) $existing->quota_days === 0
                && $this->normalizeStatusKey($employee->status_karyawan ?? '') === 'training'
                && $this->isEligibleForAnnualLeave($employee, $asOf);

            if ($existing->opening_source === null || $needsTrainingQuota) {
                $existing->quota_days = $this->computeQuotaDays($employee, $from, $to->copy()->startOfDay(), $asOf);
                $existing->save();
            }

            $period = $existing->fresh();
            if ($request) {
                $request->attributes->set($cacheKey, $period);
            }
            return $period;
        }
    }

    public static function isDuplicatePeriodException(QueryException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1062
            && str_contains($e->getMessage(), 'hr_leave_balance_karyawan_period');
    }

    public function summary(MasterKaryawan $employee): array
    {
        $period = $this->ensureActivePeriod($employee);
        [$from, $to] = $this->leaveYearBounds($employee);

        $openingUsed = (int) $period->opening_used_days;
        $systemUsed = $this->systemUsedDays($employee, $period);
        $preCutoverUsed = $this->preCutoverApprovedAnnualDays($employee, $period);
        $reservedUsed = $this->reservedAnnualLeaveWeekdays($employee, $period);
        $ledger = app(HrLeaveBalanceLedgerService::class);
        $ledgerTotals = $ledger->totalsForSummary($employee, $period);
        $ledgerNet = $ledgerTotals['ledger_net'];
        $alpaDays = $ledgerTotals['alpa_days'];
        $adjustmentNet = $ledger->adjustmentNetDaysForPeriod($period);
        $manualUsed = $openingUsed + $preCutoverUsed + $adjustmentNet;
        $quota = (int) $period->quota_days;
        // Saldo tampilan: cuti Approved HRD (app + manual/cutover) + opening & ledger.
        $totalUsed = $openingUsed + $systemUsed + $preCutoverUsed + $ledgerNet;
        $remaining = max(0, $quota - $totalUsed);

        return [
            'eligible' => $this->isEligibleForAnnualLeave($employee),
            'status_karyawan' => $employee->status_karyawan,
            'period_start' => $this->formatDateYmd($period->period_start),
            'period_end' => $this->formatDateYmd($period->period_end),
            'quota_days' => $quota,
            'opening_used_days' => $openingUsed,
            'manual_used_days' => max(0, $manualUsed),
            'pre_cutover_used_days' => $preCutoverUsed,
            'manual_adjustment_days' => $adjustmentNet,
            'system_used_days' => $systemUsed,
            'pending_used_days' => $reservedUsed,
            'reserved_used_days' => $reservedUsed,
            'ledger_used_days' => $ledgerTotals['ledger_used_days'],
            'alpa_days' => $alpaDays,
            'ledger_net_days' => $ledgerNet,
            'leave_alpa_exempt' => LeaveAlpaAttendanceScope::isExemptFromAlpaLedger($employee),
            'used_days' => $totalUsed,
            'remaining_days' => $remaining,
            'sisa_cuti' => $remaining,
            'jumlah_cuti' => $totalUsed,
            'reset_label' => $period->notes ?: $this->defaultResetLabel($period),
            'has_opening_balance' => $openingUsed > 0,
            'cutover_at' => config('greatday.leave_balance_cutover_at'),
        ];
    }

    /**
     * @return array{items: list<array<string, mixed>>, has_more: bool}
     */
    public function usageLedger(MasterKaryawan $employee, int $page = 1, int $perPage = 20): array
    {
        $period = $this->ensureActivePeriod($employee);
        $items = [];

        if ((int) $period->opening_used_days > 0) {
            $items[] = [
                'kind' => 'opening_balance',
                'title' => 'Cuti terpakai sebelum pencatatan sistem',
                'days' => (int) $period->opening_used_days,
                'date_label' => null,
                'status' => 'recorded',
                'request_id' => null,
            ];
        }

        foreach ($this->reservedAnnualLeaveRows($employee, $period) as $row) {
            $days = $this->countWeekdays($row['start_date'] ?? null, $row['end_date'] ?? null);
            if ($days <= 0) {
                continue;
            }
            $rowStatus = $row['status'] ?? WorkflowStatus::PENDING;
            $title = $rowStatus === WorkflowStatus::APPROVED_ATASAN
                ? 'Cuti tahunan (menunggu HRD)'
                : 'Cuti tahunan (menunggu persetujuan)';
            $items[] = [
                'kind' => 'leave_request',
                'title' => $title,
                'days' => $days,
                'date_label' => $this->formatDateRange($row['start_date'] ?? null, $row['end_date'] ?? null),
                'status' => $rowStatus,
                'request_id' => $row['id'] ?? null,
                'no_document' => $row['no_document'] ?? null,
            ];
        }

        foreach ($this->preCutoverApprovedAnnualLeaveRows($employee, $period) as $row) {
            $days = $this->countWeekdays($row['start_date'] ?? null, $row['end_date'] ?? null);
            if ($days <= 0) {
                continue;
            }
            $items[] = [
                'kind' => 'leave_request',
                'title' => $row['title'] ?? 'Cuti tahunan (manual)',
                'days' => $days,
                'date_label' => $this->formatDateRange($row['start_date'] ?? null, $row['end_date'] ?? null),
                'status' => $row['status'] ?? '',
                'request_id' => $row['id'] ?? null,
                'no_document' => $row['no_document'] ?? null,
            ];
        }

        $requests = $this->approvedAnnualLeaveRows($employee, $period);
        foreach ($requests as $row) {
            $days = $this->countWeekdays($row['start_date'] ?? null, $row['end_date'] ?? null);
            if ($days <= 0) {
                continue;
            }
            $items[] = [
                'kind' => 'leave_request',
                'title' => $row['title'] ?? 'Cuti tahunan',
                'days' => $days,
                'date_label' => $this->formatDateRange($row['start_date'] ?? null, $row['end_date'] ?? null),
                'status' => $row['status'] ?? '',
                'request_id' => $row['id'] ?? null,
                'no_document' => $row['no_document'] ?? null,
            ];
        }

        $skipAlpaInLedger = LeaveAlpaAttendanceScope::isExemptFromAlpaLedger($employee);
        foreach (app(HrLeaveBalanceLedgerService::class)->ledgerRowsForPeriod($period) as $ledgerRow) {
            if ($skipAlpaInLedger && $ledgerRow['entry_type'] === 'alpa') {
                continue;
            }
            $delta = (int) $ledgerRow['days_delta'];
            $kind = $ledgerRow['entry_type'] === 'alpa' ? 'ledger_alpa' : 'ledger_adjustment';
            $title = $ledgerRow['entry_type'] === 'alpa' ? 'Alpa (potong cuti)' : 'Koreksi HRD';
            $items[] = [
                'kind' => $kind,
                'title' => $title,
                'days' => abs($delta),
                'days_signed' => $delta,
                'date_label' => $ledgerRow['reference_date'],
                'status' => $ledgerRow['notes'],
                'ledger_id' => $ledgerRow['id'],
            ];
        }

        usort($items, function ($a, $b) {
            $ka = $a['kind'] === 'opening_balance' ? '0000' : ($a['date_label'] ?? '9999');
            $kb = $b['kind'] === 'opening_balance' ? '0000' : ($b['date_label'] ?? '9999');

            return strcmp($kb, $ka);
        });

        $offset = ($page - 1) * $perPage;
        $slice = array_slice($items, $offset, $perPage);
        $hasMore = count($items) > $offset + $perPage;

        return ['items' => $slice, 'has_more' => $hasMore];
    }

    public function remainingAnnualLeaveDays(
        MasterKaryawan $employee,
        ?int $excludeHrRequestId = null,
        ?int $excludeLegacyId = null
    ): int {
        $period = $this->ensureActivePeriod($employee);
        $quota = (int) $period->quota_days;
        $ledgerTotals = app(HrLeaveBalanceLedgerService::class)->totalsForSummary($employee, $period);
        $ledgerNet = $ledgerTotals['ledger_net'];
        $used = (int) $period->opening_used_days
            + $this->systemUsedDays($employee, $period)
            + $this->preCutoverApprovedAnnualDays($employee, $period)
            + $this->reservedAnnualLeaveWeekdays($employee, $period, $excludeHrRequestId, $excludeLegacyId)
            + $ledgerNet;

        return max(0, $quota - $used);
    }

    /**
     * @return list<string> Y-m-d weekday dates
     */
    public function expandWeekdayDates(?string $start, ?string $end): array
    {
        if (!$start || !$end) {
            return [];
        }

        $from = Carbon::parse($start)->startOfDay();
        $to = Carbon::parse($end)->startOfDay();
        if ($to->lt($from)) {
            return [];
        }

        $out = [];
        foreach (CarbonPeriod::create($from, $to) as $day) {
            if ($day->isWeekday()) {
                $out[] = $day->format('Y-m-d');
            }
        }

        return $out;
    }

    public function countWeekdaysBetween(?string $start, ?string $end): int
    {
        return $this->countWeekdays($start, $end);
    }

    public function countCalendarDaysBetween(?string $start, ?string $end): int
    {
        if (!$start || !$end) {
            return 0;
        }

        $from = Carbon::parse($start)->startOfDay();
        $to = Carbon::parse($end)->startOfDay();
        if ($to->lt($from)) {
            return 0;
        }

        return $from->diffInDays($to) + 1;
    }

    /**
     * Hari kerja cuti PHL (approved + pending) untuk rolling window.
     *
     * @return list<string> Y-m-d
     */
    public function phlLeaveWeekdayDates(
        MasterKaryawan $employee,
        ?int $excludeHrRequestId = null,
        ?int $excludeLegacyId = null
    ): array {
        return $this->leaveWeekdayDatesByKind($employee, 'phl', $excludeHrRequestId, $excludeLegacyId);
    }

    /**
     * @return array{submission_count: int, used_days: int}
     */
    public function specialLeaveUsageStats(
        MasterKaryawan $employee,
        int $specialLeaveTypeId,
        ?int $excludeHrRequestId = null,
        ?int $excludeLegacyId = null
    ): array {
        $submissionCount = 0;
        $usedDays = 0;
        $typeMeta = HrSpecialLeaveType::query()->find($specialLeaveTypeId);
        $durationUnit = $this->normalizeSpecialDurationUnit($typeMeta ? ($typeMeta->duration_unit ?? 'weekday') : 'weekday');

        if (HrTableMode::usesLegacyHrTables()) {
            $query = LeaveRequest::where('employee_id', $employee->id)
                ->where('is_active', true)
                ->where('type', 'Special Leave')
                ->where('special_leave_id', $specialLeaveTypeId)
                ->whereIn('status', [
                    WorkflowStatus::PENDING,
                    WorkflowStatus::APPROVED_ATASAN,
                    WorkflowStatus::APPROVED_HRD,
                ]);

            if ($excludeLegacyId !== null) {
                $query->where('id', '!=', $excludeLegacyId);
            }

            foreach ($query->get() as $row) {
                $submissionCount++;
                $usedDays += $this->countDaysForSpecialType($row->start_date, $row->end_date, $durationUnit);
            }

            return ['submission_count' => $submissionCount, 'used_days' => $usedDays];
        }

        $query = HrRequest::with('leaveDetail')
            ->where('karyawan_id', $employee->id)
            ->where('request_type', HrRequest::TYPE_LEAVE)
            ->where('is_active', true)
            ->whereIn('status', [
                WorkflowStatus::PENDING,
                WorkflowStatus::APPROVED_ATASAN,
                WorkflowStatus::APPROVED_HRD,
            ]);

        if ($excludeHrRequestId !== null) {
            $query->where('id', '!=', $excludeHrRequestId);
        }

        foreach ($query->get() as $row) {
            $detail = $row->leaveDetail;
            if (!$detail || ($detail->leave_kind ?? '') !== 'special') {
                continue;
            }
            if ((int) ($detail->special_leave_type_id ?? 0) !== $specialLeaveTypeId) {
                continue;
            }
            $submissionCount++;
            $usedDays += $this->countDaysForSpecialType(
                $this->formatDateYmd($detail->start_date),
                $this->formatDateYmd($detail->end_date),
                $durationUnit
            );
        }

        return ['submission_count' => $submissionCount, 'used_days' => $usedDays];
    }

    private function normalizeSpecialDurationUnit(?string $unit): string
    {
        $u = strtolower(trim((string) $unit));
        if ($u === 'calendar' || $u === 'open' || $u === 'month') {
            return $u;
        }

        return 'weekday';
    }

    public function countDaysForSpecialType(?string $start, ?string $end, string $durationUnit): int
    {
        if ($durationUnit === 'calendar' || $durationUnit === 'open' || $durationUnit === 'month') {
            return $this->countCalendarDaysBetween($start, $end);
        }

        return $this->countWeekdaysBetween($start, $end);
    }

    /**
     * @return list<string> Y-m-d weekday
     */
    public function leaveWeekdayDatesByKind(
        MasterKaryawan $employee,
        string $leaveKind,
        ?int $excludeHrRequestId = null,
        ?int $excludeLegacyId = null
    ): array {
        $dates = [];
        foreach ($this->leaveRowsByKind($employee, $leaveKind, $excludeHrRequestId, $excludeLegacyId) as $row) {
            if ($leaveKind === 'phl') {
                $dates = array_merge($dates, $this->expandWeekdayDates($row['end_date'] ?? null, $row['end_date'] ?? null));
            } else {
                $dates = array_merge($dates, $this->expandWeekdayDates($row['start_date'] ?? null, $row['end_date'] ?? null));
            }
        }

        $dates = array_values(array_unique($dates));
        sort($dates);

        return $dates;
    }

    /**
     * Rentang tanggal cuti yang “menempati” kalender (PHL = hanya tanggal pengganti / end_date).
     *
     * @return array{0: ?string, 1: ?string} [startYmd, endYmd]
     */
    public function effectiveLeaveSpan(string $leaveKind, ?string $startDate, ?string $endDate): array
    {
        if ($leaveKind === 'phl') {
            $replacement = $this->formatDateYmd($endDate) ?? $this->formatDateYmd($startDate);

            return [$replacement, $replacement];
        }

        return [$this->formatDateYmd($startDate), $this->formatDateYmd($endDate)];
    }

    public function leaveKindForRequestType(string $type): string
    {
        if ($type === 'Special Leave') {
            return 'special';
        }
        if ($type === 'Unpaid Leave') {
            return 'unpaid';
        }
        if ($type === 'Holiday Replacement Leave') {
            return 'phl';
        }
        if ($type === 'Urgent Leave') {
            return 'urgent';
        }

        return 'annual';
    }

    /**
     * Pengajuan cuti aktif (pending + approved) beserta rentang efektif — semua jenis.
     *
     * @return list<array{leave_kind: string, start: string, end: string}>
     */
    public function activeLeaveOccupancyRanges(
        MasterKaryawan $employee,
        ?int $excludeHrRequestId = null,
        ?int $excludeLegacyId = null
    ): array {
        $out = [];

        if (HrTableMode::usesLegacyHrTables()) {
            $query = LeaveRequest::where('employee_id', $employee->id)
                ->where('is_active', true)
                ->whereIn('status', [
                    WorkflowStatus::PENDING,
                    WorkflowStatus::APPROVED_ATASAN,
                    WorkflowStatus::APPROVED_HRD,
                ]);

            if ($excludeLegacyId !== null) {
                $query->where('id', '!=', $excludeLegacyId);
            }

            foreach ($query->get() as $row) {
                $kind = $this->leaveKindForRequestType((string) $row->type);
                [$start, $end] = $this->effectiveLeaveSpan($kind, $row->start_date, $row->end_date);
                if ($start && $end) {
                    $out[] = ['leave_kind' => $kind, 'start' => $start, 'end' => $end];
                }
            }

            return $out;
        }

        $query = HrRequest::with('leaveDetail')
            ->where('karyawan_id', $employee->id)
            ->where('request_type', HrRequest::TYPE_LEAVE)
            ->where('is_active', true)
            ->whereIn('status', [
                WorkflowStatus::PENDING,
                WorkflowStatus::APPROVED_ATASAN,
                WorkflowStatus::APPROVED_HRD,
            ]);

        if ($excludeHrRequestId !== null) {
            $query->where('id', '!=', $excludeHrRequestId);
        }

        foreach ($query->get() as $row) {
            $detail = $row->leaveDetail;
            if (!$detail) {
                continue;
            }
            $kind = (string) ($detail->leave_kind ?? 'annual');
            [$start, $end] = $this->effectiveLeaveSpan(
                $kind,
                $this->formatDateYmd($detail->start_date),
                $this->formatDateYmd($detail->end_date)
            );
            if ($start && $end) {
                $out[] = ['leave_kind' => $kind, 'start' => $start, 'end' => $end];
            }
        }

        return $out;
    }

    /**
     * @return list<array{start_date: ?string, end_date: ?string}>
     */
    private function leaveRowsByKind(
        MasterKaryawan $employee,
        string $leaveKind,
        ?int $excludeHrRequestId,
        ?int $excludeLegacyId
    ): array {
        $legacyType = $this->legacyTypeForLeaveKind($leaveKind);

        if (HrTableMode::usesLegacyHrTables()) {
            $query = LeaveRequest::where('employee_id', $employee->id)
                ->where('is_active', true)
                ->where('type', $legacyType)
                ->whereIn('status', [
                    WorkflowStatus::PENDING,
                    WorkflowStatus::APPROVED_ATASAN,
                    WorkflowStatus::APPROVED_HRD,
                ]);

            if ($excludeLegacyId !== null) {
                $query->where('id', '!=', $excludeLegacyId);
            }

            return $query->get()->map(function ($row) {
                return [
                    'start_date' => $row->start_date,
                    'end_date' => $row->end_date,
                ];
            })->all();
        }

        $query = HrRequest::with('leaveDetail')
            ->where('karyawan_id', $employee->id)
            ->where('request_type', HrRequest::TYPE_LEAVE)
            ->where('is_active', true)
            ->whereIn('status', [
                WorkflowStatus::PENDING,
                WorkflowStatus::APPROVED_ATASAN,
                WorkflowStatus::APPROVED_HRD,
            ]);

        if ($excludeHrRequestId !== null) {
            $query->where('id', '!=', $excludeHrRequestId);
        }

        $out = [];
        foreach ($query->get() as $row) {
            $detail = $row->leaveDetail;
            if (!$detail || ($detail->leave_kind ?? 'annual') !== $leaveKind) {
                continue;
            }
            $out[] = [
                'start_date' => $this->formatDateYmd($detail->start_date),
                'end_date' => $this->formatDateYmd($detail->end_date),
            ];
        }

        return $out;
    }

    private function legacyTypeForLeaveKind(string $leaveKind): string
    {
        if ($leaveKind === 'special') {
            return 'Special Leave';
        }
        if ($leaveKind === 'unpaid') {
            return 'Unpaid Leave';
        }
        if ($leaveKind === 'phl') {
            return 'Holiday Replacement Leave';
        }
        if ($leaveKind === 'urgent') {
            return 'Urgent Leave';
        }

        return 'Annual Leave';
    }

    /**
     * Hari kerja cuti tahunan yang masuk batas pengajuan pada periode aktif.
     *
     * @return list<string>
     */
    public function annualLeaveWeekdayDates(
        MasterKaryawan $employee,
        ?int $excludeHrRequestId = null,
        ?int $excludeLegacyId = null
    ): array {
        $period = $this->ensureActivePeriod($employee);
        $dates = [];

        foreach ($this->approvedAnnualLeaveRows($employee, $period, false) as $row) {
            if ($excludeHrRequestId !== null && (int) ($row['id'] ?? 0) === $excludeHrRequestId) {
                continue;
            }
            $dates = array_merge($dates, $this->expandWeekdayDates($row['start_date'] ?? null, $row['end_date'] ?? null));
        }

        foreach ($this->reservedAnnualLeaveRows($employee, $period, $excludeHrRequestId, $excludeLegacyId, false) as $row) {
            $dates = array_merge($dates, $this->expandWeekdayDates($row['start_date'] ?? null, $row['end_date'] ?? null));
        }

        $dates = array_values(array_unique($dates));
        sort($dates);

        return $dates;
    }

    public function systemUsedDays(MasterKaryawan $employee, HrLeaveBalancePeriod $period): int
    {
        $cutover = $this->cutoverAt();
        $periodStart = $this->periodStartAt($period);
        $periodEnd = $this->periodEndAt($period);

        if (HrTableMode::usesLegacyHrTables()) {
            return $this->systemUsedDaysLegacy($employee, $periodStart, $periodEnd, $cutover);
        }

        return $this->systemUsedDaysHr($employee, $periodStart, $periodEnd, $cutover);
    }

    public function preCutoverApprovedAnnualDays(MasterKaryawan $employee, HrLeaveBalancePeriod $period): int
    {
        $total = 0;
        foreach ($this->preCutoverApprovedAnnualLeaveRows($employee, $period) as $row) {
            $total += $this->countWeekdays($row['start_date'] ?? null, $row['end_date'] ?? null);
        }

        return $total;
    }

    /**
     * @return Collection<int, MasterKaryawan>
     */
    public function activeEmployeesForRekap(): Collection
    {
        return MasterKaryawan::query()
            ->where('is_active', true)
            ->orderBy('nama_lengkap')
            ->get();
    }

    /**
     * Hari cuti tahunan/mendesak untuk rekap cuti & izin — selaras komponen saldo (opening, pengajuan periode aktif, ledger).
     * Alpa tidak masuk kolom cuti.
     */
    public function cutiDaysForRekapWindow(
        MasterKaryawan $employee,
        Carbon $windowFrom,
        Carbon $windowTo,
        string $filterMode = 'tahun'
    ): int {
        $period = $this->ensureActivePeriod($employee);
        $periodStart = $this->periodStartAt($period);
        $periodEnd = $this->periodEndAt($period);
        $wf = $windowFrom->copy()->startOfDay();
        $wt = $windowTo->copy()->startOfDay();

        if ($wf->gt($periodEnd) || $wt->lt($periodStart)) {
            return $this->cutiDaysFromLeaveDatesOnly($employee, $wf, $wt);
        }

        $total = $this->openingDaysForRekapWindow($period, $wf, $wt, $filterMode);
        $total += $this->approvedAnnualWeekdaysInBalancePeriodOverlap($employee, $period, $wf, $wt);
        $total += $this->adjustmentDaysInRekapWindow((int) $employee->id, $wf, $wt);

        return max(0, $total);
    }

    public function rekapRow(MasterKaryawan $employee): array
    {
        $summary = $this->summary($employee);
        $divisi = $employee->department->nama_divisi ?? $employee->divisi->nama_divisi ?? '';

        return [
            'karyawan_id' => $employee->id,
            'nik' => $employee->nik_karyawan,
            'nama_lengkap' => $employee->nama_lengkap,
            'organization_unit' => $divisi,
            'status_karyawan' => $employee->status_karyawan,
            'period_start' => $summary['period_start'],
            'period_end' => $summary['period_end'],
            'quota_days' => $summary['quota_days'],
            'opening_used_days' => $summary['opening_used_days'],
            'manual_used_days' => $summary['manual_used_days'],
            'system_used_days' => $summary['system_used_days'],
            'pending_used_days' => $summary['pending_used_days'],
            'ledger_used_days' => $summary['ledger_used_days'],
            'alpa_days' => $summary['alpa_days'],
            'used_days' => $summary['used_days'],
            'remaining_days' => $summary['remaining_days'],
            'eligible' => $summary['eligible'],
        ];
    }

    private function systemUsedDaysHr(MasterKaryawan $employee, Carbon $periodStart, Carbon $periodEnd, Carbon $cutover): int
    {
        $rows = HrRequest::with('leaveDetail')
            ->where('karyawan_id', $employee->id)
            ->where('request_type', HrRequest::TYPE_LEAVE)
            ->where('is_active', true)
            ->where('status', WorkflowStatus::APPROVED_HRD)
            ->where(function ($q) use ($periodStart, $periodEnd, $cutover) {
                $q->whereBetween('created_at', [$periodStart, $periodEnd])
                    ->where('created_at', '>=', $cutover);
            })
            ->get();

        $total = 0;
        foreach ($rows as $row) {
            $detail = $row->leaveDetail;
            if (!$detail || !self::countsTowardAnnualBalance($detail->leave_kind ?? null)) {
                continue;
            }
            $total += $this->countWeekdays(
                $this->formatDateYmd($detail->start_date),
                $this->formatDateYmd($detail->end_date)
            );
        }

        return $total;
    }

    private function systemUsedDaysLegacy(MasterKaryawan $employee, Carbon $periodStart, Carbon $periodEnd, Carbon $cutover): int
    {
        $rows = LeaveRequest::where('employee_id', $employee->id)
            ->where('is_active', true)
            ->whereIn('type', ['Annual Leave', 'Urgent Leave'])
            ->whereBetween('created_at', [$periodStart, $periodEnd])
            ->where('created_at', '>=', $cutover)
            ->get();

        $total = 0;
        foreach ($rows as $row) {
            if ($this->effectiveLegacyLeaveStatus($row) !== WorkflowStatus::APPROVED_HRD) {
                continue;
            }
            $total += $this->countWeekdays($row->start_date, $row->end_date);
        }

        return $total;
    }

    private function effectiveLegacyLeaveStatus(LeaveRequest $row): string
    {
        return HrRequestResolver::hrStatusForLegacyRow('leave_requests', (int) $row->id) ?? $row->status;
    }

    /**
     * @return list<array<string, mixed>>
     */
    /**
     * Hari cuti tahunan dalam alur persetujuan (belum final HRD) — dipakai validasi, tidak mengurangi sisa tampilan.
     */
    private function reservedAnnualLeaveWeekdays(
        MasterKaryawan $employee,
        HrLeaveBalancePeriod $period,
        ?int $excludeHrRequestId = null,
        ?int $excludeLegacyId = null
    ): int {
        $total = 0;
        foreach ($this->reservedAnnualLeaveRows($employee, $period, $excludeHrRequestId, $excludeLegacyId) as $row) {
            $total += $this->countWeekdays($row['start_date'] ?? null, $row['end_date'] ?? null);
        }

        return $total;
    }

    /**
     * Cuti tahunan Pending atau Approved Atasan (belum Approved HRD).
     *
     * @return list<array<string, mixed>>
     */
    private function reservedAnnualLeaveRows(
        MasterKaryawan $employee,
        HrLeaveBalancePeriod $period,
        ?int $excludeHrRequestId = null,
        ?int $excludeLegacyId = null,
        bool $includeUrgent = true
    ): array {
        $periodStart = $this->periodStartAt($period);
        $periodEnd = $this->periodEndAt($period);
        $inPipeline = [WorkflowStatus::PENDING, WorkflowStatus::APPROVED_ATASAN];

        if (HrTableMode::usesLegacyHrTables()) {
            $query = LeaveRequest::where('employee_id', $employee->id)
                ->where('is_active', true)
                ->whereIn('type', $includeUrgent ? ['Annual Leave', 'Urgent Leave'] : ['Annual Leave'])
                ->whereBetween('created_at', [$periodStart, $periodEnd]);

            if ($excludeLegacyId !== null) {
                $query->where('id', '!=', $excludeLegacyId);
            }

            $out = [];
            foreach ($query->orderByDesc('id')->get() as $row) {
                $status = $this->effectiveLegacyLeaveStatus($row);
                if (!in_array($status, $inPipeline, true)) {
                    continue;
                }
                $out[] = [
                    'id' => $row->id,
                    'no_document' => $row->no_document,
                    'start_date' => $row->start_date,
                    'end_date' => $row->end_date,
                    'status' => $status,
                ];
            }

            return $out;
        }

        $query = HrRequest::with('leaveDetail')
            ->where('karyawan_id', $employee->id)
            ->where('request_type', HrRequest::TYPE_LEAVE)
            ->where('is_active', true)
            ->whereIn('status', $inPipeline)
            ->whereBetween('created_at', [$periodStart, $periodEnd]);

        if ($excludeHrRequestId !== null) {
            $query->where('id', '!=', $excludeHrRequestId);
        }

        $rows = $query->orderByDesc('id')->get();
        $out = [];
        foreach ($rows as $row) {
            $detail = $row->leaveDetail;
            $kind = $detail->leave_kind ?? 'annual';
            if (!$detail || !self::countsTowardAnnualBalance($kind) || (!$includeUrgent && $kind === 'urgent')) {
                continue;
            }
            $out[] = [
                'id' => $row->id,
                'no_document' => $row->no_document,
                'start_date' => $this->formatDateYmd($detail->start_date),
                'end_date' => $this->formatDateYmd($detail->end_date),
                'status' => $row->status,
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    /**
     * @return list<array<string, mixed>>
     */
    private function preCutoverApprovedAnnualLeaveRows(MasterKaryawan $employee, HrLeaveBalancePeriod $period): array
    {
        $cutover = $this->cutoverAt();
        $periodStart = $this->periodStartAt($period);
        $periodEnd = $this->periodEndAt($period);

        if (HrTableMode::usesLegacyHrTables()) {
            $models = LeaveRequest::where('employee_id', $employee->id)
                ->where('is_active', true)
                ->whereIn('type', ['Annual Leave', 'Urgent Leave'])
                ->whereBetween('created_at', [$periodStart, $periodEnd])
                ->where('created_at', '<', $cutover)
                ->orderByDesc('id')
                ->get();

            $out = [];
            foreach ($models as $row) {
                $status = $this->effectiveLegacyLeaveStatus($row);
                if ($status !== WorkflowStatus::APPROVED_HRD) {
                    continue;
                }
                $out[] = [
                    'id' => $row->id,
                    'no_document' => $row->no_document,
                    'start_date' => $row->start_date,
                    'end_date' => $row->end_date,
                    'status' => $status,
                    'title' => $row->type === 'Urgent Leave' ? 'Cuti mendesak (manual)' : 'Cuti tahunan (manual)',
                ];
            }

            return $out;
        }

        $rows = HrRequest::with('leaveDetail')
            ->where('karyawan_id', $employee->id)
            ->where('request_type', HrRequest::TYPE_LEAVE)
            ->where('is_active', true)
            ->where('status', WorkflowStatus::APPROVED_HRD)
            ->whereBetween('created_at', [$periodStart, $periodEnd])
            ->where('created_at', '<', $cutover)
            ->orderByDesc('id')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $detail = $row->leaveDetail;
            if (!$detail || !self::countsTowardAnnualBalance($detail->leave_kind ?? null)) {
                continue;
            }
            $out[] = [
                'id' => $row->id,
                'no_document' => $row->no_document,
                'start_date' => $this->formatDateYmd($detail->start_date),
                'end_date' => $this->formatDateYmd($detail->end_date),
                'status' => $row->status,
                'title' => ($detail->leave_kind ?? '') === 'urgent' ? 'Cuti mendesak (manual)' : 'Cuti tahunan (manual)',
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function approvedAnnualLeaveRows(MasterKaryawan $employee, HrLeaveBalancePeriod $period, bool $includeUrgent = true): array
    {
        $cutover = $this->cutoverAt();
        $periodStart = $this->periodStartAt($period);
        $periodEnd = $this->periodEndAt($period);

        if (HrTableMode::usesLegacyHrTables()) {
            $models = LeaveRequest::where('employee_id', $employee->id)
                ->where('is_active', true)
                ->whereIn('type', $includeUrgent ? ['Annual Leave', 'Urgent Leave'] : ['Annual Leave'])
                ->whereBetween('created_at', [$periodStart, $periodEnd])
                ->where('created_at', '>=', $cutover)
                ->orderByDesc('id')
                ->get();

            $out = [];
            foreach ($models as $row) {
                $status = $this->effectiveLegacyLeaveStatus($row);
                if ($status !== WorkflowStatus::APPROVED_HRD) {
                    continue;
                }
                $out[] = [
                    'id' => $row->id,
                    'no_document' => $row->no_document,
                    'start_date' => $row->start_date,
                    'end_date' => $row->end_date,
                    'status' => $status,
                    'title' => $row->type === 'Urgent Leave' ? 'Cuti mendesak' : 'Cuti tahunan',
                ];
            }

            return $out;
        }

        $rows = HrRequest::with('leaveDetail')
            ->where('karyawan_id', $employee->id)
            ->where('request_type', HrRequest::TYPE_LEAVE)
            ->where('is_active', true)
            ->where('status', WorkflowStatus::APPROVED_HRD)
            ->whereBetween('created_at', [$periodStart, $periodEnd])
            ->where('created_at', '>=', $cutover)
            ->orderByDesc('id')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $detail = $row->leaveDetail;
            $kind = $detail->leave_kind ?? 'annual';
            if (!$detail || !self::countsTowardAnnualBalance($kind) || (!$includeUrgent && $kind === 'urgent')) {
                continue;
            }
            $out[] = [
                'id' => $row->id,
                'no_document' => $row->no_document,
                'start_date' => $this->formatDateYmd($detail->start_date),
                'end_date' => $this->formatDateYmd($detail->end_date),
                'status' => $row->status,
                'title' => ($detail->leave_kind ?? '') === 'urgent' ? 'Cuti mendesak' : 'Cuti tahunan',
            ];
        }

        return $out;
    }

    private function cutoverAt(): Carbon
    {
        $raw = config('greatday.leave_balance_cutover_at');
        if (!$raw) {
            return Carbon::create(2026, 4, 1, 0, 0, 0);
        }

        return Carbon::parse($raw)->startOfDay();
    }

    private function joinDate(MasterKaryawan $employee): ?Carbon
    {
        if (!$employee->tgl_mulai_kerja) {
            return null;
        }

        return Carbon::parse($employee->tgl_mulai_kerja)->startOfDay();
    }

    private function normalizeStatusKey(?string $status): string
    {
        $s = strtolower(trim((string) $status));
        if ($s === '') {
            return '';
        }
        if (str_contains($s, 'kontrak') || $s === 'contract') {
            return 'contract';
        }
        if (str_contains($s, 'permanen') || str_contains($s, 'permanent') || str_contains($s, 'tetap')) {
            return 'permanent';
        }
        if (str_contains($s, 'khusus')) {
            return 'khusus';
        }

        return $s;
    }

    private function completeMonthsBetween(Carbon $from, Carbon $to): int
    {
        if ($to->lt($from)) {
            return 0;
        }

        $months = $from->diffInMonths($to);
        if ($from->copy()->addMonths($months)->gt($to)) {
            $months--;
        }

        return max(0, $months);
    }

    private function countWeekdays(?string $start, ?string $end): int
    {
        if (!$start || !$end) {
            return 0;
        }

        $from = Carbon::parse($start)->startOfDay();
        $to = Carbon::parse($end)->startOfDay();
        if ($to->lt($from)) {
            return 0;
        }

        $days = 0;
        foreach (CarbonPeriod::create($from, $to) as $day) {
            if ($day->isWeekday()) {
                $days++;
            }
        }

        return $days;
    }

    private function formatDateRange(?string $start, ?string $end): ?string
    {
        if (!$start && !$end) {
            return null;
        }
        if ($start === $end || !$end) {
            return $start;
        }

        return $start . ' — ' . $end;
    }

    private function defaultResetLabel(HrLeaveBalancePeriod $period): string
    {
        $endCarbon = $this->asCarbon($period->period_end);
        $end = $endCarbon ? $endCarbon->format('d F Y') : null;

        return $end ? "Reset cuti per {$end}" : '';
    }

    private function asCarbon($value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof Carbon ? $value->copy() : Carbon::parse($value);
    }

    private function formatDateYmd($value): ?string
    {
        $carbon = $this->asCarbon($value);

        return $carbon ? $carbon->format('Y-m-d') : null;
    }

    private function openingDaysForRekapWindow(
        HrLeaveBalancePeriod $period,
        Carbon $windowFrom,
        Carbon $windowTo,
        string $filterMode
    ): int {
        $opening = (int) $period->opening_used_days;
        if ($opening <= 0) {
            return 0;
        }

        $periodStart = $this->periodStartAt($period);
        $periodEnd = $this->periodEndAt($period);
        if ($windowFrom->gt($periodEnd) || $windowTo->lt($periodStart)) {
            return 0;
        }

        $mode = strtolower(trim($filterMode));
        if ($mode === 'bulan') {
            return $periodStart->gte($windowFrom) && $periodStart->lte($windowTo) ? $opening : 0;
        }

        return $opening;
    }

    private function approvedAnnualWeekdaysInBalancePeriodOverlap(
        MasterKaryawan $employee,
        HrLeaveBalancePeriod $period,
        Carbon $windowFrom,
        Carbon $windowTo
    ): int {
        $periodStart = $this->periodStartAt($period);
        $periodEnd = $this->periodEndAt($period);
        $total = 0;

        if (HrTableMode::usesLegacyHrTables()) {
            $rows = LeaveRequest::where('employee_id', $employee->id)
                ->where('is_active', true)
                ->whereIn('type', ['Annual Leave', 'Urgent Leave'])
                ->whereBetween('created_at', [$periodStart, $periodEnd])
                ->get();

            foreach ($rows as $row) {
                if ($this->effectiveLegacyLeaveStatus($row) !== WorkflowStatus::APPROVED_HRD) {
                    continue;
                }
                $total += $this->countWeekdaysInWindowOverlap(
                    $row->start_date,
                    $row->end_date,
                    $windowFrom,
                    $windowTo
                );
            }

            return $total;
        }

        $rows = HrRequest::with('leaveDetail')
            ->where('karyawan_id', $employee->id)
            ->where('request_type', HrRequest::TYPE_LEAVE)
            ->where('is_active', true)
            ->where('status', WorkflowStatus::APPROVED_HRD)
            ->whereBetween('created_at', [$periodStart, $periodEnd])
            ->get();

        foreach ($rows as $row) {
            $detail = $row->leaveDetail;
            if (!$detail || !self::countsTowardAnnualBalance($detail->leave_kind ?? null)) {
                continue;
            }
            $total += $this->countWeekdaysInWindowOverlap(
                $this->formatDateYmd($detail->start_date),
                $this->formatDateYmd($detail->end_date),
                $windowFrom,
                $windowTo
            );
        }

        return $total;
    }

    private function cutiDaysFromLeaveDatesOnly(
        MasterKaryawan $employee,
        Carbon $windowFrom,
        Carbon $windowTo
    ): int {
        $fromYmd = $windowFrom->format('Y-m-d');
        $toYmd = $windowTo->format('Y-m-d');
        $total = 0;

        if (HrTableMode::usesLegacyHrTables()) {
            $rows = LeaveRequest::where('employee_id', $employee->id)
                ->where('is_active', true)
                ->whereIn('type', ['Annual Leave', 'Urgent Leave'])
                ->where('start_date', '<=', $toYmd)
                ->where('end_date', '>=', $fromYmd)
                ->get();

            foreach ($rows as $row) {
                if ($this->effectiveLegacyLeaveStatus($row) !== WorkflowStatus::APPROVED_HRD) {
                    continue;
                }
                $total += $this->countWeekdaysInWindowOverlap(
                    $row->start_date,
                    $row->end_date,
                    $windowFrom,
                    $windowTo
                );
            }

            return max(0, $total);
        }

        $rows = HrRequest::with('leaveDetail')
            ->where('karyawan_id', $employee->id)
            ->where('request_type', HrRequest::TYPE_LEAVE)
            ->where('is_active', true)
            ->where('status', WorkflowStatus::APPROVED_HRD)
            ->whereHas('leaveDetail', function ($q) use ($fromYmd, $toYmd) {
                $q->where('start_date', '<=', $toYmd)
                    ->where(function ($q2) use ($fromYmd) {
                        $q2->where('end_date', '>=', $fromYmd)
                            ->orWhere(function ($q3) use ($fromYmd) {
                                $q3->whereNull('end_date')->where('start_date', '>=', $fromYmd);
                            });
                    });
            })
            ->get();

        foreach ($rows as $row) {
            $detail = $row->leaveDetail;
            if (!$detail || !self::countsTowardAnnualBalance($detail->leave_kind ?? null)) {
                continue;
            }
            $total += $this->countWeekdaysInWindowOverlap(
                $this->formatDateYmd($detail->start_date),
                $this->formatDateYmd($detail->end_date),
                $windowFrom,
                $windowTo
            );
        }

        $total += $this->adjustmentDaysInRekapWindow((int) $employee->id, $windowFrom, $windowTo);

        return max(0, $total);
    }

    private function adjustmentDaysInRekapWindow(int $karyawanId, Carbon $windowFrom, Carbon $windowTo): int
    {
        $fromYmd = $windowFrom->format('Y-m-d');
        $toYmd = $windowTo->format('Y-m-d');

        return (int) HrLeaveBalanceLedger::query()
            ->where('karyawan_id', $karyawanId)
            ->where('entry_type', HrLeaveBalanceLedger::TYPE_ADJUSTMENT)
            ->where('is_void', false)
            ->where(function ($q) use ($fromYmd, $toYmd) {
                $q->whereBetween('reference_date', [$fromYmd, $toYmd])
                    ->orWhere(function ($q2) use ($fromYmd, $toYmd) {
                        $q2->whereNull('reference_date')
                            ->whereBetween('created_at', [$fromYmd . ' 00:00:00', $toYmd . ' 23:59:59']);
                    });
            })
            ->sum('days_delta');
    }

    private function countWeekdaysInWindowOverlap(
        ?string $start,
        ?string $end,
        Carbon $windowFrom,
        Carbon $windowTo
    ): int {
        if (!$start) {
            return 0;
        }

        try {
            $from = Carbon::parse($start)->startOfDay();
            $to = Carbon::parse($end ?: $start)->startOfDay();
        } catch (\Throwable $e) {
            return 0;
        }

        if ($to->lt($from)) {
            $tmp = $from;
            $from = $to;
            $to = $tmp;
        }

        if ($from->gt($windowTo) || $to->lt($windowFrom)) {
            return 0;
        }

        $overlapFrom = $from->gt($windowFrom) ? $from : $windowFrom;
        $overlapTo = $to->lt($windowTo) ? $to : $windowTo;

        return $this->countWeekdays(
            $overlapFrom->format('Y-m-d'),
            $overlapTo->format('Y-m-d')
        );
    }

    public function hasApprovedAnnualLeaveOnDate(MasterKaryawan $employee, string $ymd): bool
    {
        $date = Carbon::parse($ymd)->startOfDay();

        if (HrTableMode::usesLegacyHrTables()) {
            $rows = LeaveRequest::where('employee_id', $employee->id)
                ->where('is_active', true)
                ->whereIn('type', ['Annual Leave', 'Urgent Leave'])
                ->where('start_date', '<=', $date->toDateString())
                ->where('end_date', '>=', $date->toDateString())
                ->get();

            foreach ($rows as $row) {
                if ($this->effectiveLegacyLeaveStatus($row) === WorkflowStatus::APPROVED_HRD) {
                    return true;
                }
            }

            return false;
        }

        return HrRequest::query()
            ->where('karyawan_id', $employee->id)
            ->where('request_type', HrRequest::TYPE_LEAVE)
            ->where('is_active', true)
            ->where('status', WorkflowStatus::APPROVED_HRD)
            ->whereHas('leaveDetail', function ($q) use ($date) {
                $ymd = $date->format('Y-m-d');
                $q->where('start_date', '<=', $ymd)
                    ->where(function ($q2) use ($ymd) {
                        $q2->where('end_date', '>=', $ymd)
                            ->orWhere(function ($q3) use ($ymd) {
                                $q3->whereNull('end_date')->where('start_date', $ymd);
                            });
                    })
                    ->where(function ($q4) {
                        $q4->whereIn('leave_kind', ['annual', 'urgent'])
                            ->orWhereNull('leave_kind')
                            ->orWhere('leave_kind', '');
                    });
            })
            ->exists();
    }

    public function hasApprovedPermissionOnDate(MasterKaryawan $employee, string $ymd): bool
    {
        $date = Carbon::parse($ymd)->startOfDay();
        $ymd = $date->format('Y-m-d');

        return HrRequest::query()
            ->where('karyawan_id', $employee->id)
            ->where('request_type', HrRequest::TYPE_PERMISSION)
            ->where('is_active', true)
            ->where('status', WorkflowStatus::APPROVED_HRD)
            ->whereHas('permissionDetail', function ($q) use ($ymd) {
                $q->where('start_date', '<=', $ymd)
                    ->where(function ($q2) use ($ymd) {
                        $q2->where('end_date', '>=', $ymd)
                            ->orWhere(function ($q3) use ($ymd) {
                                $q3->whereNull('end_date')->where('start_date', $ymd);
                            });
                    });
            })
            ->exists();
    }

    private function periodStartAt(HrLeaveBalancePeriod $period): Carbon
    {
        return $this->asCarbon($period->period_start)->startOfDay();
    }

    private function periodEndAt(HrLeaveBalancePeriod $period): Carbon
    {
        return $this->asCarbon($period->period_end)->endOfDay();
    }
}
