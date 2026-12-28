<?php

namespace App\Services\Hr;

use App\Models\Absensi;
use App\Models\MasterKaryawan;
use App\Models\MasterShiftKaryawan;
use App\Models\ShiftKaryawan;
use App\Services\Hr\HrAttendanceDayExcuseLabels;
use Illuminate\Support\Collection;

class MonthlyAbsensiDataBuilder
{
    public static function isRestDayShift(?string $shift): bool
    {
        $normalized = strtolower(trim((string) $shift));

        return in_array($normalized, ['off', 'libur'], true);
    }

    public static function hariIndonesia(string $tanggal): string
    {
        $hari = date('D', strtotime($tanggal));

        switch ($hari) {
            case 'Sun':
                return 'Minggu';
            case 'Mon':
                return 'Senin';
            case 'Tue':
                return 'Selasa';
            case 'Wed':
                return 'Rabu';
            case 'Thu':
                return 'Kamis';
            case 'Fri':
                return 'Jumat';
            case 'Sat':
                return 'Sabtu';
            default:
                return 'Tidak di ketahui';
        }
    }

    /**
     * @param  bool  $usePayrollPeriod  false = tampilan absensi bulan kalender (1–akhir bulan) untuk semua grade
     * @param  callable|null  $isReportHoliday  Hanya laporan HRD menampilkan scan hari libur.
     * @return array<int, array<string, mixed>>
     */
    public function buildForKaryawan(
        int $karyawanId,
        string $bulanYm,
        bool $usePayrollPeriod = true,
        ?callable $beforeFormat = null,
        ?callable $isReportHoliday = null
    ): array {
        $karyawan = MasterKaryawan::select('id', 'nik_karyawan', 'nama_lengkap', 'grade')->find($karyawanId);
        if (!$karyawan) {
            return [];
        }

        if (!preg_match('/^\d{4}-\d{2}$/', $bulanYm)) {
            return [];
        }

        $gradeForRange = $usePayrollPeriod
            ? ($karyawan->grade ?? null)
            : AbsensiPeriodeService::GRADE_STAFF;

        try {
            $range = AbsensiPeriodeService::resolveRange($bulanYm, $gradeForRange);
        } catch (\InvalidArgumentException $e) {
            return [];
        }

        $startDate = $range['start_ymd'];
        $endDate = $range['end_ymd'];
        $rangeEnd = date('Y-m-d', strtotime($endDate . ' +1 day'));
        $shiftStart = $isReportHoliday ? date('Y-m-d', strtotime($startDate . ' -1 day')) : $startDate;

        $shiftByDate = ShiftKaryawan::query()
            ->select('tanggal', 'shift', 'time_in', 'time_out')
            ->where('karyawan_id', $karyawanId)
            ->whereBetween('tanggal', [$shiftStart, $endDate])
            ->get()
            ->keyBy(fn ($row) => (string) $row->tanggal);

        $absensiByDate = Absensi::query()
            ->select('id', 'karyawan_id', 'tanggal', 'jam', 'kode_kartu', 'kode_mesin')
            ->when($isReportHoliday !== null, fn ($query) => $query->addSelect('status'))
            ->where('karyawan_id', $karyawanId)
            ->whereBetween('tanggal', [$startDate, $rangeEnd])
            ->orderBy('tanggal')
            ->orderBy('jam')
            ->get()
            ->groupBy(fn ($row) => (string) $row->tanggal);

        $namaLabel = $karyawan->nik_karyawan . ' - ' . $karyawan->nama_lengkap;
        $excuseLabels = HrAttendanceDayExcuseLabels::forSingleKaryawan($karyawanId, $startDate, $endDate);
        $data = [];

        for ($tanggal = $startDate; $tanggal <= $endDate; $tanggal = date('Y-m-d', strtotime($tanggal . ' +1 day'))) {
            $rowsToday = $absensiByDate->get($tanggal, collect());
            $shiftRow = $shiftByDate->get($tanggal);
            $shift = $shiftRow ? (string) $shiftRow->shift : null;
            $plus = date('Y-m-d', strtotime($tanggal . ' +1 day'));
            $rowsNext = $absensiByDate->get($plus, collect());

            $calendarHoliday = $isReportHoliday && $isReportHoliday($tanggal);
            if ($isReportHoliday && ($calendarHoliday || self::isRestDayShift($shift))) {
                $previous = $shiftByDate->get(date('Y-m-d', strtotime($tanggal . ' -1 day')));
                $row = $this->buildReportHolidayRow($karyawan, $tanggal, $calendarHoliday, $shiftRow, $previous, $rowsToday, $rowsNext);
                $data[] = $this->mergeExcuseLabel($row, $excuseLabels, $tanggal);
                continue;
            }

            if (self::isRestDayShift($shift)) {
                $data[] = $this->mergeExcuseLabel(
                    $this->composeOffDayRow($namaLabel, $karyawanId, $tanggal, $shift),
                    $excuseLabels,
                    $tanggal
                );

                continue;
            }

            if (MasterShiftKaryawan::is24Jam($shift)) {
                [$masukRow, $keluarRow] = $this->resolve24JamPunches($rowsToday, $rowsNext);
                $checkin = $this->shiftCheckinTime($shiftRow);
                $data[] = $this->mergeExcuseLabel(
                    $this->composeDayRow($namaLabel, $karyawanId, $tanggal, $masukRow, $keluarRow, '24JAM', $checkin),
                    $excuseLabels,
                    $tanggal
                );
            } elseif (MasterShiftKaryawan::isNightShift($shift, $shiftRow->time_in ?? null, $shiftRow->time_out ?? null)) {
                $shiftLabel = strtoupper(trim((string) $shift));
                $checkin = $this->shiftCheckinTime($shiftRow);
                [$masukRow, $keluarRow] = $this->resolveNightShiftPunches($rowsToday, $rowsNext, $shiftRow);
                $data[] = $this->mergeExcuseLabel(
                    $this->composeDayRow($namaLabel, $karyawanId, $tanggal, $masukRow, $keluarRow, $shiftLabel, $checkin),
                    $excuseLabels,
                    $tanggal
                );
            } else {
                $shiftLabel = $shift ?: 'SHREGULAR';
                $checkin = $this->shiftCheckinTime($shiftRow);
                [$masukRow, $keluarRow] = $this->resolveThresholdPunches($rowsToday, $checkin);
                $data[] = $this->mergeExcuseLabel(
                    $this->composeDayRow($namaLabel, $karyawanId, $tanggal, $masukRow, $keluarRow, $shiftLabel, $checkin),
                    $excuseLabels,
                    $tanggal
                );
            }
        }

        // Match mobile punches before the display format drops seconds.
        return array_map(function (array $row) use ($beforeFormat) {
            if ($beforeFormat !== null) {
                $row = $beforeFormat($row);
            }
            $row['masuk'] = $this->formatJamHm($row['masuk']);
            $row['keluar'] = $this->formatJamHm($row['keluar']);
            return $row;
        }, $data);
    }

