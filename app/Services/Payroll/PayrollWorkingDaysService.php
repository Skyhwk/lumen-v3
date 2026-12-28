<?php

namespace App\Services\Payroll;

use App\Models\MasterShiftKaryawan;
use App\Models\PengaturanHariKerjaAbsensi;
use App\Models\RekapLiburKalender;
use App\Models\RekapMasukKerja;
use App\Models\ShiftKaryawan;
use App\Services\Hr\AbsensiPeriodeService;
use App\Services\Hr\MonthlyAbsensiDataBuilder;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class PayrollWorkingDaysService
{
    /** @var array<string, array<int, string>> Cache map id_jabatan => pola_hari_kerja per periode YYYY-MM. */
    private static $polaCacheByPeriode = [];

    public static function clearPolaCache(): void
    {
        self::$polaCacheByPeriode = [];
    }

    /**
     * Ambil seluruh pola hari kerja yang berlaku pada periode tertentu.
     *
     * @return array<int, string> map id_jabatan => pola_hari_kerja
     */
    public static function polaMapForPeriod(?string $periodeYm = null): array
    {
        $periodeKey = self::normalizePeriodeYm($periodeYm);
        if (isset(self::$polaCacheByPeriode[$periodeKey])) {
            return self::$polaCacheByPeriode[$periodeKey];
        }

        $rows = PengaturanHariKerjaAbsensi::query()
            ->active()
            ->berlakuPada($periodeKey)
            ->orderByDesc('berlaku_mulai')
            ->orderByDesc('id')
            ->get(['id_jabatan', 'pola_hari_kerja']);

        $map = [];
        foreach ($rows as $row) {
            $idJabatan = (int) $row->id_jabatan;
            $pola = (string) $row->pola_hari_kerja;
            if ($idJabatan <= 0 || isset($map[$idJabatan])) {
                continue;
            }
            if (array_key_exists($pola, PengaturanHariKerjaAbsensi::POLA_LABELS)) {
                $map[$idJabatan] = $pola;
            }
        }

        self::$polaCacheByPeriode[$periodeKey] = $map;

        return $map;
    }

    /**
     * Ambil pola hari kerja berdasarkan jabatan dan periode tertentu.
     */
    public static function resolvePolaHariKerja(?int $idJabatan, ?string $periodeYm = null): string
    {
        if ($idJabatan === null || $idJabatan <= 0) {
            return PengaturanHariKerjaAbsensi::POLA_SENIN_JUMAT;
        }

        $map = self::polaMapForPeriod($periodeYm);

        return $map[$idJabatan] ?? PengaturanHariKerjaAbsensi::POLA_SENIN_JUMAT;
    }

    private static function normalizePeriodeYm(?string $periodeYm): string
    {
        $trimmed = trim((string) $periodeYm);
        if ($trimmed === '') {
            return date('Y-m');
        }
        if (preg_match('/^(\d{4}-\d{2})/', $trimmed, $match)) {
            return $match[1];
        }

        return PengaturanHariKerjaAbsensi::awalBulan($trimmed)->format('Y-m');
    }

    /** @return list<int> Untuk ambil id-id jabatan yang masuk kerja nya Senin–Sabtu. */
    public static function jabatanIncludeSaturday(?string $periodeYm = null): array
    {
        $map = self::polaMapForPeriod($periodeYm);
        $ids = [];
        foreach ($map as $idJabatan => $pola) {
            if ($pola === PengaturanHariKerjaAbsensi::POLA_SENIN_SABTU) {
                $ids[] = (int) $idJabatan;
            }
        }

        return $ids;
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

    /**
     * Cek apakah suatu jabatan pakenya Shift. Return-nya boolean true/false.
     */
    public static function usesAssignedShifts(?int $idJabatan = null, ?string $periodeYm = null): bool
    {
        return self::resolvePolaHariKerja($idJabatan, $periodeYm) === PengaturanHariKerjaAbsensi::POLA_SHIFT;
    }

    /** Hari kerja expected per karyawan saat generate rekap masuk kerja. */
    public static function expectedHariKerjaForKaryawan(
        int $karyawanId,
        ?int $idJabatan,
        string $periodeYm,
        ?string $grade = null,
        ?int $idDepartment = null,
        ?iterable $rekapRows = null
    ): int {
        return count(self::eligibleWorkDateIndexForKaryawan(
            $karyawanId,
            $periodeYm,
            $idJabatan,
            $rekapRows,
            $grade,
            $idDepartment
        ));
    }

    /**
     * Tanggal yang boleh dihitung sebagai hari masuk berdasarkan kalender & pola HRD jabatan.
     *
     * @return array<string, true>
     */
    public static function eligibleWorkDateIndex(string $periodeYm, ?int $idJabatan, ?string $grade = null, bool $fallbackToWeekdays = false): array
    {
        $includeSaturday = self::resolvePolaHariKerja($idJabatan, $periodeYm) === PengaturanHariKerjaAbsensi::POLA_SENIN_SABTU;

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
     * Kalender hari kerja per karyawan mengikuti pola HRD (Shift = jadwal shift; Senin–Sabtu = kalender + Sabtu minus OFF/Libur).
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
        $pola = self::resolvePolaHariKerja($idJabatan, $periodeYm);

        if ($pola === PengaturanHariKerjaAbsensi::POLA_SHIFT) {
            return self::assignedWorkDateIndex($karyawanId, $periodeYm, $grade);
        }

        $index = self::eligibleWorkDateIndex($periodeYm, $idJabatan, $grade, true);

        if ($pola !== PengaturanHariKerjaAbsensi::POLA_SENIN_SABTU) {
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
        // Leave adjustments must use the same work dates as the active attendance recap.
        $snapshots = RekapMasukKerja::whereIn('karyawan_id', $employees->pluck('id'))
            ->where('bulan', $periodeYm)->where('is_active', true)
            ->whereNotNull('workday_snapshot')->pluck('workday_snapshot', 'karyawan_id');
        foreach ($snapshots as $employeeId => $json) {
            $snapshot = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            if (isset($snapshot['dates']) && is_array($snapshot['dates'])) {
                $indexes[$employeeId] = array_fill_keys($snapshot['dates'], true);
            }
        }
        $employees = $employees->reject(fn ($employee) => isset($indexes[$employee->id]));
        if ($employees->isEmpty()) {
            return $indexes;
        }
        self::polaMapForPeriod($periodeYm);
        $byPeriod = $employees->groupBy(fn($employee) => AbsensiPeriodeService::usesSupervisorPeriod($employee->grade)
            ? AbsensiPeriodeService::GRADE_SUPERVISOR : AbsensiPeriodeService::GRADE_STAFF);
        foreach ($byPeriod as $grade => $periodEmployees) {
            $bounds = self::periodBounds($periodeYm, $grade);
            $shiftsById = ShiftKaryawan::query()->whereIn('karyawan_id', $periodEmployees->pluck('id'))
                ->whereBetween('tanggal', [$bounds['start'], $bounds['end']])
                ->get(['karyawan_id', 'tanggal', 'shift'])->groupBy('karyawan_id');
            $calendars = [];

            foreach ($periodEmployees as $employee) {
                $idJabatan = $employee->id_jabatan !== null ? (int) $employee->id_jabatan : null;
                $pola = self::resolvePolaHariKerja($idJabatan, $periodeYm);
                $shifts = ($shiftsById->get($employee->id) ?? collect())->keyBy('tanggal');

                if ($pola === PengaturanHariKerjaAbsensi::POLA_SHIFT) {
                    $working = $shifts->filter(fn($row) => trim((string) $row->shift) !== ''
                        && !MonthlyAbsensiDataBuilder::isRestDayShift($row->shift));
                    $indexes[$employee->id] = array_fill_keys($working->keys()->all(), true);
                    continue;
                }

                $includesSaturday = $pola === PengaturanHariKerjaAbsensi::POLA_SENIN_SABTU;
                $calendarKey = $includesSaturday ? 1 : 0;
                $calendars[$calendarKey] = $calendars[$calendarKey]
                    ?? self::eligibleWorkDateIndex($periodeYm, $idJabatan, $grade, true);
                $index = $calendars[$calendarKey];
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
            ->keyBy(fn($row) => (string) $row->tanggal);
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
     * Kode shift tidak lagi menimpa aturan hari kerja dari pengaturan HRD.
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
        if ($shift === '' || MonthlyAbsensiDataBuilder::isRestDayShift($shift)) {
            return false;
        }

        if ($tanggal === '') {
            return false;
        }

        $eligible = $eligibleWorkDates ?? self::eligibleWorkDateIndex($periodeYm, $idJabatan);

        return isset($eligible[$tanggal]);
    }

    /**
     * @param  iterable<int, array<string, mixed>>  $rekapRows
     * @param  array<string, true>|null  $eligibleWorkDates
     * @return list<string>
     */
    public static function collectMasukKerjaDates(
        iterable $rekapRows,
        ?int $idJabatan,
        string $periodeYm,
        ?int $karyawanId = null,
        ?string $grade = null,
        ?int $idDepartment = null,
        ?array $eligibleWorkDates = null
    ): array {
        $eligible = $eligibleWorkDates ?? ($karyawanId !== null
            ? self::eligibleWorkDateIndexForKaryawan($karyawanId, $periodeYm, $idJabatan, $rekapRows, $grade, $idDepartment)
            : self::eligibleWorkDateIndex($periodeYm, $idJabatan, $grade, true));
        $usesAssignedShifts = self::usesAssignedShifts($idJabatan, $periodeYm);
        $dates = [];

        foreach ($rekapRows as $data) {
            $row = is_array($data) ? $data : (array) $data;
            $masuk = trim((string) ($row['masuk'] ?? ''));
            $keluar = trim((string) ($row['keluar'] ?? ''));
            if ($masuk === '' || $keluar === '') {
                continue;
            }

            $tanggal = (string) ($row['tanggal'] ?? '');
            $shift = trim((string) ($row['shift'] ?? ''));

            $countsAsPresent = $usesAssignedShifts
                ? ($tanggal !== '' && isset($eligible[$tanggal]) && !MonthlyAbsensiDataBuilder::isRestDayShift($shift))
                : self::shouldCountMasukKerjaDay($tanggal, $shift, $idJabatan, $periodeYm, $eligible);

            if (!$countsAsPresent) {
                continue;
            }

            $dates[] = $tanggal;
        }

        return array_values(array_unique($dates));
    }

    /** Fallback ringan di payroll bila rekap lama belum punya kolom hari_kerja. */
    public static function sqlFallbackHariKerjaFromJabatan(int $monFri, int $monSat, ?string $periodeYm = null): string
    {
        $satIds = self::jabatanIncludeSaturday($periodeYm);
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
     * Hari kerja untuk preview payroll: rekap/payroll dulu, lalu kalender+jabatan bila kolom rekap belum terisi.
     */
    public static function sqlShowDataHariKerja(?string $periodeYm = null): string
    {
        $fromStored = 'IFNULL(rekap_masuk_kerja.hari_kerja, IFNULL(payroll.hari_kerja, 0))';
        if ($periodeYm === null || !preg_match('/^\d{4}-\d{2}$/', $periodeYm)) {
            return $fromStored;
        }

        $counts = self::calendarCountsForMonth($periodeYm);
        $fallback = self::sqlFallbackHariKerjaFromJabatan($counts['mon_fri'], $counts['mon_sat'], $periodeYm);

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
