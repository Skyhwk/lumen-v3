<?php

namespace App\Http\Controllers\api;

use App\Models\MesinAbsen;
use App\Models\Absensi;
use App\Models\Rfid;
use App\Models\MasterDivisi;
use App\Models\MasterJabatan;
use App\Models\MasterKaryawan;
use App\Models\MasterShiftKaryawan;
use App\Models\ShiftKaryawan;
use App\Models\RekapLiburKalender;
use App\Models\Greatday\AbsensiAndroid;
use App\Http\Controllers\Controller;
use App\Services\Hr\HrAttendanceDayExcuseLabels;
use App\Services\Hr\MonthlyAbsensiDataBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;



class AbsensiController extends Controller
{
    private $workingDayIndexCache = [];

    // Tested - Clear 
    public function hari($tanggal)
    {
        $hari = date("D", strtotime($tanggal));

        switch ($hari) {
            case 'Sun':
                $hari_ini = "Minggu";
                break;

            case 'Mon':
                $hari_ini = "Senin";
                break;

            case 'Tue':
                $hari_ini = "Selasa";
                break;

            case 'Wed':
                $hari_ini = "Rabu";
                break;

            case 'Thu':
                $hari_ini = "Kamis";
                break;

            case 'Fri':
                $hari_ini = "Jumat";
                break;

            case 'Sat':
                $hari_ini = "Sabtu";
                break;

            default:
                $hari_ini = "Tidak di ketahui";
                break;
        }

        return $hari_ini;

    }
    // Tested - Clear
    public function SelectDivisi(Request $request)
    {
        $cek = MasterDivisi::where('id', $request->departement)->where('is_active', true)->first();
        if ($cek->nama_divisi == 'HRD') {
            $data = MasterDivisi::where('is_active', true)->get();
        } else {
            $data = MasterDivisi::where('id', $request->departement)->where('is_active', true)->get();
        }

        return response()->json([
            'data' => $data
        ], 200);
    }
    // Tested - Clear
    private function attendanceStatus(Request $request): string
    {
        return in_array($request->employee_status, ['inactive', 'all'], true)
            ? $request->employee_status : 'active';
    }

    private function attendanceEmployees(Request $request, $department = null, bool $supervisors = false)
    {
        $query = MasterKaryawan::query();
        $status = $this->attendanceStatus($request);
        if (!$supervisors) {
            $query->whereIn('master_karyawan.id_cabang', $this->privilageCabang);
        } elseif ($status !== 'active') {
            // Preserve the existing supervisor export for active staff only.
            $query->where(function ($q) {
                $q->where('master_karyawan.is_active', true)
                    ->orWhereIn('master_karyawan.id_cabang', $this->privilageCabang);
            });
        }
        if ($department && $department !== 'all') {
            $query->where('master_karyawan.id_department', (int) $department);
        }
        if ($status !== 'all') {
            $query->where('master_karyawan.is_active', $status === 'active');
        }

        return $query;
    }

    public function SelectUserbyDivisi(Request $request)
    {
        if ($request->has('employee_status')) {
            $employees = $this->attendanceEmployees($request, $request->departement)
                ->orderBy('nama_lengkap')
                ->get(['id', 'nik_karyawan', 'nama_lengkap', 'is_active']);
            return response()->json(['data' => $employees]);
        }

        $data = MasterKaryawan::with('jabatan', 'divisi', 'rekap')
            ->whereIn('id_cabang', $this->privilageCabang)
            ->where('is_active', true);

        if ($request->id_jabatan) {
            $data->where('id_jabatan', $request->id_jabatan);
        } else if ($request->departement && $request->departement !== 'all') {
            $data->where('id_department', (int) $request->departement);
        }

        $data = $data->get();

        return datatables()->of($data)->make(true);
    }
    public function SelectUserbyDivisiShift(Request $request)
    {
        $data = MasterKaryawan::with('jabatan', 'divisi', 'rekap')
            ->whereIn('id_cabang', $this->privilageCabang)
            ->where('is_active', true);

        if ($request->departement && $request->departement !== 'all') {
            $data->where('id_department', $request->departement);
            if ($request->id_jabatan && $request->id_jabatan !== 'all') {
                $data->where('id_jabatan', $request->id_jabatan);
            }
        }

        $data = $data->get();

        return datatables()->of($data)->make(true);
    }
    // Tested - Clear
    public function generateAbsen(Request $request)
    {
        date_default_timezone_set('Asia/Jakarta');

        if ($request->mode == 'daily') {
            $tanggal = date('Y-m-d', strtotime($request->tanggal));
            $cekKaryawan = $this->attendanceEmployees($request, $request->departement)
                ->orderBy('nama_lengkap')
                ->get(['id', 'nik_karyawan', 'nama_lengkap', 'is_active']);

            return response()->json(['data' => $this->dailyRows($cekKaryawan, $tanggal)], 200);
        } else if ($request->mode == 'monthly') {
            $periode = self::parseBulanAbsensi($request->bulan, $request->tanggal);
            if ($periode === null) {
                return response()->json([
                    'message' => 'Format bulan tidak valid. Gunakan format YYYY-MM.'
                ], 422);
            }

            if (!is_numeric($request->id) || (int) $request->id <= 0) {
                return response()->json([
                    'message' => 'Karyawan belum dipilih.'
                ], 422);
            }

            $cekKaryawan = $this->attendanceEmployees($request, $request->departement)->whereKey($request->id)->first();
            if ($cekKaryawan === null) {
                return response()->json([
                    'message' => 'Data karyawan tidak ditemukan.'
                ], 404);
            }

            $bulanYm = sprintf('%s-%s', $periode['year'], str_pad((string) $periode['month'], 2, '0', STR_PAD_LEFT));
            $karyawanId = (int) $cekKaryawan->id;
            $startDate = $bulanYm . '-01';
            $nextDate = date('Y-m-d', strtotime($startDate . ' +1 month'));
            $geoIndex = $this->fetchMonthlyGeoIndex([$karyawanId], $startDate, $nextDate);
            $workingDays = $this->fetchWorkingDayIndex($periode['year']);
            $data = (new MonthlyAbsensiDataBuilder())->buildForKaryawan(
                $karyawanId,
                $bulanYm,
                false,
                fn (array $row) => $this->coordinateMonthlyRow(
                    $row, $karyawanId, $row['tgl_masuk'], $row['tgl_keluar'], $geoIndex
                ),
                fn (string $date) => $this->shouldApplyCalendarLibur($date, $workingDays)
            );
            return response()->json([
                'data' => $data,
            ], 200);
        }
    }
    // Tested - Clear
    private function dailyRows($employees, $date, $format = 'view')
    {
        $yesterday = date('Y-m-d', strtotime($date . ' -1 day'));
        $tomorrow = date('Y-m-d', strtotime($date . ' +1 day'));
        $holiday = $this->shouldApplyCalendarLibur($date, $this->fetchWorkingDayIndex(substr($date, 0, 4)));
        $rows = [];
        // Leave room for the date and status bindings on drivers limited to 999 parameters.
        foreach ($employees->chunk(950) as $chunk) {
            $ids = $chunk->pluck('id')->all();
            $shifts = $this->fetchMonthlyShiftIndex($ids, $yesterday, $date, true);
            $punches = $this->fetchReportPunchIndex($ids, $date, $tomorrow);
            if ($format === 'view') {
                $geo = $this->fetchMonthlyGeoIndex($ids, $date, $tomorrow);
                $labels = HrAttendanceDayExcuseLabels::mapForKaryawans($ids, $date, $date);
            }
            foreach ($chunk as $key => $employee) {
                $id = $employee->id;
                $shift = $shifts[$id][$date] ?? null;
                $row = $this->dailyReportRow($employee, $date, $holiday, $shift, $shifts[$id][$yesterday] ?? null,
                    $punches[$id][$date] ?? null, $punches[$id][$tomorrow] ?? null, $format);
                if ($format === 'view') {
                    $row = $this->attachDailyPunchCoordinates($row, $id, $date, $geo, $shift);
                    $row = HrAttendanceDayExcuseLabels::attach($row, (int) $id, $labels);
                    $row['is_active'] = (bool) $employee->is_active;
                }
                $rows[$key] = $row;
            }
        }

        return $rows;
    }