    /** Scan diurutkan berdasarkan jam untuk laporan Daily, Monthly, dan Excel HRD. */
    public function buildReportHolidayRow(
        $employee,
        string $date,
        bool $calendarHoliday,
        $schedule,
        $previous,
        Collection $today,
        Collection $next
    ): array {
        $code = $schedule->shift ?? null;
        $label = $calendarHoliday ? 'Libur' : strtoupper(trim((string) $code));
        $name = $employee->nik_karyawan . ' - ' . $employee->nama_lengkap;
        // Jangan mengambil scan besok sebagai jam keluar jika hari ini tidak ada scan.
        if ($today->isEmpty()) {
            $row = $this->composeOffDayRow($name, $employee->id, $date, $code);
            $row['shift'] = $label;
            return $row;
        }

        if (MasterShiftKaryawan::is24Jam($code)) {
            [$in, $out] = $this->resolve24JamPunches($today, $next);
        } elseif (MasterShiftKaryawan::isNightShift($code, $schedule->time_in ?? null, $schedule->time_out ?? null)) {
            [$in, $out] = $this->resolveNightShiftPunches($today, $next, $schedule);
            if (!$in) {
                $out = null;
            }
        } else {
            [$in, $out] = $this->reportDayPunches($today, $schedule, $previous);
        }

        $row = $this->composeDayRow($name, $employee->id, $date, $in, $out, $label, null);
        $row['is_rest_day'] = true;
        return $row;
    }

