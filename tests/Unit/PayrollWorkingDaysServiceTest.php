<?php

namespace Tests\Unit;

use App\Models\PengaturanHariKerjaAbsensi;
use App\Models\ShiftKaryawan;
use App\Services\Payroll\PayrollWorkingDaysService;
use Illuminate\Support\Facades\DB;

class PayrollWorkingDaysServiceTest extends \TestCase
{
    private const JABATAN_MON_FRI = 990101;
    private const JABATAN_MON_SAT = 990102;
    private const JABATAN_SHIFT = 990103;
    private const JABATAN_UNSET = 990104;

    private const KARYAWAN_MON_FRI = 999999101;
    private const KARYAWAN_MON_SAT = 999999102;
    private const KARYAWAN_SHIFT = 999999103;
    private const KARYAWAN_UNSET = 999999104;

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        PayrollWorkingDaysService::clearPolaCache();
    }

    protected function tearDown(): void
    {
        PayrollWorkingDaysService::clearPolaCache();
        DB::rollBack();
        parent::tearDown();
    }

    private function createAturan(int $idJabatan, string $pola, string $mulai, ?string $sampai = null, bool $isActive = true, ?int $idDivisi = 9901): void
    {
        PengaturanHariKerjaAbsensi::create([
            'id_divisi' => $idDivisi,
            'id_jabatan' => $idJabatan,
            'pola_hari_kerja' => $pola,
            'berlaku_mulai' => $mulai,
            'berlaku_sampai' => $sampai,
            'is_active' => $isActive ? 1 : 0,
            'created_by' => 'phpunit',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        PayrollWorkingDaysService::clearPolaCache();
    }

    private function createShift(int $karyawanId, string $tanggal, string $shift): void
    {
        DB::table('shift_karyawan')->insert([
            'karyawan_id' => $karyawanId,
            'tanggal' => $tanggal,
            'shift' => $shift,
        ]);
    }

    public function testResolvePolaReadsByJabatanAndPeriodWithSeninJumatDefault(): void
    {
        $this->createAturan(self::JABATAN_MON_SAT, PengaturanHariKerjaAbsensi::POLA_SENIN_JUMAT, '2026-01-01', '2026-06-01');
        $this->createAturan(self::JABATAN_MON_SAT, PengaturanHariKerjaAbsensi::POLA_SENIN_SABTU, '2026-07-01', '2026-12-01');
        $this->createAturan(self::JABATAN_SHIFT, PengaturanHariKerjaAbsensi::POLA_SHIFT, '2026-01-01', null);
        // Pengaturan nonaktif / dibatalkan tidak boleh terbaca
        $this->createAturan(self::JABATAN_UNSET, PengaturanHariKerjaAbsensi::POLA_SHIFT, '2026-01-01', null, false);

        $this->assertSame(
            PengaturanHariKerjaAbsensi::POLA_SENIN_JUMAT,
            PayrollWorkingDaysService::resolvePolaHariKerja(self::JABATAN_MON_SAT, '2026-03')
        );
        $this->assertSame(
            PengaturanHariKerjaAbsensi::POLA_SENIN_SABTU,
            PayrollWorkingDaysService::resolvePolaHariKerja(self::JABATAN_MON_SAT, '2026-09')
        );
        // Di luar rentang pengaturan → fallback Senin–Jumat
        $this->assertSame(
            PengaturanHariKerjaAbsensi::POLA_SENIN_JUMAT,
            PayrollWorkingDaysService::resolvePolaHariKerja(self::JABATAN_MON_SAT, '2027-01')
        );
        $this->assertSame(
            PengaturanHariKerjaAbsensi::POLA_SHIFT,
            PayrollWorkingDaysService::resolvePolaHariKerja(self::JABATAN_SHIFT, '2026-09')
        );
        $this->assertSame(
            PengaturanHariKerjaAbsensi::POLA_SENIN_JUMAT,
            PayrollWorkingDaysService::resolvePolaHariKerja(self::JABATAN_UNSET, '2026-09')
        );

        $this->assertNotContains(self::JABATAN_MON_SAT, PayrollWorkingDaysService::jabatanIncludeSaturday('2026-03'));
        $this->assertContains(self::JABATAN_MON_SAT, PayrollWorkingDaysService::jabatanIncludeSaturday('2026-09'));
        $this->assertTrue(PayrollWorkingDaysService::usesAssignedShifts(self::JABATAN_SHIFT, '2026-09'));
        $this->assertFalse(PayrollWorkingDaysService::usesAssignedShifts(self::JABATAN_UNSET, '2026-09'));
    }

    public function testNoHardcodeDependencyOnOldDepartmentOrJabatanIds(): void
    {
        // Tanpa pengaturan HRD: ID divisi Analyst lama (20) & ID jabatan lama (94) tetap default Senin–Jumat
        $periode = '2026-01';
        $this->assertFalse(PayrollWorkingDaysService::usesAssignedShifts(self::JABATAN_UNSET, $periode));

        $counts = PayrollWorkingDaysService::calendarCountsForPeriod($periode);
        $expected = PayrollWorkingDaysService::expectedHariKerjaForKaryawan(
            self::KARYAWAN_UNSET,
            self::JABATAN_UNSET,
            $periode,
            'STAFF',
            20 // id_department Analyst lama tidak lagi memaksa pola Shift
        );
        $this->assertSame($counts['mon_fri'], $expected);

        // Kode shift security/OB tidak boleh menimpa aturan HRD pada jabatan Senin–Jumat
        $this->createAturan(self::JABATAN_MON_FRI, PengaturanHariKerjaAbsensi::POLA_SENIN_JUMAT, '2026-01-01', null);
        $this->createShift(self::KARYAWAN_MON_FRI, '2026-01-03', 'SHSECURITY'); // Sabtu
        $this->createShift(self::KARYAWAN_MON_FRI, '2026-01-04', '24JAM');      // Minggu

        $this->assertFalse(
            PayrollWorkingDaysService::shouldCountMasukKerjaDay('2026-01-03', 'SHOB', self::JABATAN_MON_FRI, $periode)
        );
        $this->assertFalse(
            PayrollWorkingDaysService::shouldCountMasukKerjaDay('2026-01-04', 'SHSECURITY', self::JABATAN_MON_FRI, $periode)
        );
        $this->assertSame(
            $counts['mon_fri'],
            PayrollWorkingDaysService::expectedHariKerjaForKaryawan(self::KARYAWAN_MON_FRI, self::JABATAN_MON_FRI, $periode, 'STAFF', 20)
        );
    }

    public function testSaturdayShiftOffAndLiburExcludedFromEligibleWorkDaysForSaturdayJabatan(): void
    {
        $periode = '2026-01';
        $this->createAturan(self::JABATAN_MON_SAT, PengaturanHariKerjaAbsensi::POLA_SENIN_SABTU, '2026-01-01', null);

        $base = PayrollWorkingDaysService::eligibleWorkDateIndex($periode, self::JABATAN_MON_SAT);
        $this->assertArrayHasKey('2026-01-03', $base); // Sabtu masuk ke pola Senin–Sabtu

        $adjusted = PayrollWorkingDaysService::eligibleWorkDateIndexForKaryawan(
            self::KARYAWAN_MON_SAT,
            $periode,
            self::JABATAN_MON_SAT,
            [
                ['tanggal' => '2026-01-03', 'shift' => 'off'],
                ['tanggal' => '2026-01-10', 'shift' => 'Libur'],
            ]
        );

        $this->assertArrayNotHasKey('2026-01-03', $adjusted);
        $this->assertArrayNotHasKey('2026-01-10', $adjusted);
        $this->assertSame(count($base) - 2, count($adjusted));
    }

    public function testShiftPatternFollowsEmployeeScheduleAndExcludesOffAndLibur(): void
    {
        $periode = '2026-01';
        $this->createAturan(self::JABATAN_SHIFT, PengaturanHariKerjaAbsensi::POLA_SHIFT, '2026-01-01', null);

        $this->createShift(self::KARYAWAN_SHIFT, '2026-01-03', 'SHSECURITY'); // Sabtu kerja
        $this->createShift(self::KARYAWAN_SHIFT, '2026-01-04', 'SHSECURITY'); // Minggu kerja
        $this->createShift(self::KARYAWAN_SHIFT, '2026-01-05', 'OFF');        // OFF tidak dihitung
        $this->createShift(self::KARYAWAN_SHIFT, '2026-01-06', 'Libur');      // Libur tidak dihitung

        $expected = PayrollWorkingDaysService::expectedHariKerjaForKaryawan(
            self::KARYAWAN_SHIFT,
            self::JABATAN_SHIFT,
            $periode,
            'STAFF'
        );
        $this->assertSame(2, $expected);

        $masuk = PayrollWorkingDaysService::collectMasukKerjaDates(
            [
                ['tanggal' => '2026-01-03', 'shift' => 'SHSECURITY', 'masuk' => '07:00', 'keluar' => '19:00'],
                ['tanggal' => '2026-01-05', 'shift' => 'OFF', 'masuk' => '07:00', 'keluar' => '19:00'],
                ['tanggal' => '2026-01-06', 'shift' => 'Libur', 'masuk' => '07:00', 'keluar' => '19:00'],
                ['tanggal' => '2026-01-07', 'shift' => 'SHSECURITY', 'masuk' => '07:00', 'keluar' => '19:00'], // tidak ada di jadwal
            ],
            self::JABATAN_SHIFT,
            $periode,
            self::KARYAWAN_SHIFT,
            'STAFF'
        );
        $this->assertSame(['2026-01-03'], $masuk);
    }

    public function testDifferentJabatanInSameDivisionHaveDifferentPatternsAndSupervisorPeriod(): void
    {
        $periode = '2026-01';
        $divisiTeknis = 9901;

        $this->createAturan(self::JABATAN_MON_SAT, PengaturanHariKerjaAbsensi::POLA_SENIN_SABTU, '2026-01-01', null, true, $divisiTeknis);
        $this->createAturan(self::JABATAN_SHIFT, PengaturanHariKerjaAbsensi::POLA_SHIFT, '2026-01-01', null, true, $divisiTeknis);
        // JABATAN_UNSET di divisi yang sama belum diatur → Senin–Jumat

        // Shift karyawan STAFF (1–31 Jan) dan SUPERVISOR (16 Jan – 15 Feb)
        $this->createShift(self::KARYAWAN_SHIFT, '2026-01-20', 'SHMALAM');
        $this->createShift(self::KARYAWAN_SHIFT, '2026-02-05', 'SHMALAM'); // masuk periode SUPERVISOR 2026-01
        $this->createShift(self::KARYAWAN_SHIFT, '2026-02-06', 'off');
        $this->createShift(self::KARYAWAN_MON_SAT, '2026-01-03', 'off');

        $employees = collect([
            (object) ['id' => self::KARYAWAN_MON_SAT, 'id_jabatan' => self::JABATAN_MON_SAT, 'id_department' => $divisiTeknis, 'grade' => 'STAFF'],
            (object) ['id' => self::KARYAWAN_SHIFT, 'id_jabatan' => self::JABATAN_SHIFT, 'id_department' => $divisiTeknis, 'grade' => 'SUPERVISOR'],
            (object) ['id' => self::KARYAWAN_UNSET, 'id_jabatan' => self::JABATAN_UNSET, 'id_department' => $divisiTeknis, 'grade' => 'STAFF'],
        ]);

        $mapped = PayrollWorkingDaysService::mapExpectedWorkDateIndexes($employees, $periode);

        // Sampler (Senin–Sabtu, STAFF): 2026-01-10 (Sabtu) wajib masuk, 2026-01-03 (off) tidak wajib
        $this->assertArrayHasKey('2026-01-10', $mapped[self::KARYAWAN_MON_SAT]);
        $this->assertArrayNotHasKey('2026-01-03', $mapped[self::KARYAWAN_MON_SAT]);

        // Analyst (Shift, SUPERVISOR 16 Jan–15 Feb): hanya 20 Jan & 5 Feb, 6 Feb (off) tidak dihitung
        $this->assertSame(['2026-01-20', '2026-02-05'], array_keys($mapped[self::KARYAWAN_SHIFT]));

        // TC (belum diatur, STAFF): Sabtu tidak wajib masuk
        $this->assertArrayNotHasKey('2026-01-10', $mapped[self::KARYAWAN_UNSET]);
    }

    public function testSubmittedPayrollUsesStoredHariKerjaAndTidakHadir(): void
    {
        $hari = PayrollWorkingDaysService::sqlPreviewOrStoredHariKerja('2026-11');
        $tidak = PayrollWorkingDaysService::sqlPreviewOrStoredTidakHadir('2026-11');

        $this->assertStringContainsString('CASE WHEN payroll.id IS NULL THEN', $hari);
        $this->assertStringContainsString('ELSE IFNULL(payroll.hari_kerja, 0) END', $hari);
        $this->assertStringContainsString('CASE WHEN payroll.id IS NULL THEN', $tidak);
        $this->assertStringContainsString('ELSE IFNULL(payroll.tidak_hadir, 0) END', $tidak);
    }
}
