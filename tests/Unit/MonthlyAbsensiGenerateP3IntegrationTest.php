<?php

namespace Tests\Unit;

use App\Models\MasterKaryawan;
use App\Models\PengaturanHariKerjaAbsensi;
use App\Models\RekapMasukKerja;
use App\Services\Hr\MonthlyAbsensiGenerateOrchestrator;
use App\Services\Payroll\PayrollWorkingDaysService;
use Illuminate\Support\Facades\DB;

class MonthlyAbsensiGenerateP3IntegrationTest extends \TestCase
{
    private const JABATAN_SHIFT = 990301;
    private const JABATAN_MON_SAT = 990302;
    private const JABATAN_UNSET = 990303;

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

    private function createKaryawan(int $idJabatan, string $grade = 'STAFF'): int
    {
        $template = MasterKaryawan::query()->first();
        $this->assertNotNull($template, 'Minimal 1 data master_karyawan diperlukan untuk test integrasi.');

        $row = $template->getAttributes();
        unset($row['id']);
        $unique = $idJabatan . '_' . mt_rand(100000, 999999);
        $row['nik_karyawan'] = 'TST' . mt_rand(100000, 999999);
        $row['email'] = 'test-p3-' . $unique . '@example.test';
        $row['kode_qr'] = 'tstqr' . $unique;
        $row['nama_lengkap'] = 'Test P3 ' . $idJabatan;
        $row['id_jabatan'] = $idJabatan;
        $row['id_department'] = 99; // bukan ID divisi Analyst lama (20)
        $row['grade'] = $grade;
        $row['is_active'] = 1;

        return (int) DB::table('master_karyawan')->insertGetId($row);
    }

    private function createAturan(int $idJabatan, string $pola, string $mulai, ?string $sampai = null): void
    {
        PengaturanHariKerjaAbsensi::create([
            'id_divisi' => 99,
            'id_jabatan' => $idJabatan,
            'pola_hari_kerja' => $pola,
            'berlaku_mulai' => $mulai,
            'berlaku_sampai' => $sampai,
            'is_active' => 1,
            'created_by' => 'phpunit',
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        PayrollWorkingDaysService::clearPolaCache();
    }

    public function testPersistGenerateShiftJabatanWorksWithoutCalendarAndFollowsShiftSchedule(): void
    {
        // Tahun 2099 tidak punya RekapLiburKalender, namun jabatan berpola Shift harus tetap bisa di-generate
        $periode = '2099-01';
        $karyawanId = $this->createKaryawan(self::JABATAN_SHIFT, 'STAFF');
        $this->createAturan(self::JABATAN_SHIFT, PengaturanHariKerjaAbsensi::POLA_SHIFT, '2099-01-01', null);

        DB::table('shift_karyawan')->insert([
            ['karyawan_id' => $karyawanId, 'tanggal' => '2099-01-03', 'shift' => 'SHSECURITY'],
            ['karyawan_id' => $karyawanId, 'tanggal' => '2099-01-04', 'shift' => 'SHSECURITY'],
            ['karyawan_id' => $karyawanId, 'tanggal' => '2099-01-05', 'shift' => 'OFF'],
            ['karyawan_id' => $karyawanId, 'tanggal' => '2099-01-06', 'shift' => 'Libur'],
        ]);

        $rekapRows = [
            ['tanggal' => '2099-01-03', 'shift' => 'SHSECURITY', 'masuk' => '07:00', 'keluar' => '19:00'],
            ['tanggal' => '2099-01-05', 'shift' => 'OFF', 'masuk' => '07:00', 'keluar' => '19:00'],
            ['tanggal' => '2099-01-06', 'shift' => 'Libur', 'masuk' => '07:00', 'keluar' => '19:00'],
        ];

        $orchestrator = new MonthlyAbsensiGenerateOrchestrator();
        $orchestrator->persistGenerate($karyawanId, $periode, null, $rekapRows, null);

        $rekap = RekapMasukKerja::where('karyawan_id', $karyawanId)
            ->where('bulan', $periode)
            ->where('is_active', true)
            ->first();

        $this->assertNotNull($rekap);
        $this->assertSame(2, (int) $rekap->hari_kerja);
        $this->assertSame(['2099-01-03'], json_decode($rekap->tanggal, true));

        $preview = $orchestrator->previewRekapMetrics($karyawanId, $periode, $rekapRows);
        $this->assertSame(PengaturanHariKerjaAbsensi::POLA_SHIFT, $preview['pola_hari_kerja']);
        $this->assertSame('Berdasarkan Shift', $preview['pola_hari_kerja_label']);
        $this->assertSame(2, $preview['hari_kerja']);
        $this->assertSame(1, $preview['masuk_kerja']);
        $this->assertSame(1, $preview['tidak_hadir']);
    }

    public function testPersistGenerateMonSatAndDefaultMonFriUseHrdRules(): void
    {
        $periode = '2026-01';
        $karyawanMonSat = $this->createKaryawan(self::JABATAN_MON_SAT, 'STAFF');
        $karyawanUnset = $this->createKaryawan(self::JABATAN_UNSET, 'STAFF');

        $this->createAturan(self::JABATAN_MON_SAT, PengaturanHariKerjaAbsensi::POLA_SENIN_SABTU, '2026-01-01', null);

        // Sabtu 2026-01-03 masuk, Sabtu 2026-01-10 OFF
        $rows = [
            ['tanggal' => '2026-01-03', 'shift' => 'SHOB', 'masuk' => '08:00', 'keluar' => '16:00'],
            ['tanggal' => '2026-01-10', 'shift' => 'OFF', 'masuk' => '08:00', 'keluar' => '16:00'],
        ];

        $orchestrator = new MonthlyAbsensiGenerateOrchestrator();
        $orchestrator->persistGenerate($karyawanMonSat, $periode, null, $rows, null);
        $orchestrator->persistGenerate($karyawanUnset, $periode, null, $rows, null);

        $rekapMonSat = RekapMasukKerja::where('karyawan_id', $karyawanMonSat)->where('bulan', $periode)->where('is_active', true)->first();
        $rekapUnset = RekapMasukKerja::where('karyawan_id', $karyawanUnset)->where('bulan', $periode)->where('is_active', true)->first();

        // Senin–Sabtu: Sabtu 2026-01-03 dihitung masuk, Sabtu 2026-01-10 OFF tidak
        $this->assertSame(['2026-01-03'], json_decode($rekapMonSat->tanggal, true));
        // Belum diatur → default Senin–Jumat: Sabtu tidak dihitung meski shift = SHOB
        $this->assertSame([], json_decode($rekapUnset->tanggal, true));

        $previewMonSat = $orchestrator->previewRekapMetrics($karyawanMonSat, $periode, $rows);
        $previewUnset = $orchestrator->previewRekapMetrics($karyawanUnset, $periode, $rows);
        $this->assertSame('Senin–Sabtu', $previewMonSat['pola_hari_kerja_label']);
        $this->assertSame('Senin–Jumat', $previewUnset['pola_hari_kerja_label']);
        $this->assertGreaterThan($previewUnset['hari_kerja'], $previewMonSat['hari_kerja']);
    }

    public function testPersistGenerateThrowsIfCalendarMissingForNonShiftJabatan(): void
    {
        $periode = '2099-01';
        $karyawanId = $this->createKaryawan(self::JABATAN_UNSET, 'STAFF');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Kalender hari kerja belum di set untuk tahun 2099.');

        (new MonthlyAbsensiGenerateOrchestrator())->persistGenerate($karyawanId, $periode, null, [], null);
    }
}