    private function reportDayPunches(Collection $today, $schedule, $previous): array
    {
        $code = $schedule->shift ?? null;
        $unscheduled = !$code || self::isRestDayShift($code);
        $in = $today->firstWhere('status', 'Masuk');
        $out = $today->last(fn ($scan) => $scan->status === 'Keluar');
        if ($in && $out && $in->jam < $out->jam) {
            return [$in, $out];
        }

        // Tanpa pasangan yang jelas, scan pagi setelah shift malam adalah kepulangan hari sebelumnya.
        if ($unscheduled && $previous && MasterShiftKaryawan::isOvernight($previous->shift, $previous->time_in, $previous->time_out)) {
            $limit = MasterShiftKaryawan::is24Jam($previous->shift) ? ShiftAbsensiPunchRules::OVERNIGHT_KELUAR_BEFORE
                : MasterShiftKaryawan::resolveNightShiftBounds($previous->shift, $previous->time_in, $previous->time_out)['keluar_before'];
            $today = $today->filter(fn ($scan) => $scan->jam >= $limit);
        }

        if ($today->isEmpty()) {
            return [null, null];
        }
        if ($today->every(fn ($scan) => $scan->status === 'Masuk')) {
            return [$today->first(), null];
        }
        if ($today->every(fn ($scan) => $scan->status === 'Keluar')) {
            return [null, $today->last()];
        }

        if (!$unscheduled) {
            return $this->resolveThresholdPunches($today, $this->shiftCheckinTime($schedule));
        }

        $limit = ShiftAbsensiPunchRules::OVERNIGHT_KELUAR_BEFORE;
        return [
            $today->first(fn ($scan) => $scan->jam <= $limit),
            $today->last(fn ($scan) => $scan->jam > $limit),
        ];
    }

    private function mergeExcuseLabel(array $row, array $excuseLabels, string $tanggal): array
    {
        $label = $excuseLabels[$tanggal] ?? '';
        $row['keterangan'] = $label;
        $row['hr_excused'] = $label !== '';

        return $row;
    }

    private function composeOffDayRow(string $namaLabel, int $karyawanId, string $tanggal, ?string $shift = null): array
    {
        $shiftLabel = self::isRestDayShift($shift)
            ? strtoupper(trim((string) $shift))
            : 'OFF';

        return [
            'nama' => $namaLabel,
            'karyawan_id' => $karyawanId,
            'tanggal' => $tanggal,
            'hari' => self::hariIndonesia($tanggal),
            'masuk' => '',
            'keluar' => '',
            'tgl_masuk' => '',
            'tgl_keluar' => '',
            'kode_kartu_masuk' => '',
            'kode_kartu_keluar' => '',
            'id_masuk' => '',
            'id_keluar' => '',
            'selisih' => '',
            'jam_kerja' => '',
            'shift' => $shiftLabel,
            'is_rest_day' => true,
        ];
    }

    /**
     * Sama dengan AbsensiController::compareshift / extractMasukKeluarByThreshold:
     * masuk = MIN(jam) jika <= time_in + 4 jam; keluar = MAX(jam) jika > threshold.
     *
     * @param \Illuminate\Support\Collection $rowsToday
     * @return array{0: object|null, 1: object|null}
     */
    private function resolveThresholdPunches($rowsToday, string $checkin): array
    {
        if ($rowsToday->isEmpty()) {
            return [null, null];
        }

        $threshold = date('H:i:s', strtotime($checkin . ' +4 hours'));
        $minJam = (string) $rowsToday->min('jam');
        $maxJam = (string) $rowsToday->max('jam');

        $masuk = null;
        if ($minJam !== '' && $minJam <= $threshold) {
            $masuk = $rowsToday->first(fn ($row) => (string) $row->jam === $minJam);
        }

        $keluar = null;
        if ($maxJam !== '' && $maxJam > $threshold) {
            $keluar = $rowsToday->first(fn ($row) => (string) $row->jam === $maxJam);
        }

        return [$masuk, $keluar];
    }

    private function shiftCheckinTime($shiftRow): string
    {
        if ($shiftRow && !empty($shiftRow->time_in)) {
            $hm = MasterShiftKaryawan::normalizeHm($shiftRow->time_in);
            if ($hm !== null) {
                return $hm . ':00';
            }
        }

        $shiftCode = ($shiftRow && !empty($shiftRow->shift)) ? (string) $shiftRow->shift : 'SHREGULAR';

        return MasterShiftKaryawan::getShiftTimes($shiftCode)['in_hms'];
    }

    /**
     * @param \Illuminate\Support\Collection $rowsToday
     * @param \Illuminate\Support\Collection $rowsNext
     * @return array{0: object|null, 1: object|null}
     */
    private function resolve24JamPunches($rowsToday, $rowsNext): array
    {
        $minJamToday = $rowsToday->min('jam');
        $masuk = null;
        if ($minJamToday !== null && (string) $minJamToday > '00:00:00') {
            $masuk = $rowsToday->first(fn ($row) => (string) $row->jam === (string) $minJamToday);
        }

        $keluar = ShiftAbsensiPunchRules::pickOvernightKeluarRow($rowsNext);

        return [$masuk, $keluar];
    }