    private function dailyReportRow($employee, $date, $holiday, $shift, $previous, $punch, $nextPunch, $format)
    {
        if ($holiday || MonthlyAbsensiDataBuilder::isRestDayShift($shift->shift ?? null)) {
            $report = (new MonthlyAbsensiDataBuilder())->buildReportHolidayRow(
                $employee, $date, $holiday, $shift, $previous, $punch->scans ?? collect(), $nextPunch->scans ?? collect()
            );
            return array_intersect_key($report, $this->emptyDailyRow($employee, $date, ''));
        }

        return $shift
            ? $this->dailyShiftRow($employee, $date, $shift, $punch, $nextPunch)
            : $this->dailyRegularRow($employee, $date, $punch, $format);
    }

    private function dailyRegularRow($employee, $date, $punch, $format)
    {
        $row = $this->emptyDailyRow($employee, $date, $punch ? 'SHREGULAR' : '');
        if ($punch) {
            [$in, $out] = $this->extractMasukKeluarByThreshold($punch->min_jam, $punch->max_jam, '14:00:00');
            $row['masuk'] = $in;
            $row['keluar'] = $out;
            // Unscheduled Daily treats a missing arrival as midnight for its legacy calculations.
            $start = $in !== '' ? $in : '00:00:00';
            $checkin = MasterShiftKaryawan::getShiftTimes('SHREGULAR')['in_hms'];
            $delta = $this->calcSelisihMasuk($date, $start, $checkin);
            $row['selisih'] = $format === 'single' ? rtrim($delta, 'm') : $delta;
            $row['jam_kerja'] = $out !== '' ? $this->calcJamKerja($date, $start, $out)
                : ($format === 'view' ? '0h 0m' : '');
        }

        return $row;
    }

    private function emptyDailyRow($employee, $date, $shift)
    {
        return [
            'nama' => $employee->nik_karyawan . ' - ' . $employee->nama_lengkap,
            'tanggal' => $date,
            'hari' => self::hari($date),
            'masuk' => '',
            'keluar' => '',
            'selisih' => '',
            'jam_kerja' => '',
            'shift' => $shift,
        ];
    }

    private function dailyShiftRow($employee, $date, $schedule, $punch, $nextPunch)
    {
        $shift = $schedule->shift;
        $times = MasterShiftKaryawan::getShiftTimes((string) ($shift ?: 'SHREGULAR'));
        $inHm = MasterShiftKaryawan::normalizeHm($schedule->time_in);
        $outHm = MasterShiftKaryawan::normalizeHm($schedule->time_out);
        $checkin = $inHm ? $inHm . ':00' : $times['in_hms'];
        $checkout = $outHm ? $outHm . ':00' : $times['out_hms'];
        $is24 = MasterShiftKaryawan::is24Jam($shift);
        $night = MasterShiftKaryawan::isNightShift($shift, $checkin, $checkout);
        $label = $is24 || $night ? strtoupper(trim((string) $shift)) : $shift;
        $row = $this->emptyDailyRow($employee, $date, $punch ? $label : (string) $label);
        if (!$punch) {
            return $row;
        }

        if ($is24 || $night) {
            $limit = $is24 ? '14:00:00' : MasterShiftKaryawan::resolveNightShiftBounds($shift, $checkin, $checkout)['keluar_before'];
            $in = $is24 ? $punch->min_jam : ($punch->max_jam > $limit ? $punch->max_jam : '');
            $out = $nextPunch && $nextPunch->min_jam < $limit ? $nextPunch->min_jam : '';
        } else {
            $limit = date('H:i:s', strtotime($checkin . '+4 hours'));
            [$in, $out] = $this->extractMasukKeluarByThreshold($punch->min_jam, $punch->max_jam, $limit);
        }

        $row['masuk'] = $in;
        $row['keluar'] = $out;
        $row['selisih'] = $this->calcSelisihMasuk($date, $in, $checkin);
        $row['jam_kerja'] = $this->calcJamKerja($date, $in, $out);
        return $row;
    }

    public function compareshift($id, $tanggal, $shift, $checkin = '08:00:00', $checkout = '17:00:00', $nik_karyawan, $nama_lengkap)
    {
        $date = date('Y-m-d', strtotime($tanggal));
        $tomorrow = date('Y-m-d', strtotime($date . ' +1 day'));
        $schedule = (object) ['shift' => $shift, 'time_in' => $checkin, 'time_out' => $checkout];
        $employee = (object) ['id' => $id, 'nik_karyawan' => $nik_karyawan, 'nama_lengkap' => $nama_lengkap];
        $holiday = $this->shouldApplyCalendarLibur($date, $this->fetchWorkingDayIndex(substr($date, 0, 4)));
        $punches = $this->fetchReportPunchIndex([$id], $date, $tomorrow);
        $previous = null;
        if (isset($punches[$id][$date])) {
            // Standalone callers historically received the master identity when a punch exists.
            $employee = MasterKaryawan::whereKey($id)->first(['id', 'nik_karyawan', 'nama_lengkap']) ?: $employee;
            if ($holiday || MonthlyAbsensiDataBuilder::isRestDayShift($shift)) {
                $previous = ShiftKaryawan::where('karyawan_id', $id)->where('tanggal', date('Y-m-d', strtotime($date . ' -1 day')))->first();
            }
        }

        return $this->dailyReportRow($employee, $date, $holiday, $schedule, $previous,
            $punches[$id][$date] ?? null, $punches[$id][$tomorrow] ?? null, 'view');
    }

