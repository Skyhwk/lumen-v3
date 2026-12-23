<?php

namespace App\Services\Hr;

use App\Models\Absensi;
use App\Models\MasterKaryawan;
use App\Models\PengaturanHariKerjaAbsensi;
use App\Models\RekapLiburKalender;
use App\Models\RekapMasukKerja;
use App\Services\Payroll\PayrollWorkingDaysService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class MonthlyAbsensiGenerateOrchestrator
{
    public const GRADES_AUTO_GENERATE = ['STAFF', 'SUPERVISOR'];

    /** @var MonthlyAbsensiDataBuilder */
    private $builder;
    private $jobHistory;

    public function __construct(MonthlyAbsensiDataBuilder $builder = null)
    {
        $this->builder = $builder ?? new MonthlyAbsensiDataBuilder();
        $this->jobHistory = new AttendanceJobHistory();
    }

    public function resolveTargetBulanYm(?string $asOfYmd = null): string
    {
        return AbsensiPeriodeService::resolveTargetBulanYmStaff($asOfYmd);
    }

    public function hasActiveRekap(int $karyawanId, string $bulanYm): bool
    {
        $parts = explode('-', $bulanYm);

        return RekapMasukKerja::where('karyawan_id', $karyawanId)
            ->where('tahun', $parts[0] ?? '')
            ->where('bulan', $bulanYm)
            ->where('is_active', true)
            ->exists();
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array{absensi: array<int, array<string, mixed>>, data: array<int, array<string, mixed>>}
     */
    public function buildPayloadFromRows(array $rows): array
    {
        $absensi = [];
        $data = [];

        foreach ($rows as $row) {
            $masuk = trim((string) ($row['masuk'] ?? ''));
            $keluar = trim((string) ($row['keluar'] ?? ''));

            $data[] = [
                'tanggal' => $row['tanggal'] ?? '',
                'shift' => $row['shift'] ?? '',
                'masuk' => $masuk,
                'keluar' => $keluar,
            ];

            if ($masuk === '' && $keluar === '') {
                continue;
            }

            $absensi[] = [
                'id' => $row['karyawan_id'] ?? null,
                'tgl' => $row['tanggal'] ?? '',
                'hari' => $row['hari'] ?? '',
                'masuk' => $masuk,
                'keluar' => $keluar,
                'tgl_masuk' => $row['tgl_masuk'] ?? '',
                'tgl_keluar' => $row['tgl_keluar'] ?? '',
                'id_masuk' => $row['id_masuk'] ?? '',
                'id_keluar' => $row['id_keluar'] ?? '',
                'shift' => $row['shift'] ?? '',
            ];
        }

        return ['absensi' => $absensi, 'data' => $data];
    }

    /**
     * @param array<int, mixed>|null $absensiItems
     * @param array<int, mixed> $rekapRows
     */
    public function persistGenerate(
        int $karyawanId,
        string $bulanYm,
        ?array $absensiItems,
        array $rekapRows,
        ?int $actorKaryawanId
    ): void {
        if ($absensiItems !== null && $absensiItems !== []) {
            $this->applyAbsensiGenerateItems($absensiItems, $karyawanId, $bulanYm);
        }

        $tahun = substr($bulanYm, 0, 4);
        $result = $this->calculateRekap($karyawanId, $bulanYm, $rekapRows, true);
        $existing = $result['existing'];
        $masukKerja = $result['tanggal'];
        $hariKerjaExpected = $result['hari_kerja'];

        if ($existing) {
            RekapMasukKerja::where('karyawan_id', $karyawanId)
                ->where('tahun', $tahun)
                ->where('bulan', $bulanYm)
                ->where('is_active', true)
                ->update([
                    'rejected_by' => $actorKaryawanId,
                    'rejected_at' => date('Y-m-d H:i:s'),
                    'is_active' => false,
                ]);
        }

        RekapMasukKerja::insert([
            'karyawan_id' => $karyawanId,
            'tahun' => $tahun,
            'bulan' => $bulanYm,
            'tanggal' => json_encode($masukKerja),
            'hari_kerja' => $hariKerjaExpected,
            'workday_snapshot' => json_encode($result['snapshot'], JSON_THROW_ON_ERROR),
            'added_by' => $actorKaryawanId,
            'added_at' => date('Y-m-d H:i:s'),
            'is_active' => true,
        ]);
    }

    /**
     * Preview hari kerja vs masuk tanpa menulis database.
     *
     * @param  array<int, mixed>  $rekapRows
     * @return array{hari_kerja: int, masuk_kerja: int, tidak_hadir: int, pola_hari_kerja: string, pola_hari_kerja_label: string}
     */
    public function previewRekapMetrics(int $karyawanId, string $bulanYm, array $rekapRows): array
    {
        $result = $this->calculateRekap($karyawanId, $bulanYm, $rekapRows, false);
        unset($result['existing'], $result['tanggal'], $result['snapshot']);

        return $result;
    }

    private function calculateRekap(int $karyawanId, string $bulanYm, array $rekapRows, bool $lock): array
    {
        if (!preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $bulanYm)) {
            throw new \DomainException('Periode absensi tidak valid.');
        }
        $tahun = substr($bulanYm, 0, 4);
        $employees = MasterKaryawan::select('id_jabatan', 'id_department', 'grade', 'updated_at');
        $active = RekapMasukKerja::where('karyawan_id', $karyawanId)
            ->where('tahun', $tahun)->where('bulan', $bulanYm)->where('is_active', true);
        if ($lock) {
            $employees->lockForUpdate();
            $active->lockForUpdate();
        }
        $employee = $employees->find($karyawanId);
        if (!$employee) {
            throw new \DomainException('Karyawan tidak ditemukan.');
        }
        $existing = $active->first();
        $snapshot = $existing && $existing->workday_snapshot
            ? json_decode($existing->workday_snapshot, true, 512, JSON_THROW_ON_ERROR) : null;
        if (isset($snapshot['grade']) && AbsensiPeriodeService::usesSupervisorPeriod($snapshot['grade'])
            !== AbsensiPeriodeService::usesSupervisorPeriod($employee->grade)) {
            throw new \DomainException("Rentang periode grade berubah. Periksa rekap {$bulanYm} sebelum generate ulang.");
        }
        $idJabatan = $this->jobHistory->resolve(
            $karyawanId, $bulanYm, $employee->id_jabatan, $snapshot, $existing !== null, $employee->updated_at ?? null
        );
        $grade = $employee->grade;
        $idDepartment = $employee->id_department;
        $pola = PayrollWorkingDaysService::resolvePolaHariKerja($idJabatan, $bulanYm);

        if (!PayrollWorkingDaysService::usesAssignedShifts($idJabatan, $bulanYm)) {
            $requiredYears = [$tahun];
            if (AbsensiPeriodeService::usesSupervisorPeriod($grade)) {
                $range = AbsensiPeriodeService::resolveRange($bulanYm, $grade);
                $requiredYears = array_values(array_unique([
                    substr($range['start_ymd'], 0, 4),
                    substr($range['end_ymd'], 0, 4),
                ]));
            }

            foreach ($requiredYears as $requiredYear) {
                if (!RekapLiburKalender::where('tahun', $requiredYear)->where('is_active', true)->exists()) {
                    throw new \DomainException('Kalender hari kerja belum diatur untuk tahun ' . $requiredYear . '.');
                }
            }
        }

        $eligibleDates = PayrollWorkingDaysService::eligibleWorkDateIndexForKaryawan(
            $karyawanId,
            $bulanYm,
            $idJabatan,
            $rekapRows,
            $grade,
            $idDepartment
        );

        $hariKerjaExpected = count($eligibleDates);
        $masukKerja = PayrollWorkingDaysService::collectMasukKerjaDates(
            $rekapRows,
            $idJabatan,
            $bulanYm,
            $karyawanId,
            $grade,
            $idDepartment,
            $eligibleDates
        );
        $masukCount = count($masukKerja);

        return [
            'existing' => $existing,
            'tanggal' => $masukKerja,
            'snapshot' => [
                'id_jabatan' => $idJabatan,
                'grade' => $grade,
                'pola' => $pola,
                'dates' => array_keys($eligibleDates),
            ],
            'hari_kerja' => $hariKerjaExpected,
            'masuk_kerja' => $masukCount,
            'tidak_hadir' => max(0, $hariKerjaExpected - $masukCount),
            'pola_hari_kerja' => $pola,
            'pola_hari_kerja_label' => PengaturanHariKerjaAbsensi::POLA_LABELS[$pola] ?? $pola,
        ];
    }

    /**
     * @return array{
     *     dry_run: bool,
     *     processed: int,
     *     generated: int,
     *     would_generate: int,
     *     skipped: int,
     *     failed: int,
     *     details: list<array<string, mixed>>
     * }
     */
    /**
     * @param  string|null  $bulanYm  Override eksplisit untuk semua grade (opsi --bulan)
     * @param  string|null  $asOfYmd  Acuan WIB bila bulanYm null (staff vs SPV boleh beda)
     * @param  string|null  $gradeFilter  STAFF|SUPERVISOR — batasi satu grade
     */
    public function generateForStaffSupervisor(
        ?string $bulanYm = null,
        bool $skipExisting = true,
        bool $dryRun = false,
        ?string $asOfYmd = null,
        ?string $gradeFilter = null
    ): array {
        $grades = self::GRADES_AUTO_GENERATE;
        $normalizedFilter = $gradeFilter !== null && $gradeFilter !== ''
            ? AbsensiPeriodeService::normalizeGrade($gradeFilter)
            : null;
        if ($normalizedFilter !== null) {
            $grades = in_array($normalizedFilter, self::GRADES_AUTO_GENERATE, true)
                ? [$normalizedFilter]
                : [];
        }

        $bulanStaff = $bulanYm ?? AbsensiPeriodeService::resolveTargetBulanYmStaff($asOfYmd);
        $bulanSupervisor = $bulanYm ?? AbsensiPeriodeService::resolveTargetBulanYmSupervisor($asOfYmd);

        // Pastikan pengaturan HRD yang dibaca selalu yang terbaru untuk eksekusi batch ini
        PayrollWorkingDaysService::clearPolaCache();

        $employees = MasterKaryawan::query()
            ->select('id', 'nik_karyawan', 'nama_lengkap', 'grade')
            ->where('is_active', true)
            ->whereIn('grade', $grades)
            ->orderBy('id')
            ->get();

        $summary = [
            'dry_run' => $dryRun,
            'processed' => 0,
            'generated' => 0,
            'would_generate' => 0,
            'skipped' => 0,
            'failed' => 0,
            'details' => [],
        ];

        foreach ($employees as $employee) {
            $summary['processed']++;
            $karyawanId = (int) $employee->id;
            $employeeGrade = (string) ($employee->grade ?? '');
            $bulanForEmployee = AbsensiPeriodeService::usesSupervisorPeriod($employeeGrade)
                ? $bulanSupervisor
                : $bulanStaff;

            if ($skipExisting && $this->hasActiveRekap($karyawanId, $bulanForEmployee)) {
                $summary['skipped']++;
                $summary['details'][] = [
                    'karyawan_id' => $karyawanId,
                    'nik' => $employee->nik_karyawan,
                    'nama' => $employee->nama_lengkap,
                    'status' => 'skipped',
                    'message' => 'Rekap aktif untuk periode ini sudah ada.',
                ];

                continue;
            }

            try {
                $rows = $this->builder->buildForKaryawan($karyawanId, $bulanForEmployee);
                if ($rows === []) {
                    $summary['failed']++;
                    $summary['details'][] = [
                        'karyawan_id' => $karyawanId,
                        'nik' => $employee->nik_karyawan,
                        'nama' => $employee->nama_lengkap,
                        'status' => 'failed',
                        'message' => 'Data karyawan tidak ditemukan atau format bulan tidak valid.',
                    ];

                    continue;
                }

                $payload = $this->buildPayloadFromRows($rows);

                if ($dryRun) {
                    $metrics = $this->previewRekapMetrics($karyawanId, $bulanForEmployee, $payload['data']);
                    $summary['would_generate']++;
                    $summary['details'][] = [
                        'karyawan_id' => $karyawanId,
                        'nik' => $employee->nik_karyawan,
                        'nama' => $employee->nama_lengkap,
                        'status' => 'would_generate',
                        'message' => 'Simulasi — tidak disimpan.',
                        'pola_hari_kerja' => $metrics['pola_hari_kerja'],
                        'pola_hari_kerja_label' => $metrics['pola_hari_kerja_label'],
                        'hari_kerja' => $metrics['hari_kerja'],
                        'masuk_kerja' => $metrics['masuk_kerja'],
                        'tidak_hadir' => $metrics['tidak_hadir'],
                    ];

                    continue;
                }

                $generated = DB::transaction(function () use ($karyawanId, $bulanForEmployee, $payload, $skipExisting) {
                    // Lock a row that exists even before the first monthly rekap.
                    // Concurrent automatic commands wait here, then recheck.
                    $employee = MasterKaryawan::where('id', $karyawanId)->lockForUpdate()->first();
                    if (!$employee) {
                        throw new \RuntimeException('Karyawan tidak ditemukan.');
                    }
                    if ($skipExisting && $this->hasActiveRekap($karyawanId, $bulanForEmployee)) {
                        return false;
                    }
                    $this->persistGenerate(
                        $karyawanId,
                        $bulanForEmployee,
                        // Generate (cron & portal) hanya rekap; ubah punch via Update / koreksi HRD.
                        null,
                        $payload['data'],
                        null
                    );
                    return true;
                });

                if (!$generated) {
                    $summary['skipped']++;
                    $summary['details'][] = [
                        'karyawan_id' => $karyawanId,
                        'nik' => $employee->nik_karyawan,
                        'nama' => $employee->nama_lengkap,
                        'status' => 'skipped',
                        'message' => 'Rekap aktif untuk periode ini sudah ada.',
                    ];
                    continue;
                }

                $summary['generated']++;
                $summary['details'][] = [
                    'karyawan_id' => $karyawanId,
                    'nik' => $employee->nik_karyawan,
                    'nama' => $employee->nama_lengkap,
                    'status' => 'generated',
                    'message' => 'OK',
                ];
            } catch (\Throwable $e) {
                $summary['failed']++;
                $summary['details'][] = [
                    'karyawan_id' => $karyawanId,
                    'nik' => $employee->nik_karyawan,
                    'nama' => $employee->nama_lengkap,
                    'status' => 'failed',
                    'message' => $e->getMessage(),
                ];

                Log::error('absensi:generate-monthly gagal per karyawan', [
                    'karyawan_id' => $karyawanId,
                    'bulan' => $bulanForEmployee,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $summary;
    }

    public function normalizeJamForDb(?string $jam): string
    {
        if ($jam === null) {
            return '';
        }

        $jam = trim((string) $jam);
        if ($jam === '') {
            return '';
        }

        if (preg_match('/^\d{1,2}:\d{2}$/', $jam)) {
            return $this->formatJamHmForDb($jam) . ':00';
        }

        if (preg_match('/^(\d{1,2}:\d{2}):\d{2}$/', $jam, $m)) {
            return $this->formatJamHmForDb($m[1]) . ':00';
        }

        return $jam;
    }

    /**
     * @param array<int, mixed> $absensiItems
     */
    private function applyAbsensiGenerateItems(array $absensiItems, int $karyawanId, string $bulanYm): void
    {
        $items = [];
        foreach ($absensiItems as $value) {
            $items[] = $this->castAbsensiItem($value);
        }

        if ($items === []) {
            return;
        }

        $karyawan = MasterKaryawan::select('grade')->find($karyawanId);
        $bounds = PayrollWorkingDaysService::periodBounds(
            $bulanYm,
            $karyawan ? (string) ($karyawan->grade ?? '') : null
        );
        $existing = Absensi::where('karyawan_id', $karyawanId)
            ->whereBetween('tanggal', [$bounds['start'], date('Y-m-d', strtotime($bounds['end'] . ' +1 day'))])
            ->get(['id', 'tanggal', 'status']);

        $insertRows = [];
        $updates = [];
        $keepBySlot = [];

        foreach ($items as $dataAbsen) {
            $kid = (int) ($dataAbsen->id ?? $karyawanId);
            $masukJam = $this->normalizeJamForDb($dataAbsen->masuk ?? '');
            $keluarJam = $this->normalizeJamForDb($dataAbsen->keluar ?? '');

            if ($masukJam !== '') {
                if (!empty($dataAbsen->id_masuk)) {
                    $idMasuk = (int) $dataAbsen->id_masuk;
                    $updates[$idMasuk] = $masukJam;
                    $keepBySlot['Masuk|' . $dataAbsen->tgl_masuk] = $idMasuk;
                } else {
                    $insertRows[] = [
                        'karyawan_id' => $kid,
                        'tanggal' => $dataAbsen->tgl,
                        'hari' => MonthlyAbsensiDataBuilder::hariIndonesia($dataAbsen->tgl),
                        'jam' => $masukJam,
                        'status' => 'Masuk',
                    ];
                }
            }

            if ($keluarJam !== '') {
                if (!empty($dataAbsen->id_keluar)) {
                    $idKeluar = (int) $dataAbsen->id_keluar;
                    $updates[$idKeluar] = $keluarJam;
                    $keepBySlot['Keluar|' . $dataAbsen->tgl_keluar] = $idKeluar;
                } else {
                    $tanggal = $dataAbsen->tgl;
                    if (\App\Models\MasterShiftKaryawan::isOvernight($dataAbsen->shift ?? null)) {
                        $tanggal = date('Y-m-d', strtotime($dataAbsen->tgl . ' +1 day'));
                    }
                    $insertRows[] = [
                        'karyawan_id' => $kid,
                        'tanggal' => $tanggal,
                        'hari' => MonthlyAbsensiDataBuilder::hariIndonesia($tanggal),
                        'jam' => $keluarJam,
                        'status' => 'Keluar',
                    ];
                }
            }
        }

        $deleteIds = [];
        foreach ($existing as $row) {
            $key = $row->status . '|' . $row->tanggal;
            if (isset($keepBySlot[$key]) && (int) $row->id !== $keepBySlot[$key]) {
                $deleteIds[] = $row->id;
            }
        }

        if ($deleteIds !== []) {
            Absensi::whereIn('id', array_values(array_unique($deleteIds)))->delete();
        }

        foreach ($updates as $id => $jam) {
            Absensi::where('id', $id)->update([
                'kode_kartu' => null,
                'jam' => $jam,
            ]);
        }

        foreach (array_chunk($insertRows, 100) as $chunk) {
            if ($chunk !== []) {
                Absensi::insert($chunk);
            }
        }
    }

    private function castAbsensiItem($value): object
    {
        if (is_object($value)) {
            return $value;
        }

        if (is_array($value)) {
            return (object) $value;
        }

        return (object) json_decode(json_encode($value), true);
    }

    private function formatJamHmForDb(string $jam): string
    {
        if (preg_match('/^(\d{1,2}):(\d{2})/', trim($jam), $m)) {
            return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }

        return $jam;
    }
}