    /**
     * @param \Illuminate\Support\Collection $rowsToday
     * @param \Illuminate\Support\Collection $rowsNext
     * @return array{0: object|null, 1: object|null}
     */
    private function resolveNightShiftPunches($rowsToday, $rowsNext, $shiftRow = null): array
    {
        $shiftCode = $shiftRow ? (string) ($shiftRow->shift ?? 'SHSECURITY2') : 'SHSECURITY2';
        $timeIn = $shiftRow->time_in ?? null;
        $timeOut = $shiftRow->time_out ?? null;
        $bounds = MasterShiftKaryawan::resolveNightShiftBounds($shiftCode, $timeIn, $timeOut);

        $masuk = ShiftAbsensiPunchRules::pickNightShiftMasukRow($rowsToday, $shiftCode, $timeIn, $timeOut);
        $keluar = ShiftAbsensiPunchRules::pickOvernightKeluarRow($rowsNext, $bounds['keluar_before']);

        return [$masuk, $keluar];
    }

    private function composeDayRow(
        string $namaLabel,
        int $karyawanId,
        string $tanggal,
        $masukRow,
        $keluarRow,
        string $shiftLabel,
        ?string $checkin
    ): array {
        $jamMasuk = $masukRow ? (string) $masukRow->jam : '';
        $jamKeluar = $keluarRow ? (string) $keluarRow->jam : '';

        return [
            'nama' => $namaLabel,
            'karyawan_id' => $karyawanId,
            'tanggal' => $tanggal,
            'hari' => self::hariIndonesia($tanggal),
            'masuk' => $jamMasuk,
            'keluar' => $jamKeluar,
            'tgl_masuk' => $masukRow ? (string) $masukRow->tanggal : '',
            'tgl_keluar' => $keluarRow ? (string) $keluarRow->tanggal : '',
            'id_masuk' => $masukRow ? $masukRow->id : '',
            'id_keluar' => $keluarRow ? $keluarRow->id : '',
            'selisih' => $checkin === null ? '' : $this->formatSelisihMasuk($tanggal, $jamMasuk, $checkin),
            'jam_kerja' => $this->formatJamKerja($masukRow, $keluarRow, $jamMasuk, $jamKeluar, $checkin === null),
            'kode_kartu_masuk' => $masukRow ? $masukRow->kode_kartu : '',
            'kode_kartu_keluar' => $keluarRow ? $keluarRow->kode_kartu : '',
            'shift' => $shiftLabel,
        ];
    }

    private function formatSelisihMasuk(string $tanggal, string $jamMasuk, string $checkin = '08:00:00'): string
    {
        if ($jamMasuk === '' || $jamMasuk === '-') {
            return '';
        }
        $checkinTime = date('H:i:s', strtotime($checkin ?: '08:00:00'));
        if ($jamMasuk < $checkinTime) {
            $selisih = date_diff(date_create($tanggal . ' ' . $jamMasuk), date_create($tanggal . ' ' . $checkinTime));

            return '+' . (int) ((($selisih->h * 3600) + ($selisih->i * 60) + $selisih->s) / 60) . 'm';
        }
        if ($jamMasuk > $checkinTime && $jamMasuk !== '00:00:00') {
            $selisih = date_diff(date_create($tanggal . ' ' . $checkinTime), date_create($tanggal . ' ' . $jamMasuk));

            return '-' . (int) ((($selisih->h * 3600) + ($selisih->i * 60) + $selisih->s) / 60) . 'm';
        }

        return '';
    }

    private function formatJamKerja($masukRow, $keluarRow, string $jamMasuk, string $jamKeluar, bool $holiday): string
    {
        if ($jamMasuk === '' || (!$holiday && $jamMasuk === '00:00:00') || $jamKeluar === '' || $jamKeluar === '-') {
            return '';
        }
        if (!$masukRow || !$keluarRow) {
            return '';
        }

        $kerja = date_diff(
            date_create($masukRow->tanggal . ' ' . $jamMasuk),
            date_create($keluarRow->tanggal . ' ' . $jamKeluar)
        );

        $hours = $holiday ? $kerja->days * 24 + $kerja->h : $kerja->h;
        return $hours . 'h ' . $kerja->i . 'm';
    }

    private function formatJamHm(?string $jam): string
    {
        if ($jam === null || $jam === '' || $jam === '-') {
            return '';
        }

        $jam = trim($jam);
        if (preg_match('/^(\d{1,2}):(\d{2})/', $jam, $m)) {
            return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }

        return $jam;
    }
}