    public function exportAbsenDaily(Request $request)
    {
        if (!is_string($request->tanggal) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $request->tanggal)) {
            return response()->json(['message' => 'Format tanggal tidak valid. Gunakan YYYY-MM-DD.'], 422);
        }
        if ($request->export == 'single' && !(int) $request->idDivisi) {
            return response()->json(['message' => 'Pilih departemen terlebih dahulu.'], 422);
        }
        if ($request->export == 'single') {
            $spreadsheet = new Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            self::setupAbsensiExportSheet($sheet);

            $cekKaryawan = $this->getExportKaryawanByDepartment($request, $request->idDivisi);

            if ($cekKaryawan->isEmpty()) {
                return response()->json(['message' => 'Data karyawan tidak ditemukan.'], 404);
            }

            $deptCode = $cekKaryawan[0]->kode_divisi;
            $dept = $cekKaryawan[0]->nama_divisi;
            $data = $this->dailyRows($cekKaryawan, $request->tanggal, 'single');
            self::writeAbsensiExportRows($sheet, $data);
            $sheet->setTitle($this->sanitizeSheetTitle($sheet, $dept, $spreadsheet));

            $path = self::getAbsensiExportPath();
            $writer = new Xlsx($spreadsheet);
            $fileName = 'Daily-Absensi_' . $deptCode . '_' . $request->tanggal . $this->attendanceExportSuffix($request);
            $writer->save($path . $fileName);

            return response()->json(['data' => $fileName], 200);
        } else {
            $cekUser = MasterDivisi::where('is_active', true)->orderBy('nama_divisi')->get();

            $employees = $this->attendanceEmployees($request)
                ->whereIn('id_department', $cekUser->pluck('id'))
                ->orderBy('nama_lengkap')
                ->get(['id', 'id_department', 'nik_karyawan', 'nama_lengkap']);
            $rows = $this->dailyRows($employees, $request->tanggal, 'all');
            $byDepartment = [];
            foreach ($employees as $key => $employee) {
                $byDepartment[$employee->id_department][] = $rows[$key];
            }

            $spreadsheet = new Spreadsheet();
            $i = 0;
            foreach ($cekUser as $key => $val) {
                if ($i > 0) {
                    $spreadsheet->createSheet();
                }
                $sheet = $spreadsheet->getSheet($i);
                self::setupAbsensiExportSheet($sheet);

                self::writeAbsensiExportRows($sheet, $byDepartment[$val->id] ?? []);
                $sheet->setTitle($this->sanitizeSheetTitle($sheet, $val->nama_divisi, $spreadsheet));
                $i++;
            }

            $spreadsheet->setActiveSheetIndex(0);
            $path = self::getAbsensiExportPath();
            $writer = new Xlsx($spreadsheet);
            $fileName = 'Daily-Absensi_ALL_' . $request->tanggal . $this->attendanceExportSuffix($request);
            $writer->save($path . $fileName);

            return response()->json([
                'data' => $fileName
            ], 200);
        }
    }
    // Tested - Clear
    private function attendanceExportSuffix(Request $request): string
    {
        return '_' . $this->attendanceStatus($request) . '_' . bin2hex(random_bytes(6)) . '.xlsx';
    }

    private function getAbsensiExportPath()
    {
        $path = \public_path() . DIRECTORY_SEPARATOR . 'absensi' . DIRECTORY_SEPARATOR;
        if (!is_dir($path)) {
            mkdir($path, 0755, true);
        }

        return $path;
    }

    private function parseBulanAbsensi($bulan, $tanggal = null)
    {
        $value = $bulan ?: $tanggal;
        if (!is_string($value) || !preg_match('/^[0-9]{4}-(0?[1-9]|1[0-2])(-[0-9]{2})?$/D', $value)) {
            return null;
        }

        $parts = explode('-', $value);
        return [
            'year' => $parts[0],
            'month' => $parts[1],
        ];
    }

    private function getMonthlyDateRange($year, $month, $lastDay)
    {
        $monthPadded = str_pad($month, 2, '0', STR_PAD_LEFT);
        $startDate = $year . '-' . $monthPadded . '-01';
        $endDate = $year . '-' . $monthPadded . '-' . sprintf('%02d', $lastDay);
        $nextDate = date('Y-m-d', strtotime($endDate . ' +1 day'));

        return compact('startDate', 'endDate', 'nextDate', 'monthPadded');
    }

    private function fetchMonthlyShiftIndex(array $karyawanIds, $startDate, $endDate, $keepFirst = false)
    {
        if (empty($karyawanIds)) {
            return [];
        }

        $rows = ShiftKaryawan::whereIn('karyawan_id', $karyawanIds)
            ->whereBetween('tanggal', [$startDate, $endDate])
            ->get();

        $index = [];
        foreach ($rows as $row) {
            if ($keepFirst && isset($index[$row->karyawan_id][$row->tanggal])) {
                continue;
            }
            $index[$row->karyawan_id][$row->tanggal] = $row;
        }

        return $index;
    }

    private function fetchReportPunchIndex(array $karyawanIds, $startDate, $endDate)
    {
        // Keep the scan direction and source for holidays, and the legacy min/max for workdays.
        $scans = Absensi::query()->whereIn('karyawan_id', $karyawanIds)
            ->whereBetween('tanggal', [$startDate, $endDate])
            ->orderBy('jam')
            ->toBase()->get(['id', 'karyawan_id', 'tanggal', 'jam', 'status', 'kode_mesin', 'kode_kartu']);

        $index = [];
        foreach ($scans as $scan) {
            $id = $scan->karyawan_id;
            $date = $scan->tanggal;
            if (!isset($index[$id][$date])) {
                $index[$id][$date] = (object) ['min_jam' => $scan->jam, 'scans' => collect()];
            }
            $index[$id][$date]->max_jam = $scan->jam;
            $index[$id][$date]->scans->push($scan);
        }
        return $index;
    }

    private function fetchMonthlyPunchIndex(array $karyawanIds, $startDate, $endDate)
    {
        if (empty($karyawanIds)) {
            return [];
        }

        $rows = Absensi::select(
            'karyawan_id',
            'tanggal',
            \DB::raw('MIN(jam) as min_jam'),
            \DB::raw('MAX(jam) as max_jam')
        )
            ->whereIn('karyawan_id', $karyawanIds)
            ->whereBetween('tanggal', [$startDate, $endDate])
            ->groupBy('karyawan_id', 'tanggal')
            ->get();

        $index = [];
        foreach ($rows as $row) {
            $index[$row->karyawan_id][$row->tanggal] = $row;
        }

        return $index;
    }

    private function fetchMonthlyGeoIndex(array $karyawanIds, $startDate, $endDate)
    {
        if (empty($karyawanIds)) {
            return [];
        }

        try {
            $connection = (new AbsensiAndroid())->getConnectionName();
            if (!Schema::connection($connection)->hasTable('absensi_mobile')) {
                return [];
            }
            if (!Schema::connection($connection)->hasColumn('absensi_mobile', 'latitude')
                || !Schema::connection($connection)->hasColumn('absensi_mobile', 'longitude')) {
                return [];
            }
            $hasSelfie = Schema::connection($connection)->hasColumn('absensi_mobile', 'selfie');
        } catch (\Throwable $e) {
            return [];
        }

        $columns = ['karyawan_id', 'tanggal', 'jam', 'latitude', 'longitude'];
        if ($hasSelfie) {
            $columns[] = 'selfie';
        }

        $rows = AbsensiAndroid::query()
            ->whereIn('karyawan_id', $karyawanIds)
            ->whereBetween('tanggal', [$startDate, $endDate])
            ->get($columns);

        $index = [];
        foreach ($rows as $row) {
            $hasCoordinate = $row->latitude !== null && $row->longitude !== null && $row->latitude !== '' && $row->longitude !== '';
            $selfie = $hasSelfie ? trim((string) ($row->selfie ?? '')) : '';
            if (!$hasCoordinate && $selfie === '') {
                continue;
            }

            $jam = self::normalizeAbsensiJam($row->jam);
            if ($jam === null) {
                continue;
            }

            $tanggal = date('Y-m-d', strtotime($row->tanggal));
            $point = [
                'jam' => $jam,
                'ts' => strtotime($jam),
                'latitude' => $hasCoordinate ? (string) $row->latitude : null,
                'longitude' => $hasCoordinate ? (string) $row->longitude : null,
                'selfie' => $selfie !== '' ? $selfie : null,
            ];
            $index[(int) $row->karyawan_id][$tanggal]['by_jam'][$jam] = $point;
            $index[(int) $row->karyawan_id][$tanggal]['points'][] = $point;
        }

        return $index;
    }

    private function normalizeAbsensiJam($jam)
    {
        if ($jam === null || $jam === '') {
            return null;
        }

        $value = str_replace('.', ':', trim((string) $jam));
        $ts = strtotime($value);

        return $ts ? date('H:i:s', $ts) : null;
    }

    private function findPunchCoordinate(array $geoIndex, $karyawanId, $tanggal, $jam)
    {
        $jamKey = self::normalizeAbsensiJam($jam);
        if ($jamKey === null || $tanggal === null || $tanggal === '') {
            return null;
        }

        $tanggalKey = date('Y-m-d', strtotime($tanggal));
        $day = $geoIndex[(int) $karyawanId][$tanggalKey] ?? null;
        if ($day === null) {
            return null;
        }

        if (isset($day['by_jam'][$jamKey])) {
            return $day['by_jam'][$jamKey];
        }

        $target = strtotime($jamKey);
        $best = null;
        $bestDiff = 601;
        foreach ($day['points'] as $point) {
            $diff = abs($point['ts'] - $target);
            if ($diff <= 600 && $diff < $bestDiff) {
                $best = $point;
                $bestDiff = $diff;
            }
        }

        return $best;
    }

    private function coordinateMonthlyRow(array $row, $karyawanId, $masukTanggal, $keluarTanggal, array $geoIndex)
    {
        $masukGeo = $this->findPunchCoordinate($geoIndex, $karyawanId, $masukTanggal, $row['masuk'] ?? '');
        $keluarGeo = $this->findPunchCoordinate($geoIndex, $karyawanId, $keluarTanggal, $row['keluar'] ?? '');

        $row['masuk_latitude'] = $masukGeo['latitude'] ?? null;
        $row['masuk_longitude'] = $masukGeo['longitude'] ?? null;
        $row['masuk_selfie'] = $this->absensiSelfieFileName($masukGeo['selfie'] ?? null);
        $row['keluar_latitude'] = $keluarGeo['latitude'] ?? null;
        $row['keluar_longitude'] = $keluarGeo['longitude'] ?? null;
        $row['keluar_selfie'] = $this->absensiSelfieFileName($keluarGeo['selfie'] ?? null);

        return $row;
    }

    private function attachDailyPunchCoordinates(array $row, $karyawanId, $tanggal, array $geoIndex, $schedule)
    {
        $masukTanggal = date('Y-m-d', strtotime($tanggal));
        $keluarTanggal = MasterShiftKaryawan::isOvernight($schedule->shift ?? null, $schedule->time_in ?? null, $schedule->time_out ?? null)
            ? date('Y-m-d', strtotime($masukTanggal . ' +1 day'))
            : $masukTanggal;

        return $this->coordinateMonthlyRow($row, $karyawanId, $masukTanggal, $keluarTanggal, $geoIndex);
    }

    private function absensiSelfieFileName($fileName)
    {
        $fileName = trim((string) $fileName);
        if ($fileName === '') {
            return null;
        }

        $path = parse_url($fileName, PHP_URL_PATH);
        $base = basename($path !== null && $path !== '' ? $path : $fileName);

        return $base !== '' ? $base : null;
    }

    private function getMonthlyPunch($punchIndex, $karyawanId, $tanggal)
    {
        return isset($punchIndex[$karyawanId][$tanggal]) ? $punchIndex[$karyawanId][$tanggal] : null;
    }

    private function calcSelisihMasuk($tanggal, $masuk, $checkin = '08:00:00')
    {
        if ($masuk === '' || $masuk === null) {
            return '';
        }

        $checkinTime = DATE('H:i:s', strtotime($checkin));
        if ($masuk < $checkinTime) {
            $selisih = \date_diff(date_create($tanggal . ' ' . $masuk), date_create($tanggal . ' ' . $checkinTime));
            return '+' . (int) ((($selisih->h * 3600) + ($selisih->i * 60) + $selisih->s) / 60) . 'm';
        }

        $selisih = \date_diff(date_create($tanggal . ' ' . $checkinTime), date_create($tanggal . ' ' . $masuk));
        return '-' . (int) ((($selisih->h * 3600) + ($selisih->i * 60) + $selisih->s) / 60) . 'm';
    }

    private function calcJamKerja($tanggal, $masuk, $keluar)
    {
        if ($masuk === '' || $keluar === '') {
            return '';
        }

        $kerja = \date_diff(date_create($tanggal . ' ' . $masuk), date_create($tanggal . ' ' . $keluar));
        return $kerja->h . 'h ' . $kerja->i . 'm';
    }

    private function extractMasukKeluarByThreshold($minJam, $maxJam, $threshold)
    {
        $masuk = ($minJam && $minJam <= $threshold) ? $minJam : '';
        $keluar = ($maxJam && $maxJam > $threshold) ? $maxJam : '';

        return [$masuk, $keluar];
    }

    private function parseAbsensiRowIdentity($row)
    {
        if (isset($row['nik']) && isset($row['nama_lengkap'])) {
            return [$row['nik'], $row['nama_lengkap']];
        }

        if (isset($row['nama']) && strpos($row['nama'], ' - ') !== false) {
            $parts = explode(' - ', $row['nama'], 2);
            return [$parts[0], $parts[1]];
        }

        return ['', isset($row['nama']) ? $row['nama'] : ''];
    }

    private function fetchWorkingDayIndex($year)
    {
        $year = (string) $year;

        if (isset($this->workingDayIndexCache[$year])) {
            return $this->workingDayIndexCache[$year];
        }

        $record = RekapLiburKalender::where('tahun', $year)
            ->where('is_active', true)
            ->first();

        if (!$record || empty($record->tanggal)) {
            $this->workingDayIndexCache[$year] = [];

            return $this->workingDayIndexCache[$year];
        }

        $decoded = json_decode($record->tanggal, true);
        if (!is_array($decoded)) {
            $this->workingDayIndexCache[$year] = [];

            return $this->workingDayIndexCache[$year];
        }

        $index = [];
        foreach ($decoded as $dates) {
            if (!is_array($dates)) {
                continue;
            }

            foreach ($dates as $date) {
                if (empty($date)) {
                    continue;
                }

                $index[date('Y-m-d', strtotime($date))] = true;
            }
        }

        $this->workingDayIndexCache[$year] = $index;

        return $this->workingDayIndexCache[$year];
    }

    private function isWeekendDate($tanggal)
    {
        if (empty($tanggal)) {
            return false;
        }

        return (int) date('N', strtotime($tanggal)) >= 6;
    }

    private function shouldApplyCalendarLibur($tanggalKey, $workingDayIndex)
    {
        if (empty($workingDayIndex) || isset($workingDayIndex[$tanggalKey])) {
            return false;
        }

        return !self::isWeekendDate($tanggalKey);
    }

    private function buildEmptyMonthlyRow($nikKaryawan, $namaLengkap, $tanggal, $shift = '')
    {
        return [
            'nik' => $nikKaryawan,
            'nama_lengkap' => $namaLengkap,
            'nama' => $nikKaryawan . ' - ' . $namaLengkap,
            'tanggal' => $tanggal,
            'hari' => self::hari($tanggal),
            'masuk' => '',
            'keluar' => '',
            'selisih' => '',
            'jam_kerja' => '',
            'shift' => $shift,
        ];
    }

    private function buildMonthlyRow($nikKaryawan, $namaLengkap, $tanggal, $masuk, $keluar, $shift, $checkin = '08:00:00')
    {
        $selisih = self::calcSelisihMasuk($tanggal, $masuk, $checkin);
        $jamKerja = self::calcJamKerja($tanggal, $masuk, $keluar);

        return [
            'nik' => $nikKaryawan,
            'nama_lengkap' => $namaLengkap,
            'nama' => $nikKaryawan . ' - ' . $namaLengkap,
            'tanggal' => $tanggal,
            'hari' => self::hari($tanggal),
            'masuk' => $masuk,
            'keluar' => $keluar,
            'selisih' => $selisih,
            'jam_kerja' => $jamKerja,
            'shift' => $shift,
        ];
    }

    private function resolveMonthlyDayRow($karyawan, $tanggal, $shiftIndex, $punchIndex, $workingDayIndex = null, array $geoIndex = [], bool $isExport = false)
    {
        $tanggalKey = date('Y-m-d', strtotime($tanggal));
        $attach = function (array $row, $masukTanggal, $keluarTanggal) use ($karyawan, $geoIndex) {
            return $this->coordinateMonthlyRow($row, $karyawan->id, $masukTanggal, $keluarTanggal, $geoIndex);
        };

        if ($workingDayIndex === null) {
            $workingDayIndex = $this->fetchWorkingDayIndex(date('Y', strtotime($tanggalKey)));
        }

        $shiftRow = isset($shiftIndex[$karyawan->id][$tanggal]) ? $shiftIndex[$karyawan->id][$tanggal] : null;
        $punch = self::getMonthlyPunch($punchIndex, $karyawan->id, $tanggal);
        $nextDate = date('Y-m-d', strtotime($tanggal . ' +1 day'));
        $nextPunch = self::getMonthlyPunch($punchIndex, $karyawan->id, $nextDate);

        $holiday = self::shouldApplyCalendarLibur($tanggalKey, $workingDayIndex);
        if ($holiday || MonthlyAbsensiDataBuilder::isRestDayShift($shiftRow->shift ?? null)) {
            $label = $holiday ? 'Libur' : strtoupper(trim($shiftRow->shift));
            $row = self::buildEmptyMonthlyRow($karyawan->nik_karyawan, $karyawan->nama_lengkap, $tanggalKey, $label);
            if (!$isExport) {
                return $attach($row, $tanggalKey, $tanggalKey);
            }

            $previous = $shiftIndex[$karyawan->id][date('Y-m-d', strtotime($tanggal . ' -1 day'))] ?? null;
            $report = (new MonthlyAbsensiDataBuilder())->buildReportHolidayRow(
                $karyawan, $tanggal, $holiday, $shiftRow, $previous, $punch->scans ?? collect(), $nextPunch->scans ?? collect()
            );
            return $report + $row;
        }

        $shiftName = ($shiftRow && $shiftRow->shift) ? strtoupper(trim((string) $shiftRow->shift)) : 'SHREGULAR';
        $rowInHm = $shiftRow ? MasterShiftKaryawan::normalizeHm($shiftRow->time_in ?? null) : null;
        $checkin = $rowInHm !== null
            ? ($rowInHm . ':00')
            : MasterShiftKaryawan::getShiftTimes($shiftName)['in_hms'];

        if ($shiftRow && MasterShiftKaryawan::is24Jam($shiftRow->shift)) {
            $masuk = ($punch && $punch->min_jam) ? $punch->min_jam : '';
            $keluar = ($nextPunch && $nextPunch->min_jam && $nextPunch->min_jam < '14:00:00') ? $nextPunch->min_jam : '';
            if ($masuk === '' && $keluar === '') {
                return $attach(self::buildEmptyMonthlyRow($karyawan->nik_karyawan, $karyawan->nama_lengkap, $tanggal, '24JAM'), $tanggal, $nextDate);
            }

            return $attach(self::buildMonthlyRow($karyawan->nik_karyawan, $karyawan->nama_lengkap, $tanggal, $masuk, $keluar, '24JAM', $checkin), $tanggal, $nextDate);
        }

        if ($shiftRow && MasterShiftKaryawan::isNightShift($shiftRow->shift, $shiftRow->time_in ?? null, $shiftRow->time_out ?? null)) {
            $nightBounds = MasterShiftKaryawan::resolveNightShiftBounds($shiftRow->shift, $shiftRow->time_in ?? null, $shiftRow->time_out ?? null);
            $keluarBefore = $nightBounds['keluar_before'];
            $masuk = ($punch && $punch->max_jam) ? $punch->max_jam : '';
            $keluar = ($nextPunch && $nextPunch->min_jam && $nextPunch->min_jam < $keluarBefore) ? $nextPunch->min_jam : '';
            if ($masuk !== '' && $masuk <= $keluarBefore) {
                return $attach(self::buildEmptyMonthlyRow($karyawan->nik_karyawan, $karyawan->nama_lengkap, $tanggal, $shiftName), $tanggal, $nextDate);
            }
            if ($masuk === '' && $keluar === '') {
                return $attach(self::buildEmptyMonthlyRow($karyawan->nik_karyawan, $karyawan->nama_lengkap, $tanggal, $shiftName), $tanggal, $nextDate);
            }

            return $attach(self::buildMonthlyRow($karyawan->nik_karyawan, $karyawan->nama_lengkap, $tanggal, $masuk, $keluar, $shiftName, $checkin), $tanggal, $nextDate);
        }

        if ($shiftRow) {
            $threshold = DATE('H:i:s', strtotime($checkin . '+4 hours'));
            list($masuk, $keluar) = self::extractMasukKeluarByThreshold(
                $punch ? $punch->min_jam : null,
                $punch ? $punch->max_jam : null,
                $threshold
            );

            if ($masuk === '' && $keluar === '') {
                return $attach(self::buildEmptyMonthlyRow($karyawan->nik_karyawan, $karyawan->nama_lengkap, $tanggal, $shiftName), $tanggal, $tanggal);
            }

            $row = self::buildMonthlyRow($karyawan->nik_karyawan, $karyawan->nama_lengkap, $tanggal, $masuk, $keluar, $shiftName, $checkin);
            if ($masuk === '') {
                $row['selisih'] = '';
                $row['jam_kerja'] = '';
            }

            return $attach($row, $tanggal, $tanggal);
        }

        list($masuk, $keluar) = self::extractMasukKeluarByThreshold(
            $punch ? $punch->min_jam : null,
            $punch ? $punch->max_jam : null,
            '14:00:00'
        );

        if ($masuk === '' && $keluar === '') {
            return $attach(self::buildEmptyMonthlyRow($karyawan->nik_karyawan, $karyawan->nama_lengkap, $tanggal, ''), $tanggal, $tanggal);
        }

        return $attach(self::buildMonthlyRow($karyawan->nik_karyawan, $karyawan->nama_lengkap, $tanggal, $masuk, $keluar, 'SHREGULAR', $checkin), $tanggal, $tanggal);
    }

    private function buildMonthlyAbsensiData($karyawanId, $year, $month, $lastDay, $nikKaryawan, $namaLengkap)
    {
        $karyawan = (object) [
            'id' => $karyawanId,
            'nik_karyawan' => $nikKaryawan,
            'nama_lengkap' => $namaLengkap,
        ];

        return self::buildMonthlyAbsensiDataForKaryawans(collect([$karyawan]), $year, $month, $lastDay, true);
    }

    private function buildMonthlyAbsensiDataForKaryawans($karyawans, $year, $month, $lastDay, bool $isExport = false)
    {
        if ($karyawans->isEmpty()) {
            return [];
        }

        $dates = self::getMonthlyDateRange($year, $month, $lastDay);
        $karyawanIds = $karyawans->pluck('id')->all();

        $shiftStart = $isExport ? date('Y-m-d', strtotime($dates['startDate'] . ' -1 day')) : $dates['startDate'];
        $shiftIndex = self::fetchMonthlyShiftIndex($karyawanIds, $shiftStart, $dates['endDate']);
        $punchIndex = $isExport
            ? $this->fetchReportPunchIndex($karyawanIds, $dates['startDate'], $dates['nextDate'])
            : $this->fetchMonthlyPunchIndex($karyawanIds, $dates['startDate'], $dates['nextDate']);
        $geoIndex = $this->fetchMonthlyGeoIndex($karyawanIds, $dates['startDate'], $dates['nextDate']);
        $workingDayIndex = $this->fetchWorkingDayIndex($year);
        $labelMap = HrAttendanceDayExcuseLabels::mapForKaryawans($karyawanIds, $dates['startDate'], $dates['endDate']);

        $data = [];
        foreach ($karyawans as $karyawan) {
            for ($a = 1; $a <= $lastDay; $a++) {
                $tanggal = $year . '-' . $dates['monthPadded'] . '-' . sprintf('%02d', $a);
                $row = self::resolveMonthlyDayRow($karyawan, $tanggal, $shiftIndex, $punchIndex, $workingDayIndex, $geoIndex, $isExport);
                $data[] = HrAttendanceDayExcuseLabels::attach($row, (int) $karyawan->id, $labelMap);
            }
        }

        return $data;
    }

    private function setupAbsensiExportSheet($sheet)
    {
        $sheet->mergeCells('A1:A2');
        $sheet->getStyle('A1:A2')->getAlignment()->setVertical('center');
        $sheet->getStyle('A1:A2')->getAlignment()->setHorizontal('center');
        $sheet->getColumnDimension('A')->setWidth(6);
        $sheet->mergeCells('B1:B2');
        $sheet->getStyle('B1:B2')->getAlignment()->setVertical('center');
        $sheet->getStyle('B1:B2')->getAlignment()->setHorizontal('center');
        $sheet->getColumnDimension('B')->setWidth(14);
        $sheet->mergeCells('C1:C2');
        $sheet->getStyle('C1:C2')->getAlignment()->setVertical('center');
        $sheet->getStyle('C1:C2')->getAlignment()->setHorizontal('center');
        $sheet->getColumnDimension('C')->setWidth(30);
        $sheet->mergeCells('D1:D2');
        $sheet->getStyle('D1:D2')->getAlignment()->setVertical('center');
        $sheet->getStyle('D1:D2')->getAlignment()->setHorizontal('center');
        $sheet->getColumnDimension('D')->setWidth(13);
        $sheet->mergeCells('E1:E2');
        $sheet->getStyle('E1:E2')->getAlignment()->setVertical('center');
        $sheet->getStyle('E1:E2')->getAlignment()->setHorizontal('center');
        $sheet->getColumnDimension('E')->setWidth(10);
        $sheet->mergeCells('F1:G1');
        $sheet->getStyle('F:G')->getAlignment()->setHorizontal('center');
        $sheet->mergeCells('H1:J1');
        $sheet->getStyle('H:J')->getAlignment()->setHorizontal('center');
        $sheet->getColumnDimension('J')->setWidth(18);
        $sheet->mergeCells('K1:K2');
        $sheet->getStyle('K1:K2')->getAlignment()->setVertical('center');
        $sheet->getStyle('K1:K2')->getAlignment()->setHorizontal('center');
        $sheet->getColumnDimension('K')->setWidth(28);

        $sheet->getStyle('A1:K1')
            ->getBorders()
            ->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle('A2:K2')
            ->getBorders()
            ->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN);

        $sheet->setCellValue('A1', 'No');
        $sheet->setCellValue('B1', 'NIK');
        $sheet->setCellValue('C1', 'Nama Karyawan');
        $sheet->setCellValue('D1', 'Tanggal');
        $sheet->setCellValue('E1', 'Hari');
        $sheet->setCellValue('F1', 'Absensi');
        $sheet->setCellValue('F2', 'Masuk');
        $sheet->setCellValue('G2', 'Keluar');
        $sheet->setCellValue('H1', 'Record');
        $sheet->setCellValue('H2', ' + / -');
        $sheet->setCellValue('I2', 'Jam Kerja');
        $sheet->setCellValue('J2', 'Shift');
        $sheet->setCellValue('K1', 'Cuti / Izin');
    }

    private function writeAbsensiExportRows($sheet, $data)
    {
        $u = 3;
        foreach ($data as $row) {
            list($nik, $nama) = self::parseAbsensiRowIdentity($row);
            $sheet->setCellValue('A' . $u, ($u - 2));
            $sheet->setCellValue('B' . $u, $nik);
            $sheet->setCellValue('C' . $u, $nama);
            $sheet->setCellValue('D' . $u, $row['tanggal']);
            $sheet->setCellValue('E' . $u, $row['hari']);
            $sheet->setCellValue('F' . $u, $row['masuk']);
            $sheet->setCellValue('G' . $u, $row['keluar']);
            $sheet->setCellValue('H' . $u, $row['selisih']);
            $sheet->setCellValue('I' . $u, $row['jam_kerja']);
            $sheet->setCellValue('J' . $u, $row['shift']);
            $sheet->setCellValue('K' . $u, $row['keterangan'] ?? '');
            $u++;
        }

        if ($u > 3) {
            $sheet->getStyle('A3:K' . ($u - 1))
                ->getBorders()
                ->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN);
        }

        return $u;
    }

    private function parsePrivilageCabang($privilageCabang)
    {
        if ($privilageCabang === null || $privilageCabang === '') {
            return [];
        }

        if (is_array($privilageCabang)) {
            return array_values(array_map('strval', $privilageCabang));
        }

        if (is_numeric($privilageCabang)) {
            return [(string) $privilageCabang];
        }

        if (!is_string($privilageCabang)) {
            return [];
        }

        $decoded = json_decode($privilageCabang, true);
        if (is_array($decoded)) {
            return array_values(array_map('strval', $decoded));
        }

        $trimmed = trim($privilageCabang);
        if ($trimmed !== '' && $trimmed[0] === '[') {
            return [];
        }

        $parts = preg_split('/\s*,\s*/', trim($trimmed, '[]" '));
        $parts = array_filter($parts, function ($part) {
            return $part !== '';
        });

        return array_values(array_map('strval', $parts));
    }

    private function isHeadOfficeFullPrivilege($privileges)
    {
        $normalized = array_values(array_unique(array_map('strval', $privileges)));
        sort($normalized);

        return $normalized === ['1', '4', '5'];
    }

    private function isBranchSupervisorDepartment($divisi)
    {
        if (!$divisi || !isset($divisi->nama_divisi)) {
            return false;
        }

        $namaDivisi = strtolower(trim($divisi->nama_divisi));

        return strpos($namaDivisi, 'branch') !== false && strpos($namaDivisi, 'supervisor') !== false;
    }

    private function isBranchSupervisorExportEligible($privilageCabang)
    {
        $privileges = self::parsePrivilageCabang($privilageCabang);

        if (empty($privileges) || self::isHeadOfficeFullPrivilege($privileges)) {
            return false;
        }

        $supervisorBranches = array_intersect($privileges, ['4', '5']);
        if (empty($supervisorBranches)) {
            return false;
        }

        $userBranches = array_map('strval', (array) $this->privilageCabang);
        $visibleBranches = array_intersect(['4', '5'], $userBranches);

        if (empty($visibleBranches)) {
            $visibleBranches = ['4', '5'];
        }

        return !empty(array_intersect($supervisorBranches, $visibleBranches));
    }

    private function isWeekendAbsensiRow($absensiRow)
    {
        if (!empty($absensiRow['tanggal'])) {
            return self::isWeekendDate($absensiRow['tanggal']);
        }

        $hari = isset($absensiRow['hari']) ? strtolower(trim($absensiRow['hari'])) : '';

        return in_array($hari, ['sabtu', 'minggu'], true);
    }

    private function groupAbsensiDataByKaryawan($data)
    {
        $grouped = [];

        foreach ($data as $row) {
            list($nik, $nama) = self::parseAbsensiRowIdentity($row);
            $key = $nik . '|' . $nama;

            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'nik' => $nik,
                    'nama' => $nama,
                    'rows' => [],
                ];
            }

            $grouped[$key]['rows'][] = $row;
        }

        return array_values($grouped);
    }

    private function writeAbsensiExportGroupedByKaryawan($sheet, $data, $branchLabel = null)
    {
        $sheet->getColumnDimension('A')->setWidth(3);
        $sheet->getColumnDimension('B')->setWidth(16);
        $sheet->getColumnDimension('C')->setWidth(14);
        $sheet->getColumnDimension('D')->setWidth(12);
        $sheet->getColumnDimension('E')->setWidth(12);
        $sheet->getColumnDimension('F')->setWidth(10);
        $sheet->getColumnDimension('G')->setWidth(12);
        $sheet->getColumnDimension('H')->setWidth(18);

        $row = 1;

        if ($branchLabel) {
            $sheet->setCellValue('B' . $row, 'Cabang');
            $sheet->setCellValue('C' . $row, $branchLabel);
            $sheet->getStyle('B' . $row . ':C' . $row)->getFont()->setBold(true);
            $row += 2;
        }

        $groups = self::groupAbsensiDataByKaryawan($data);
        if (empty($groups)) {
            return $row;
        }

        foreach ($groups as $index => $group) {
            if ($index > 0) {
                $row++;
            }

            $nikRow = $row;
            $sheet->setCellValue('B' . $row, 'NIK Karyawan');
            $sheet->setCellValue('C' . $row, $group['nik']);
            $sheet->getStyle('B' . $nikRow . ':C' . $nikRow)->getFont()->setBold(true);
            $row++;

            $namaRow = $row;
            $sheet->setCellValue('B' . $row, 'Nama Karyawan');
            $sheet->setCellValue('C' . $row, $group['nama']);
            $sheet->getStyle('B' . $namaRow . ':C' . $namaRow)->getFont()->setBold(true);
            $row++;

            $headerRow = $row;
            $sheet->setCellValue('B' . $row, 'Tanggal');
            $sheet->setCellValue('C' . $row, 'Hari');
            $sheet->setCellValue('D' . $row, 'Masuk');
            $sheet->setCellValue('E' . $row, 'Keluar');
            $sheet->setCellValue('F' . $row, '+ / -');
            $sheet->setCellValue('G' . $row, 'Jam Kerja');
            $sheet->setCellValue('H' . $row, 'Shift');

            $sheet->getStyle('B' . $headerRow . ':H' . $headerRow)
                ->getFont()
                ->setBold(true);
            $sheet->getStyle('B' . $headerRow . ':H' . $headerRow)
                ->getAlignment()
                ->setHorizontal('center');
            $sheet->getStyle('B' . $headerRow . ':H' . $headerRow)
                ->getBorders()
                ->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN);

            $row++;
            $dataStart = $row;

            foreach ($group['rows'] as $absensiRow) {
                $sheet->setCellValue('B' . $row, isset($absensiRow['tanggal']) ? $absensiRow['tanggal'] : '');
                $sheet->setCellValue('C' . $row, isset($absensiRow['hari']) ? $absensiRow['hari'] : '');
                $sheet->setCellValue('D' . $row, isset($absensiRow['masuk']) ? $absensiRow['masuk'] : '');
                $sheet->setCellValue('E' . $row, isset($absensiRow['keluar']) ? $absensiRow['keluar'] : '');
                $sheet->setCellValue('F' . $row, isset($absensiRow['selisih']) ? $absensiRow['selisih'] : '');
                $sheet->setCellValue('G' . $row, isset($absensiRow['jam_kerja']) ? $absensiRow['jam_kerja'] : '');
                $sheet->setCellValue('H' . $row, isset($absensiRow['shift']) ? $absensiRow['shift'] : '');

                if (self::isWeekendAbsensiRow($absensiRow)) {
                    $sheet->getStyle('B' . $row . ':C' . $row)
                        ->getFont()
                        ->getColor()
                        ->setARGB('FFFF0000');
                }

                $row++;
            }

            if ($row > $dataStart) {
                $sheet->getStyle('B' . $dataStart . ':H' . ($row - 1))
                    ->getBorders()
                    ->getAllBorders()
                    ->setBorderStyle(Border::BORDER_THIN);
            }
        }

        return $row;
    }

    private function getExportKaryawanByDepartment(Request $request, $deptId)
    {
        return $this->getMonthlyKaryawanQuery($request, $deptId)
            ->orderBy('master_karyawan.nama_lengkap')
            ->get();
    }

    private function getBranchSupervisorExportKaryawans(Request $request)
    {
        return $this->attendanceEmployees($request, null, true)->leftJoin('master_divisi', 'master_karyawan.id_department', '=', 'master_divisi.id')
            ->select(
                'master_karyawan.id',
                'master_karyawan.nik_karyawan',
                'master_karyawan.nama_lengkap',
                'master_karyawan.is_active',
                'master_karyawan.id_department',
                'master_karyawan.privilage_cabang',
                'master_karyawan.id_cabang',
                'master_divisi.kode_divisi',
                'master_divisi.nama_divisi'
            )
            ->whereNotNull('master_karyawan.privilage_cabang')
            ->where('master_karyawan.privilage_cabang', '!=', '')
            ->orderBy('master_karyawan.nama_lengkap')
            ->get()
            ->filter(function ($karyawan) {
                return self::isBranchSupervisorExportEligible($karyawan->privilage_cabang);
            })
            ->values();
    }

    private function getBranchSupervisorBranchMap()
    {
        return [
            '4' => 'Karawang',
            '5' => 'Pemalang',
        ];
    }

    private function filterBranchSupervisorKaryawansByBranch($karyawans, $branchId)
    {
        $branchId = (string) $branchId;

        return $karyawans->filter(function ($karyawan) use ($branchId) {
            $privileges = self::parsePrivilageCabang($karyawan->privilage_cabang);

            return in_array($branchId, $privileges, true);
        })->values();
    }

    private function appendBranchSupervisorMonthlySheets(Request $request, $spreadsheet, &$sheetIndex, $year, $month, $lastDay)
    {
        $allSupervisors = $this->getBranchSupervisorExportKaryawans($request);

        foreach (self::getBranchSupervisorBranchMap() as $branchId => $branchName) {
            if ($sheetIndex > 0) {
                $spreadsheet->createSheet();
            }

            $sheet = $spreadsheet->getSheet($sheetIndex);
            $karyawans = self::filterBranchSupervisorKaryawansByBranch($allSupervisors, $branchId);
            $data = $karyawans->isEmpty()
                ? []
                : self::buildMonthlyAbsensiDataForKaryawans($karyawans, $year, $month, $lastDay, true);

            self::writeAbsensiExportGroupedByKaryawan($sheet, $data, $branchName);
            $sheet->setTitle($this->sanitizeSheetTitle($sheet, 'Branch Sup ' . $branchName, $spreadsheet));

            $sheetIndex++;
        }
    }

    private function getMonthlyKaryawanQuery(Request $request, $deptId = null)
    {
        return $this->attendanceEmployees($request, $deptId)->leftJoin('master_divisi', 'master_karyawan.id_department', '=', 'master_divisi.id')
            ->select(
                'master_karyawan.id',
                'master_karyawan.nik_karyawan',
                'master_karyawan.nama_lengkap',
                'master_karyawan.is_active',
                'master_karyawan.id_department',
                'master_divisi.kode_divisi',
                'master_divisi.nama_divisi'
            );
    }

    private function exportMonthlyAllDepartments(Request $request, $year, $month, $lastDay, $path)
    {
        $divisis = MasterDivisi::where('is_active', true)->orderBy('nama_divisi')->get();
        if ($divisis->isEmpty()) {
            return null;
        }

        $spreadsheet = new Spreadsheet();
        $i = 0;

        foreach ($divisis as $divisi) {
            if (self::isBranchSupervisorDepartment($divisi)) {
                self::appendBranchSupervisorMonthlySheets($request, $spreadsheet, $i, $year, $month, $lastDay);
                continue;
            }

            $karyawans = self::getExportKaryawanByDepartment($request, $divisi->id);

            if ($i > 0) {
                $spreadsheet->createSheet();
            }

            $sheet = $spreadsheet->getSheet($i);

            $data = $karyawans->isEmpty()
                ? []
                : self::buildMonthlyAbsensiDataForKaryawans($karyawans, $year, $month, $lastDay, true);
            self::writeAbsensiExportGroupedByKaryawan($sheet, $data);
            $sheet->setTitle($this->sanitizeSheetTitle($sheet, $divisi->nama_divisi, $spreadsheet));

            $i++;
        }

        $spreadsheet->setActiveSheetIndex(0);
        $fileName = 'Monthly-Absensi_ALL_' . $year . '-' . $month . $this->attendanceExportSuffix($request);
        $writer = new Xlsx($spreadsheet);
        $writer->save($path . $fileName);

        return $fileName;
    }

    public function exportAbsenMonthly(Request $request)
    {
        try {
            $periode = self::parseBulanAbsensi($request->bulan, $request->tanggal);
            if ($periode === null) {
                return response()->json([
                    'message' => 'Format bulan tidak valid. Gunakan format YYYY-MM.'
                ], 422);
            }

            $year = $periode['year'];
            $month = $periode['month'];
            $lastDay = self::daysInMonth((int) $month, (int) $year);
            $deptId = $request->id_department ?: $request->idDivisi;
            $path = self::getAbsensiExportPath();

            if ($request->export == 'single') {
                if (!$request->id_karyawan && ($deptId === 'all' || $deptId === null || $deptId === '')) {
                    $fileName = self::exportMonthlyAllDepartments($request, $year, $month, $lastDay, $path);
                    if ($fileName === null) {
                        return response()->json([
                            'message' => 'Data karyawan tidak ditemukan.'
                        ], 404);
                    }

                    return response()->json([
                        'data' => $fileName
                    ], 200);
                }

                $spreadsheet = new Spreadsheet();
                $sheet = $spreadsheet->getActiveSheet();
                self::setupAbsensiExportSheet($sheet);

                if ($request->id_karyawan) {
                    $cekKaryawan = $this->attendanceEmployees($request, $deptId)->whereKey($request->id_karyawan)->first();
                    if ($cekKaryawan === null) {
                        return response()->json([
                            'message' => 'Data karyawan tidak ditemukan.'
                        ], 404);
                    }

                    $data = self::buildMonthlyAbsensiData(
                        $cekKaryawan->id,
                        $year,
                        $month,
                        $lastDay,
                        $cekKaryawan->nik_karyawan,
                        $cekKaryawan->nama_lengkap
                    );
                    self::writeAbsensiExportRows($sheet, $data);
                    $sheet->setTitle($this->sanitizeSheetTitle($sheet, $cekKaryawan->nama_lengkap, $spreadsheet));
                    $fileName = 'Monthly-Absensi_' . $cekKaryawan->nik_karyawan . '_' . $year . '-' . $month . $this->attendanceExportSuffix($request);
                } else {
                    $divisi = MasterDivisi::where('id', (int) $deptId)->where('is_active', true)->first();

                    if ($divisi && self::isBranchSupervisorDepartment($divisi)) {
                        $spreadsheet = new Spreadsheet();
                        $sheetIndex = 0;
                        self::appendBranchSupervisorMonthlySheets($request, $spreadsheet, $sheetIndex, $year, $month, $lastDay);
                        $spreadsheet->setActiveSheetIndex(0);
                        $fileName = 'Monthly-Absensi_BranchSupervisor_' . $year . '-' . $month . $this->attendanceExportSuffix($request);
                        $writer = new Xlsx($spreadsheet);
                        $writer->save($path . $fileName);

                        return response()->json([
                            'data' => $fileName
                        ], 200);
                    }

                    $karyawans = $divisi
                        ? self::getExportKaryawanByDepartment($request, $divisi->id)
                        : $this->getMonthlyKaryawanQuery($request, $deptId)->get();

                    if ($karyawans->isEmpty()) {
                        return response()->json([
                            'message' => 'Data karyawan tidak ditemukan.'
                        ], 404);
                    }

                    $data = self::buildMonthlyAbsensiDataForKaryawans($karyawans, $year, $month, $lastDay, true);
                    self::writeAbsensiExportRows($sheet, $data);

                    $deptName = $karyawans[0]->nama_divisi ?: 'Departemen';
                    $deptCode = $karyawans[0]->kode_divisi ?: 'DEPT';
                    $sheet->setTitle($this->sanitizeSheetTitle($sheet, $deptName, $spreadsheet));
                    $fileName = 'Monthly-Absensi_' . $deptCode . '_' . $year . '-' . $month . $this->attendanceExportSuffix($request);
                }

                $writer = new Xlsx($spreadsheet);
                $writer->save($path . $fileName);

                return response()->json([
                    'data' => $fileName
                ], 200);
            }

            $fileName = self::exportMonthlyAllDepartments($request, $year, $month, $lastDay, $path);
            if ($fileName === null) {
                return response()->json([
                    'message' => 'Data karyawan tidak ditemukan.'
                ], 404);
            }

            return response()->json([
                'data' => $fileName
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage()
            ], 500);
        }
    }
    
    private function sanitizeSheetTitle($sheet, $title, $spreadsheet)
    {
        $title = str_replace(['\\', '/', '?', '*', ':', '[', ']'], '', $title);
        $title = substr($title, 0, 31);
        if ($title === '' || $title === false) {
            $title = 'Sheet';
        }
        $currentTitle = $sheet->getTitle();
        $existingTitles = [];
        foreach ($spreadsheet->getSheetNames() as $name) {
            if (strtolower($name) !== strtolower($currentTitle)) {
                $existingTitles[strtolower($name)] = true;
            }
        }
        $tempTitle = $title;
        $counter = 1;
        while (isset($existingTitles[strtolower($tempTitle)])) {
            $suffix = ' ' . $counter;
            $tempTitle = substr($title, 0, 31 - strlen($suffix)) . $suffix;
            $counter++;
        }
        return $tempTitle;
    }
    
    // Tested - Clear
    public function rangeMonth()
    {
        $datestr = DATE('Y-m-d');
        date_default_timezone_set(date_default_timezone_get());
        $dt = strtotime($datestr);
        return array(
            "start" => date('Y-m-d', strtotime('first day of this month', $dt)),
            "end" => date('Y-m-d', strtotime('last day of this month', $dt))
        );
    }
    // Tested - Clear
    public function rangeWeek()
    {
        $datestr = DATE('Y-m-d');
        date_default_timezone_set(date_default_timezone_get());
        $dt = strtotime($datestr);
        return array(
            "start" => date('N', $dt) == 1 ? date('Y-m-d', $dt) : date('Y-m-d', strtotime('last monday', $dt)),
            "end" => date('N', $dt) == 7 ? date('Y-m-d', $dt) : date('Y-m-d', strtotime('next sunday', $dt))
        );
    }

    public function getMonthlyAttendance(int $karyawanId, string $month): array
    {
        $rows = $this->getMonthlyAttendanceBulk([$karyawanId], $month);

        return $rows;
    }

    /**
     * Satu query shift/punch per bulan untuk banyak karyawan (untuk sync alpa / batch job).
     *
     * @param list<int> $karyawanIds
     * @return list<array<string, mixed>>
     */
    public function getMonthlyAttendanceBulk(array $karyawanIds, string $month): array
    {
        $karyawanIds = array_values(array_unique(array_filter(array_map('intval', $karyawanIds), fn ($id) => $id > 0)));
        if ($karyawanIds === []) {
            return [];
        }

        $periode = self::parseBulanAbsensi($month, null);
        if ($periode === null) {
            return [];
        }

        $karyawans = MasterKaryawan::query()->whereIn('id', $karyawanIds)->get();
        if ($karyawans->isEmpty()) {
            return [];
        }

        $monthNum = $periode['month'];
        $year = $periode['year'];
        $lastDay = self::daysInMonth((int) $monthNum, (int) $year);

        $rows = $this->buildMonthlyAbsensiDataForKaryawans($karyawans, $year, $monthNum, $lastDay);
        $nikToId = $karyawans->pluck('id', 'nik_karyawan');

        foreach ($rows as &$row) {
            $row['karyawan_id'] = (int) ($nikToId[$row['nik'] ?? ''] ?? 0);
        }
        unset($row);

        return $rows;
    }

    /**
     * Jumlah hari dalam bulan tanpa ext-calendar (sering belum terpasang di Docker lokal).
     */
    private static function daysInMonth(int $month, int $year): int
    {
        return (int) date('t', mktime(0, 0, 0, $month, 1, $year));
    }
}
