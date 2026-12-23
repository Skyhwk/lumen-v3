<?php

namespace Tests\Unit;

use App\Http\Controllers\api\PengaturanHariKerjaAbsensiController;
use App\Services\Hr\MonthlyAbsensiGenerateOrchestrator;
use App\Services\Payroll\MaternityLeavePayrollService;
use App\Services\Payroll\PayrollWorkingDaysService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Lumen\Application;
use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class AttendanceRuleIntegrationTest extends TestCase
{
    private $controller;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('Enable pdo_sqlite for PHPUnit child processes.');
        }
        $app = new Application(dirname(__DIR__, 2));
        $app->withFacades();
        $app->configure('database');
        config(['database.default' => 'attendance_test', 'database.connections.attendance_test' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);
        $app->withEloquent();
        \Illuminate\Database\Eloquent\Model::setConnectionResolver($app->make('db'));
        Carbon::setTestNow('2026-12-10');
        DB::statement('CREATE TABLE master_divisi (id INTEGER PRIMARY KEY, is_active INTEGER)');
        DB::statement('CREATE TABLE master_jabatan (id INTEGER PRIMARY KEY, id_divisi INTEGER, nama_jabatan TEXT, is_active INTEGER)');
        DB::statement('CREATE TABLE master_karyawan (id INTEGER PRIMARY KEY, id_jabatan INTEGER, id_department INTEGER, grade TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE rekap_masuk_kerja (id INTEGER PRIMARY KEY, karyawan_id INTEGER, tahun TEXT, bulan TEXT, tanggal TEXT, hari_kerja INTEGER, added_by INTEGER, added_at TEXT, rejected_by INTEGER, rejected_at TEXT, is_active INTEGER)');
        DB::statement('CREATE TABLE rekap_libur_kalender (tahun TEXT, tanggal TEXT, is_active INTEGER)');
        DB::statement('CREATE TABLE shift_karyawan (karyawan_id INTEGER, tanggal TEXT, shift TEXT)');
        DB::statement('CREATE TABLE history_perubahan_karyawan (id INTEGER PRIMARY KEY, id_karyawan INTEGER, id_jabatan_lama INTEGER, id_jabatan_baru INTEGER, created_at TEXT)');
        DB::statement('CREATE TABLE employee_adjustment_apply_logs (id INTEGER PRIMARY KEY, request_id INTEGER, field_name TEXT, is_success INTEGER, applied_at TEXT, old_value TEXT)');
        DB::statement('CREATE TABLE salary_adjustment_requests (id INTEGER PRIMARY KEY, employee_id INTEGER, tanggal_efektif TEXT)');
        DB::statement('CREATE TABLE payroll (id_karyawan INTEGER, periode_payroll TEXT, id_jabatan INTEGER, is_active INTEGER)');
        DB::statement('INSERT INTO master_divisi VALUES (1,1)');
        DB::statement("INSERT INTO master_jabatan VALUES (1,1,'Sampler',1),(2,1,'Analyst',1)");
        DB::statement("INSERT INTO master_karyawan VALUES (7,2,10,'STAFF','2026-12-01')");
        require_once dirname(__DIR__, 2) . '/database/migrations/2026_12_21_110000_create_pengaturan_hari_kerja_absensi_table.php';
        require_once dirname(__DIR__, 2) . '/database/migrations/2026_12_23_100000_add_attendance_period_snapshots.php';
        (new \CreatePengaturanHariKerjaAbsensiTable())->up();
        (new \AddAttendancePeriodSnapshots())->up();
        $this->controller = new PengaturanHariKerjaAbsensiController(new Request());
    }

    private function call(string $action, array $input, int $status): void
    {
        $response = $this->controller->$action(Request::create('/', 'POST', $input + [
            'id_divisi' => 1, 'id_jabatan' => [1], 'berlaku_mulai' => '2026-01', 'pola_hari_kerja' => 'senin_sabtu',
        ]));
        self::assertSame($status, $response->getStatusCode(), $response->getContent());
    }

    public function testCancellationRestoresOriginalOpenEndAfterMovingStart(): void
    {
        $this->call('store', [], 201);
        $this->call('changeRule', ['id' => 1, 'berlaku_mulai' => '2027-01', 'berlaku_sampai' => '2027-03'], 201);
        $this->call('store', ['id' => 2, 'berlaku_mulai' => '2027-02', 'berlaku_sampai' => '2027-03'], 200);
        $rules = DB::table('pengaturan_hari_kerja_absensi')->where('id', 1);
        self::assertSame('2027-01-01', substr($rules->value('berlaku_sampai'), 0, 10));
        $this->call('delete', ['id' => 2], 200);
        self::assertNull($rules->value('berlaku_sampai'));
    }

    public function testCancellationRestoresFiniteEndAndRejectsConflict(): void
    {
        $this->call('store', ['berlaku_sampai' => '2027-12'], 201);
        $this->call('changeRule', ['id' => 1, 'berlaku_mulai' => '2027-01', 'berlaku_sampai' => '2027-03'], 201);
        $this->call('store', ['berlaku_mulai' => '2027-04'], 201);
        $this->call('delete', ['id' => 2], 422);
        $this->call('delete', ['id' => 3], 200);
        $this->call('delete', ['id' => 2], 200);
        self::assertSame('2027-12-01', substr(DB::table('pengaturan_hari_kerja_absensi')->where('id', 1)->value('berlaku_sampai'), 0, 10));
    }

    public function testInvalidInputAndOverlappingBatchLeaveOtherJobsUntouched(): void
    {
        foreach (['2026-00', '2026-13', '2026-02-31'] as $month) {
            $this->call('store', ['berlaku_mulai' => $month], 422);
            $this->call('store', ['berlaku_sampai' => $month], 422);
        }
        $this->call('store', ['id_jabatan' => [1, '2abc']], 422);
        $this->call('store', [], 201);
        $this->call('store', ['id_jabatan' => [2, 1]], 422);
        self::assertSame(1, DB::table('pengaturan_hari_kerja_absensi')->count());
    }

    public function testMissingCalendarRejectedByBothPaths(): void
    {
        $service = new MonthlyAbsensiGenerateOrchestrator();
        foreach (['previewRekapMetrics', 'persistGenerate'] as $method) {
            try {
                $method === 'persistGenerate' ? $service->$method(7, '2026-12', null, [], null) : $service->$method(7, '2026-12', []);
                self::fail('Missing calendar accepted');
            } catch (\DomainException $error) {
                self::assertStringContainsString('Kalender hari kerja', $error->getMessage());
            }
        }
        self::assertSame(0, DB::table('rekap_masuk_kerja')->count());
    }

    public function testLegacyReplacementCannotEraseUnknownEnd(): void
    {
        $this->call('store', [], 201);
        $this->call('changeRule', ['id' => 1, 'berlaku_mulai' => '2027-01'], 201);
        $this->call('changeRule', ['id' => 1, 'berlaku_mulai' => '2027-01'], 422);
        DB::table('pengaturan_hari_kerja_absensi')->update(['periode_sebelumnya' => null]);
        $this->call('delete', ['id' => 2], 422);
        self::assertSame(2, DB::table('pengaturan_hari_kerja_absensi')->where('is_active', 1)->count());
    }

    public function testAmbiguousHistoricalJobPreservesPreviousRecap(): void
    {
        DB::statement("INSERT INTO rekap_masuk_kerja (karyawan_id,tahun,bulan,is_active) VALUES (7,'2026','2026-11',1)");
        $service = new MonthlyAbsensiGenerateOrchestrator();
        try {
            DB::transaction(fn () => $service->persistGenerate(7, '2026-11', null, [], 1));
            self::fail('Historical job cannot be established');
        } catch (\DomainException $error) {
            self::assertStringContainsString('Riwayat jabatan', $error->getMessage());
        }
        self::assertSame(1, (int) DB::table('rekap_masuk_kerja')->where('is_active', 1)->value('id'));
    }

    public function testSupervisorPreviewAndPersistBothRequireNextYearCalendar(): void
    {
        DB::table('master_karyawan')->update(['grade' => 'SUPERVISOR']);
        DB::statement("INSERT INTO rekap_libur_kalender VALUES ('2026','{}',1)");
        $service = new MonthlyAbsensiGenerateOrchestrator();
        foreach ([true, false] as $preview) {
            try {
                if ($preview) {
                    $service->previewRekapMetrics(7, '2026-12', []);
                } else {
                    $service->persistGenerate(7, '2026-12', null, [], 1);
                }
                self::fail('Missing calendar accepted');
            } catch (\DomainException $error) {
                self::assertStringContainsString('tahun 2027', $error->getMessage());
            }
        }
    }

    public function testLegacyRecapUsesJobBeforeMutationAndPersistsDates(): void
    {
        $this->call('store', [], 201);
        $this->call('store', ['id_jabatan' => [2], 'pola_hari_kerja' => 'shift'], 201);
        DB::statement("INSERT INTO history_perubahan_karyawan VALUES (1,7,1,2,'2026-12-01')");
        DB::statement("INSERT INTO rekap_libur_kalender VALUES ('2026','{}',1)");
        DB::statement("INSERT INTO rekap_masuk_kerja (karyawan_id,tahun,bulan,is_active) VALUES (7,'2026','2026-11',1)");
        $service = new MonthlyAbsensiGenerateOrchestrator();
        $rows = [['tanggal' => '2026-11-07', 'shift' => 'OFF']];
        $preview = $service->previewRekapMetrics(7, '2026-11', $rows);
        self::assertSame('senin_sabtu', $preview['pola_hari_kerja']);
        DB::transaction(fn () => $service->persistGenerate(7, '2026-11', null, $rows, 9));
        $active = DB::table('rekap_masuk_kerja')->where('is_active', 1);
        self::assertSame(1, $active->count());
        self::assertSame($preview['hari_kerja'], (int) $active->value('hari_kerja'));
        DB::table('history_perubahan_karyawan')->delete();
        self::assertSame($preview, $service->previewRekapMetrics(7, '2026-11', $rows));
        $dates = PayrollWorkingDaysService::mapExpectedWorkDateIndexes(collect([(object) ['id' => 7]]), '2026-11');
        self::assertArrayNotHasKey('2026-11-07', $dates[7]);
        self::assertArrayHasKey('2026-11-14', $dates[7]);
    }

    public function testEffectiveTransferDateAndShiftProration(): void
    {
        $this->call('store', ['pola_hari_kerja' => 'shift'], 201);
        DB::statement("INSERT INTO salary_adjustment_requests VALUES (1,7,'2026-12-01')");
        DB::table('employee_adjustment_apply_logs')->insert([
            'request_id' => 1, 'is_success' => 1, 'field_name' => 'id_jabatan',
            'applied_at' => '2026-11-28', 'old_value' => '{"id_jabatan":1}',
        ]);
        DB::statement("INSERT INTO shift_karyawan VALUES (7,'2026-11-01','NIGHT'),(7,'2026-11-02','OFF'),(7,'2026-11-03','DAY')");
        $service = new MonthlyAbsensiGenerateOrchestrator();
        $metrics = $service->previewRekapMetrics(7, '2026-11', []);
        self::assertSame(2, $metrics['hari_kerja']);
        $employee = (object) ['id' => 7, 'id_jabatan' => 1, 'grade' => 'STAFF'];
        $dates = PayrollWorkingDaysService::mapExpectedWorkDateIndexes(collect([$employee]), '2026-11');
        self::assertSame(1, MaternityLeavePayrollService::countWorkDaysBeforeReturn('2026-11', 1, 'STAFF', '2026-11-03', $dates[7]));
    }
}
