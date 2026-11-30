<?php

namespace App\Services\Payroll;

use App\Models\Greatday\PermissionRequest;
use App\Models\Hr\HrRequest;
use App\Services\Hr\AbsensiPeriodeService;
use App\Services\Hr\HrTableMode;
use App\Services\Hr\WorkflowStatus;
use Carbon\Carbon;

/**
 * Izin Kegiatan (Event Leave) yang disetujui: bobot potongan absen 0,5 hari per tanggal kerja.
 */
final class PayrollEventLeaveService
{
    /**
     * @param  list<object>  $rows  baris preview showData
     */
    public static function applyToPreviewRows($rows, string $periodeYm): void
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $periodeYm)) {
            return;
        }

        $targets = [];
        foreach ($rows as $row) {
            if (!empty($row->payroll_id)) {
                continue;
            }
            $tidakHadir = (float) ($row->tidak_hadir ?? 0);
            if ($tidakHadir <= 0) {
                continue;
            }
            $kid = (int) ($row->karyawan_id ?? $row->id_karyawan ?? 0);
            if ($kid > 0) {
                $targets[$kid] = true;
            }
        }
        if ($targets === []) {
            return;
        }

        $eventDatesByKaryawan = self::mapApprovedEventLeaveDates(array_keys($targets), $periodeYm);

        foreach ($rows as $row) {
            if (!empty($row->payroll_id)) {
                continue;
            }
            $kid = (int) ($row->karyawan_id ?? $row->id_karyawan ?? 0);
            $eventDates = $eventDatesByKaryawan[$kid] ?? [];
            if ($eventDates === []) {
                continue;
            }
            self::applyToPreviewRow($row, $eventDates, $periodeYm);
        }
    }

    /**
     * @param  array<string, true>  $eventLeaveDates
     */
    public static function applyToPreviewRow(object $row, array $eventLeaveDates, string $periodeYm): void
    {
        if (!empty($row->payroll_id) || $eventLeaveDates === []) {
            return;
        }

        $tidakHadir = (float) ($row->tidak_hadir ?? 0);
        $hariKerja = (float) ($row->hari_kerja ?? 0);
        if ($tidakHadir <= 0 || $hariKerja <= 0) {
            return;
        }

        $karyawanId = (int) ($row->karyawan_id ?? $row->id_karyawan ?? 0);
        $idJabatan = isset($row->id_jabatan) ? (int) $row->id_jabatan : null;
        $grade = isset($row->karyawan_grade) ? (string) $row->karyawan_grade : null;

        $masukIndex = PayrollWorkingDaysService::decodeMasukKerjaDateIndex($row->masuk_kerja_dates ?? null);
        $eligible = $karyawanId > 0
            ? PayrollWorkingDaysService::eligibleWorkDateIndexForKaryawan($karyawanId, $periodeYm, $idJabatan, null, $grade)
            : PayrollWorkingDaysService::eligibleWorkDateIndex($periodeYm, $idJabatan, $grade);

        $qualifying = self::countQualifyingEventLeaveDays($eventLeaveDates, $eligible, $masukIndex, $tidakHadir);
        if ($qualifying <= 0) {
            return;
        }

        // Kolom tidak_hadir: absen selain Izin Kegiatan (jangan diisi bobot 0,5).
        $tidakHadirKolom = PayrollWorkingDaysService::tidakHadirSelainIzinKegiatan($tidakHadir, $qualifying);
        // Potongan Absen / THP: non-izin + (izin kegiatan × 0,5).
        $bobotPotongan = PayrollWorkingDaysService::weightedTidakHadir($tidakHadir, $qualifying);

        $oldPotongan = (float) ($row->potongan_absen ?? 0);
        $isEligiblePotongan = self::isPotonganAbsenEligible($row);

        if ($isEligiblePotongan && $bobotPotongan > 0) {
            $newPotongan = PayrollTrainingSpecialLeaveService::calcPotonganAbsen(
                (float) ($row->gaji_pokok ?? 0),
                (float) ($row->tunjangan_kerja ?? 0),
                $hariKerja,
                $bobotPotongan
            );
        } else {
            $newPotongan = 0.0;
        }

        $row->tidak_hadir = $tidakHadirKolom;
        $row->potongan_absen = $newPotongan;
        $row->take_home_pay = round((float) ($row->take_home_pay ?? 0) + ($oldPotongan - $newPotongan), 0);
        $row->izin_kegiatan_hari = $qualifying;
        $row->izin_kegiatan_bobot_hari = $qualifying * PayrollWorkingDaysService::EVENT_LEAVE_ABSENCE_WEIGHT;
    }

    /**
     * @param  array<string, true>  $eventLeaveDates
     * @param  array<string, true>  $eligibleWorkDates
     * @param  array<string, true>  $masukDates
     */
    public static function countQualifyingEventLeaveDays(
        array $eventLeaveDates,
        array $eligibleWorkDates,
        array $masukDates,
        float $tidakHadir
    ): int {
        if ($tidakHadir <= 0 || $eventLeaveDates === []) {
            return 0;
        }

        $count = 0;
        foreach ($eventLeaveDates as $ymd => $_) {
            if (!isset($eligibleWorkDates[$ymd])) {
                continue;
            }
            if (isset($masukDates[$ymd])) {
                continue;
            }
            $count++;
        }

        return (int) min($count, (int) floor($tidakHadir + 1e-9));
    }

    /**
     * @param  list<int>  $karyawanIds
     * @return array<int, array<string, true>>
     */
    public static function mapApprovedEventLeaveDates(array $karyawanIds, string $periodeYm): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $karyawanIds), fn ($id) => $id > 0)));
        if ($ids === [] || !preg_match('/^\d{4}-\d{2}$/', $periodeYm)) {
            return [];
        }

        /** @var array<int, array<string, true>> $datesByKaryawan */
        $datesByKaryawan = [];

        if (HrTableMode::usesLegacyHrTables()) {
            self::collectLegacyEventLeaveDates($ids, $periodeYm, $datesByKaryawan);
        } else {
            self::collectHrEventLeaveDates($ids, $periodeYm, $datesByKaryawan);
        }

        return $datesByKaryawan;
    }

    private static function isPotonganAbsenEligible(object $row): bool
    {
        $status = (string) ($row->status_karyawan ?? '');
        $isActive = (int) ($row->karyawan_is_active ?? 1) === 1;
        if (!$isActive) {
            return true;
        }

        return !in_array($status, ['Permanent', 'Contract', 'Special'], true);
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, array<string, true>>  $datesByKaryawan
     */
    private static function collectHrEventLeaveDates(array $ids, string $periodeYm, array &$datesByKaryawan): void
    {
        $boundsByGrade = [];
        $requests = HrRequest::query()
            ->with(['permissionDetail', 'karyawan:id,grade'])
            ->whereIn('karyawan_id', $ids)
            ->where('request_type', HrRequest::TYPE_PERMISSION)
            ->where('is_active', true)
            ->where('status', WorkflowStatus::APPROVED_HRD)
            ->get();

        foreach ($requests as $request) {
            $detail = $request->permissionDetail;
            if (!$detail) {
                continue;
            }
            $kind = strtolower(trim((string) ($detail->permission_kind ?? '')));
            if ($kind === 'sick' || $kind === 'late') {
                continue;
            }

            $karyawanId = (int) $request->karyawan_id;
            $grade = (string) ($request->karyawan->grade ?? '');
            $bounds = self::periodBoundsCached($periodeYm, $grade, $boundsByGrade);

            self::addDatesInRange(
                $datesByKaryawan,
                $karyawanId,
                self::formatYmd($detail->start_date ?? null),
                self::formatYmd($detail->end_date ?? $detail->start_date ?? null),
                $bounds['start'],
                $bounds['end']
            );
        }
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, array<string, true>>  $datesByKaryawan
     */
    private static function collectLegacyEventLeaveDates(array $ids, string $periodeYm, array &$datesByKaryawan): void
    {
        $boundsByGrade = [];
        $rows = PermissionRequest::query()
            ->whereIn('employee_id', $ids)
            ->where('is_active', true)
            ->where('status', WorkflowStatus::APPROVED_HRD)
            ->where('type', 'Event Leave')
            ->get();

        $grades = [];
        if ($rows->isNotEmpty()) {
            $grades = \App\Models\MasterKaryawan::query()
                ->whereIn('id', $ids)
                ->pluck('grade', 'id')
                ->all();
        }

        foreach ($rows as $row) {
            $karyawanId = (int) $row->employee_id;
            $grade = (string) ($grades[$karyawanId] ?? '');
            $bounds = self::periodBoundsCached($periodeYm, $grade, $boundsByGrade);

            self::addDatesInRange(
                $datesByKaryawan,
                $karyawanId,
                self::formatYmd($row->start_date ?? null),
                self::formatYmd($row->end_date ?? $row->start_date ?? null),
                $bounds['start'],
                $bounds['end']
            );
        }
    }

    /**
     * @param  array<string, array{start: string, end: string}>  $cache
     * @return array{start: string, end: string}
     */
    private static function periodBoundsCached(string $periodeYm, ?string $grade, array &$cache): array
    {
        $key = AbsensiPeriodeService::normalizeGrade($grade);
        if (!isset($cache[$key])) {
            $cache[$key] = PayrollWorkingDaysService::periodBounds($periodeYm, $grade);
        }

        return $cache[$key];
    }

    /**
     * @param  array<int, array<string, true>>  $datesByKaryawan
     */
    private static function addDatesInRange(
        array &$datesByKaryawan,
        int $karyawanId,
        ?string $start,
        ?string $end,
        string $periodStart,
        string $periodEnd
    ): void {
        if ($start === null || $start === '') {
            return;
        }
        if ($end === null || $end === '') {
            $end = $start;
        }
        if ($end < $periodStart || $start > $periodEnd) {
            return;
        }

        $from = $start < $periodStart ? $periodStart : $start;
        $to = $end > $periodEnd ? $periodEnd : $end;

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
