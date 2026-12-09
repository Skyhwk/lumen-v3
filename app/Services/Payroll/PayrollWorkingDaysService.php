<?php

namespace App\Services\Payroll;

use App\Models\MasterShiftKaryawan;
use App\Models\RekapLiburKalender;
use App\Models\ShiftKaryawan;
use App\Services\Hr\AbsensiPeriodeService;
use App\Services\Hr\MonthlyAbsensiDataBuilder;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class PayrollWorkingDaysService
{
    /** @return list<int> id_jabatan Senin–Sabtu — dari config/payroll.php (env PAYROLL_JABATAN_INCLUDE_SATURDAY). */
    public static function jabatanIncludeSaturday(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $ids = config('payroll.jabatan_include_saturday', [35, 36, 94]);
        if (!is_array($ids)) {
            $cached = [35, 36, 94];

            return $cached;
        }
        $cached = array_values(array_map('intval', $ids));

        return $cached;
    }

    /** Shift security/24 jam — hari kerja expected = jumlah jadwal shift di bulan. */
    public const PER_SHIFT_CODES = [
        'SHSECURITY',
        'SHSECURITY2',
        'SHSECURITYGO1',
        'SHSECURITYGO2',
        '24jam',
        '24JAM',
    ];

    /** Shift yang masuk kerja dihitung per hari shift (tanpa filter kalender Sen–Jum). */
    public const MASUK_PER_SHIFT_CODES = [
        'SHOB',
        'SHOB2',
        'SHSECURITY',
        'SHSECURITY2',
        'SHSECURITYGO1',
        'SHSECURITYGO2',
        '24jam',
        '24JAM',
    ];

    /**
     * @return array{mon_fri: int, mon_sat: int, dates: list<string>}
     */
    /**
     * @return array{start: string, end: string}
     */
    public static function periodBounds(string $periodeYm, ?string $grade = null): array
    {
        $range = AbsensiPeriodeService::resolveRange($periodeYm, $grade);

        return ['start' => $range['start_ymd'], 'end' => $range['end_ymd']];
    }

    public static function calendarCountsForPeriod(string $periodeYm, ?string $grade = null): array
    {
        if (AbsensiPeriodeService::usesSupervisorPeriod($grade)) {
            $bounds = self::periodBounds($periodeYm, $grade);

            return AbsensiPeriodeService::calendarCountsForRange($bounds['start'], $bounds['end']);
        }

        return self::calendarCountsForMonth($periodeYm);
    }

    public static function calendarCountsForMonth(string $periodeYm): array
    {
        $parts = explode('-', $periodeYm);
        $year = $parts[0] ?? date('Y');
        $month = $parts[1] ?? date('m');

        $record = RekapLiburKalender::where('tahun', $year)
            ->where('is_active', true)
            ->first();

        $monthDates = [];
        if ($record && !empty($record->tanggal)) {
            $decoded = json_decode($record->tanggal, true);
            if (is_array($decoded)) {
                $monthDates = $decoded[$periodeYm] ?? [];
                if (!is_array($monthDates)) {
                    $monthDates = [];
                }
            }
        }

        $normalized = [];
        foreach ($monthDates as $date) {
            if ($date === null || $date === '') {
                continue;
            }
            try {
                $normalized[] = Carbon::parse($date)->format('Y-m-d');
            } catch (\Throwable $e) {
                continue;
            }
        }
        $normalized = array_values(array_unique($normalized));

        $monFri = 0;
        $monSat = 0;
        foreach ($normalized as $ymd) {
            $dow = (int) Carbon::parse($ymd)->dayOfWeekIso; // 1=Mon … 7=Sun
            if ($dow >= 1 && $dow <= 5) {
                $monFri++;
                $monSat++;
            } elseif ($dow === 6) {
                $monSat++;
            }
        }

        $start = Carbon::createFromDate((int) $year, (int) $month, 1)->startOfDay();
        $end = $start->copy()->endOfMonth();
        $inCalendar = array_fill_keys($normalized, true);

        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            if ($day->dayOfWeekIso !== 6) {
                continue;
            }
            $ymd = $day->format('Y-m-d');
            if (isset($inCalendar[$ymd])) {
                continue;
            }
            // Sabtu operasional (35/36/94) bila tidak tercatat libur di kalender bulan ini.
            $monSat++;
        }

        if ($normalized === []) {
            $monFri = self::fallbackWeekdayCount($start, $end, false);
            $monSat = self::fallbackWeekdayCount($start, $end, true);
        }

        return [
            'mon_fri' => $monFri,
            'mon_sat' => $monSat,
            'dates' => $normalized,
        ];
    }

    private static function fallbackWeekdayCount(Carbon $start, Carbon $end, bool $includeSaturday): int
    {
        $count = 0;
        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            $iso = $day->dayOfWeekIso;
            if ($iso >= 1 && $iso <= 5) {
                $count++;
            } elseif ($includeSaturday && $iso === 6) {
                $count++;
            }
        }

        return $count;
    }

    /** @return list<string> */
    public static function perShiftCodes(): array
    {
        $codes = MasterShiftKaryawan::perShiftCodes();

        return $codes !== [] ? $codes : self::PER_SHIFT_CODES;
    }

    /** @return list<string> */
    public static function masukPerShiftCodes(): array
    {
        $codes = MasterShiftKaryawan::masukPerShiftCodes();

        return $codes !== [] ? $codes : self::MASUK_PER_SHIFT_CODES;
    }

    public static function scheduledShiftCount(int $karyawanId, string $periodeYm, ?string $grade = null): int
    {
        $bounds = self::periodBounds($periodeYm, $grade);
        $start = $bounds['start'];
        $end = $bounds['end'];

        return (int) ShiftKaryawan::query()
            ->where('karyawan_id', $karyawanId)
            ->whereBetween('tanggal', [$start, $end])
            ->whereNotNull('shift')
            ->where('shift', '<>', '')
            ->where('shift', '<>', 'off')
            ->whereIn('shift', self::perShiftCodes())
            ->count();
    }

    public static function usesAssignedShifts(?int $idDepartment): bool
    {
        return $idDepartment > 0 && $idDepartment === (int) config('payroll.analyst_department_id', 20);
    }

    /** Hari kerja expected per karyawan saat generate rekap masuk kerja. */
    public static function expectedHariKerjaForKaryawan(
        int $karyawanId,
        ?int $idJabatan,
        string $periodeYm,
        ?string $grade = null,
        ?int $idDepartment = null
    ): int {
        if (self::usesAssignedShifts($idDepartment)) {
            return count(self::assignedWorkDateIndex($karyawanId, $periodeYm, $grade));
        }

        $shiftCount = self::scheduledShiftCount($karyawanId, $periodeYm, $grade);
        if ($shiftCount > 0) {
            return $shiftCount;
        }

        if (in_array($idJabatan, self::jabatanIncludeSaturday(), true)) {
            return count(self::eligibleWorkDateIndexForKaryawan($karyawanId, $periodeYm, $idJabatan, null, $grade));
        }

        $counts = self::calendarCountsForPeriod($periodeYm, $grade);

        return $counts['mon_fri'];
    }

    /**
     * Tanggal yang boleh dihitung sebagai hari masuk (selain shift security/24 jam).
     *
     * @return array<string, true>
     */
    public static function eligibleWorkDateIndex(string $periodeYm, ?int $idJabatan, ?string $grade = null, bool $fallbackToWeekdays = false): array
    {
        $includeSaturday = in_array($idJabatan, self::jabatanIncludeSaturday(), true);

        $counts = self::calendarCountsForPeriod($periodeYm, $grade);
        $index = [];

        foreach ($counts['dates'] as $ymd) {
            $dow = (int) Carbon::parse($ymd)->dayOfWeekIso;
            if ($dow >= 1 && $dow <= 5) {
                $index[$ymd] = true;
            } elseif ($includeSaturday && $dow === 6) {
                $index[$ymd] = true;
            }
        }

        if ($fallbackToWeekdays && $counts['dates'] === []) {
            $bounds = self::periodBounds($periodeYm, $grade);
            for ($day = Carbon::parse($bounds['start']); $day->toDateString() <= $bounds['end']; $day->addDay()) {
                if ($day->isWeekday()) {
                    $index[$day->toDateString()] = true;
                }
            }
        }

        if (!$includeSaturday) {
            return $index;
        }

        $bounds = self::periodBounds($periodeYm, $grade);
        $start = Carbon::parse($bounds['start'])->startOfDay();
        $end = Carbon::parse($bounds['end'])->startOfDay();

        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            if ($day->dayOfWeekIso !== 6) {
                continue;
            }
            $ymd = $day->format('Y-m-d');
            $index[$ymd] = true;
        }

        return $index;
    }

    /**
     * Kalender hari kerja per karyawan (Senin–Sabtu: hari shift off/libur tidak wajib masuk / tidak alpa).
     *
     * @param  iterable<int, array<string, mixed>>|null  $rekapRows
     * @return array<string, true>
     */
    public static function eligibleWorkDateIndexForKaryawan(
        int $karyawanId,
        string $periodeYm,
        ?int $idJabatan,
        ?iterable $rekapRows = null,
        ?string $grade = null,
        ?int $idDepartment = null
    ): array {
        if (self::usesAssignedShifts($idDepartment)) {
            return self::assignedWorkDateIndex($karyawanId, $periodeYm, $grade);
        }

        $index = self::eligibleWorkDateIndex($periodeYm, $idJabatan, $grade);

        if (!in_array($idJabatan, self::jabatanIncludeSaturday(), true)) {
            return $index;
        }

        self::removeScheduledRestDaysFromIndex($index, $karyawanId, $periodeYm, $rekapRows, $grade);

        return $index;
    }

    /** @return array<int, array<string, true>> */
    public static function mapExpectedWorkDateIndexes(Collection $employees, string $periodeYm): array
    {
        if ($employees->isEmpty()) {
            return [];
        }

        $indexes = [];
        $perShiftCodes = self::perShiftCodes();
        $byPeriod = $employees->groupBy(fn ($employee) => AbsensiPeriodeService::usesSupervisorPeriod($employee->grade)
            ? AbsensiPeriodeService::GRADE_SUPERVISOR : AbsensiPeriodeService::GRADE_STAFF);
        foreach ($byPeriod as $grade => $periodEmployees) {
            $bounds = self::periodBounds($periodeYm, $grade);
            $shiftsById = ShiftKaryawan::query()->whereIn('karyawan_id', $periodEmployees->pluck('id'))
                ->whereBetween('tanggal', [$bounds['start'], $bounds['end']])
                ->get(['karyawan_id', 'tanggal', 'shift'])->groupBy('karyawan_id');
            $calendars = [];

            foreach ($periodEmployees as $employee) {
                $shifts = ($shiftsById->get($employee->id) ?? collect())->keyBy('tanggal');
                if (self::usesAssignedShifts($employee->id_department)) {
                    $working = $shifts->filter(fn ($row) => trim((string) $row->shift) !== ''
                        && !MonthlyAbsensiDataBuilder::isRestDayShift($row->shift));
                    $indexes[$employee->id] = array_fill_keys($working->keys()->all(), true);
                    continue;
                }

                $shiftDates = $shifts->filter(fn ($row) => in_array($row->shift, $perShiftCodes, true));
                if ($shiftDates->isNotEmpty()) {
                    $indexes[$employee->id] = array_fill_keys($shiftDates->keys()->all(), true);
                    continue;
                }

                $includesSaturday = in_array((int) $employee->id_jabatan, self::jabatanIncludeSaturday(), true);
                $calendars[$includesSaturday] = $calendars[$includesSaturday]
                    ?? self::eligibleWorkDateIndex($periodeYm, $employee->id_jabatan, $grade, true);
                $index = $calendars[$includesSaturday];
                if ($includesSaturday) {
                    foreach ($shifts as $date => $row) {
                        if (MonthlyAbsensiDataBuilder::isRestDayShift($row->shift ?? null)) {
                            unset($index[$date]);
                        }
                    }
                }

                $indexes[$employee->id] = $index;
            }
        }

        return $indexes;
    }

    /** @return array<string, true> */
    private static function assignedWorkDateIndex(int $karyawanId, string $periodeYm, ?string $grade): array
    {
        $index = [];
        foreach (self::scheduledShiftsByDate($karyawanId, $periodeYm, $grade) as $date => $row) {
            $shift = trim((string) $row->shift);
            if ($shift !== '' && !MonthlyAbsensiDataBuilder::isRestDayShift($shift)) {
                $index[$date] = true;
            }
        }

        return $index;
    }

    private static function scheduledShiftsByDate(int $karyawanId, string $periodeYm, ?string $grade): \Illuminate\Support\Collection
    {
        $bounds = self::periodBounds($periodeYm, $grade);

        return ShiftKaryawan::query()
            ->select('tanggal', 'shift')
            ->where('karyawan_id', $karyawanId)
            ->whereBetween('tanggal', [$bounds['start'], $bounds['end']])
            ->get()
            ->keyBy(fn ($row) => (string) $row->tanggal);
    }

    /**
     * @param  array<string, true>  $index
     * @param  iterable<int, array<string, mixed>>|null  $rekapRows
     */
    private static function removeScheduledRestDaysFromIndex(
        array &$index,
        int $karyawanId,
        string $periodeYm,
        ?iterable $rekapRows = null,
        ?string $grade = null
    ): void {
        foreach (self::scheduledShiftsByDate($karyawanId, $periodeYm, $grade) as $ymd => $row) {
            if (!isset($index[$ymd])) {
                continue;
            }
            if (MonthlyAbsensiDataBuilder::isRestDayShift($row->shift ?? null)) {
                unset($index[$ymd]);
            }
        }

        if ($rekapRows === null) {
            return;
        }

        foreach ($rekapRows as $data) {
            $row = is_array($data) ? $data : (array) $data;
            $tanggal = (string) ($row['tanggal'] ?? '');
            if ($tanggal === '' || !isset($index[$tanggal])) {
                continue;
            }
            if (MonthlyAbsensiDataBuilder::isRestDayShift($row['shift'] ?? null)) {
                unset($index[$tanggal]);
            }
        }
    }

    public static function isMasukPerShift(string $shift): bool
    {
        $shift = strtoupper(trim($shift));
        if ($shift === '') {
            return false;
        }

        $codes = array_map('strtoupper', self::masukPerShiftCodes());

        return in_array($shift, $codes, true);
    }

    /**
     * Apakah tanggal + shift ini masuk ke rekap masuk kerja (setelah absen lengkap).
     *
     * @param  array<string, true>|null  $eligibleWorkDates
     */
    public static function shouldCountMasukKerjaDay(
        string $tanggal,
        string $shift,
        ?int $idJabatan,
        string $periodeYm,
        ?array $eligibleWorkDates = null
    ): bool {
        $shift = trim($shift);
        if ($shift === '' || strcasecmp($shift, 'off') === 0) {
            return false;
        }

        if (self::isMasukPerShift($shift)) {
            return true;
        }

        if ($tanggal === '') {
            return false;
        }

        $eligible = $eligibleWorkDates ?? self::eligibleWorkDateIndex($periodeYm, $idJabatan);

        return isset($eligible[$tanggal]);
    }

    /**
     * @param  iterable<int, array<string, mixed>>  $rekapRows
     * @return list<string>
     */
    public static function collectMasukKerjaDates(
        iterable $rekapRows,
        ?int $idJabatan,
        string $periodeYm,
        ?int $karyawanId = null,
        ?string $grade = null,
        ?int $idDepartment = null
    ): array {
        $eligible = $karyawanId !== null
            ? self::eligibleWorkDateIndexForKaryawan($karyawanId, $periodeYm, $idJabatan, $rekapRows, $grade, $idDepartment)
            : self::eligibleWorkDateIndex($periodeYm, $idJabatan, $grade);
        $usesAssignedShifts = self::usesAssignedShifts($idDepartment);
        $dates = [];

        foreach ($rekapRows as $data) {
            $row = is_array($data) ? $data : (array) $data;
            $masuk = trim((string) ($row['masuk'] ?? ''));
            $keluar = trim((string) ($row['keluar'] ?? ''));
            if ($masuk === '' || $keluar === '') {
                continue;
            }

            $tanggal = (string) ($row['tanggal'] ?? '');
            $shift = (string) ($row['shift'] ?? '');

            $countsAsPresent = $usesAssignedShifts
                ? isset($eligible[$tanggal])
                : self::shouldCountMasukKerjaDay($tanggal, $shift, $idJabatan, $periodeYm, $eligible);

            if (!$countsAsPresent) {
                continue;
            }

            $dates[] = $tanggal;
        }

        return array_values(array_unique($dates));
    }

    /** Fallback ringan di payroll bila rekap lama belum punya kolom hari_kerja. */
    public static function sqlFallbackHariKerjaFromJabatan(int $monFri, int $monSat): string
    {
        $satIds = self::jabatanIncludeSaturday();
        if ($satIds === []) {
            return (string) (int) $monFri;
        }

        return 'CASE WHEN master_karyawan.id_jabatan IN (' . implode(',', $satIds) . ') THEN '
            . (int) $monSat . ' ELSE ' . (int) $monFri . ' END';
    }

    /** Preview payroll: masuk/hari kerja sudah di rekap (generate absensi), tanpa hitung kalender/jabatan di SQL. */
    public static function sqlShowDataMasukKerja(): string
    {
        return 'IFNULL(JSON_LENGTH(rekap_masuk_kerja.tanggal), 0)';
    }

    /**
     * Hari kerja untuk preview payroll: rekap/payroll dulu, lalu kalender+jamatan bila kolom rekap belum terisi.
     */
    public static function sqlShowDataHariKerja(?string $periodeYm = null): string
    {
        $fromStored = 'IFNULL(rekap_masuk_kerja.hari_kerja, IFNULL(payroll.hari_kerja, 0))';
        if ($periodeYm === null || !preg_match('/^\d{4}-\d{2}$/', $periodeYm)) {
            return $fromStored;
        }

        $counts = self::calendarCountsForMonth($periodeYm);
        $fallback = self::sqlFallbackHariKerjaFromJabatan($counts['mon_fri'], $counts['mon_sat']);

        return 'COALESCE(rekap_masuk_kerja.hari_kerja, payroll.hari_kerja, ' . $fallback . ', 0)';
    }

    public static function sqlShowDataTidakHadir(?string $periodeYm = null): string
    {
        $hari = self::sqlShowDataHariKerja($periodeYm);
        $masuk = self::sqlShowDataMasukKerja();

        return 'GREATEST((' . $hari . ' - ' . $masuk . '), 0)';
    }

    /**
     * Kolom preview generate: hitung dari rekap, tapi baris yang sudah submit memakai snapshot payroll.
     */
    public static function sqlPreviewOrStoredHariKerja(?string $periodeYm = null): string
    {
        return 'CASE WHEN payroll.id IS NULL THEN ' . self::sqlShowDataHariKerja($periodeYm)
            . ' ELSE IFNULL(payroll.hari_kerja, 0) END';
    }

    public static function sqlPreviewOrStoredTidakHadir(?string $periodeYm = null): string
    {
        return 'CASE WHEN payroll.id IS NULL THEN ' . self::sqlShowDataTidakHadir($periodeYm)
            . ' ELSE IFNULL(payroll.tidak_hadir, 0) END';
    }
}
