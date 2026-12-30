<?php

namespace Tests\Unit;

use App\Services\Hr\AbsensiPeriodeService;
use App\Services\Payroll\PayrollHeaderGeneratorService;
use Carbon\Carbon;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\TestCase;

class PayrollHeaderGeneratorServiceTest extends TestCase
{
    private SQLiteConnection $db;
    private PayrollHeaderGeneratorService $service;

    protected function setUp(): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('Enable pdo_sqlite to run isolated payroll tests.');
        }
        $this->db = new SQLiteConnection(new PDO('sqlite::memory:'));
        $this->db->statement('CREATE TABLE master_karyawan (
            id INTEGER PRIMARY KEY, grade TEXT, status_karyawan TEXT, is_active INTEGER,
            tgl_mulai_kerja TEXT, effective_date TEXT)');
        $this->db->statement('CREATE TABLE master_sallary (
            id INTEGER PRIMARY KEY, id_karyawan INTEGER, previous_id INTEGER, bulan_efektif TEXT,
            jadwal_penggajian INTEGER, is_active INTEGER, deleted_at TEXT)');
        $this->db->statement('CREATE TABLE payroll_header (
            id INTEGER PRIMARY KEY, no_document TEXT UNIQUE, status_karyawan TEXT, periode_payroll TEXT,
            created_by TEXT, created_at TEXT, keterangan TEXT, is_active INTEGER DEFAULT 1,
            jadwal_penggajian INTEGER, is_exit INTEGER DEFAULT 0)');
        $this->service = new PayrollHeaderGeneratorService($this->db);
        Carbon::setTestNow(Carbon::parse('2027-01-01 00:05:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    private function employee(?int $offset, string $status = 'Permanent', ?string $exit = null,
        string $grade = 'STAFF', string $start = '2020-01-01'): int
    {
        $id = $this->db->table('master_karyawan')->insertGetId([
            'grade' => $grade, 'status_karyawan' => $status, 'tgl_mulai_kerja' => $start,
            'is_active' => $exit === null, 'effective_date' => $exit,
        ]);
        if ($offset !== null) {
            $this->db->table('master_sallary')->insert([
                'id_karyawan' => $id, 'bulan_efektif' => '2020-01', 'jadwal_penggajian' => $offset, 'is_active' => 1,
            ]);
        }
        return $id;
    }

    public function testDryRunGroupingRerunAndNewGroup(): void
    {
        $this->assertSame('2026-12', AbsensiPeriodeService::resolveTargetBulanYmStaff());
        foreach ([2, 2, 4, 0] as $offset) {
            $this->employee($offset);
        }
        $this->employee(null);
        $this->employee(3, 'Special', null, 'STAFF', '2027-01-01');
        $this->employee(10, 'Training');
        $preview = $this->service->generate('2026-12', true);
        $this->assertSame(4, $preview['created']);
        $this->assertSame(1, array_sum($preview['warnings']));
        $this->assertSame(0, $this->db->table('payroll_header')->count());
        $this->assertSame(4, $this->service->generate('2026-12')['created']);
        $this->assertSame(0, $this->service->generate('2026-12')['created']);
        $this->employee(5);
        $this->assertSame(1, $this->service->generate('2026-12')['created']);
        $this->assertSame([0, 2, 4, 5, 10], $this->db->table('payroll_header')
            ->orderBy('jadwal_penggajian')->pluck('jadwal_penggajian')
            ->map(static fn ($value) => (int) $value)->all());
    }

    public function testMonthlyRunsOnlyCreateHeadersForTheirOwnGrade(): void
    {
        $this->employee(2);
        $this->employee(null, 'Permanent', null, 'SUPERVISOR');
        $this->employee(null, 'Permanent', '2027-01-15', 'SPV');

        $staff = $this->service->generate('2026-12', false, 'STAFF');
        $this->assertSame(['STAFF - Permanent H+2'], array_column($staff['groups'], 'label'));
        $spv = $this->service->generate('2026-12', false, 'SPV');
        $this->assertSame(['SPV - Regular', 'SPV - Exit'], array_column($spv['groups'], 'label'));
        $this->assertSame(2, $this->service->generate('2026-12', false, 'SUPERVISOR')['skipped']);
        $this->assertSame(3, $this->db->table('payroll_header')->count());
    }

    public function testInvalidGradeDoesNotFallBackToAllEmployees(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->generate('2026-12', false, 'INVALID');
    }

    public function testExitAndSupervisorCutoff(): void
    {
        $this->employee(null, 'Permanent', '2026-12-31');
        $this->employee(null, 'Training', '2026-11-30');
        $this->employee(null, 'Contract', '2026-12-20');
        $this->employee(null, 'Permanent', '2026-12-15', 'SUPERVISOR');
        $this->employee(null, 'Permanent', '2027-01-15', 'SUPERVISOR');
        $this->employee(null, 'Permanent', '2027-01-16', 'SPV');
        $result = $this->service->generate('2026-12');
        $this->assertSame(1, array_sum($result['warnings']));
        $this->assertSame(['STAFF - Permanent Exit', 'SPV - Regular', 'SPV - Exit'],
            array_column($result['groups'], 'label'));
        $this->assertSame([1, 1, 1], array_column($result['groups'], 'count'));
        $this->assertSame(3, $this->service->generate('2026-12')['skipped']);
    }

    public function testManualOverlapAndSharedNumbering(): void
    {
        $this->employee(2);
        $this->employee(6, 'Contract');
        $this->service->createManual('2026-12', 'Permanent', 'Manual', 'HRD');
        $result = $this->service->generate('2026-12');
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(1, array_sum($result['warnings']));
        $this->assertSame(['ISL/PRL/27-I/001', 'ISL/PRL/27-I/002'],
            $this->db->table('payroll_header')->orderBy('id')->pluck('no_document')->all());
        $this->assertSame('Manual', $this->db->table('payroll_header')->where('id', 1)->value('keterangan'));
    }

    public function testFutureSalaryUsesPreviousVersionAndLeapDayIsIncluded(): void
    {
        $id = $this->employee(2);
        $this->db->table('master_sallary')->update(['is_active' => 0]);
        $this->db->table('master_sallary')->insert([
            'id_karyawan' => $id, 'previous_id' => 1, 'bulan_efektif' => '2024-03',
            'jadwal_penggajian' => 4, 'is_active' => 1,
        ]);
        $this->employee(null, 'Special', '2024-02-29');
        $this->assertSame(['STAFF - Permanent H+2', 'STAFF - Special Exit'],
            array_column($this->service->generate('2024-02')['groups'], 'label'));
        $this->assertSame(['STAFF - Permanent H+4'],
            array_column($this->service->generate('2024-03')['groups'], 'label'));
    }

    public function testRejectInvalidPeriod(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service->generate('2026-13');
    }

    public function testPreviewBeforeMigrationAndBlockWrites(): void
    {
        $this->db->statement('DROP TABLE payroll_header');
        $this->db->statement('CREATE TABLE payroll_header (
            status_karyawan TEXT, periode_payroll TEXT, is_active INTEGER)');
        $this->employee(2);
        $result = $this->service->generate('2026-12', true);
        $this->assertSame(1, $result['created']);
        $this->assertNotEmpty($result['warnings']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('migration');
        $this->service->generate('2026-12');
    }

    public function testEmptyGroupsAndInactiveHeaders(): void
    {
        $this->assertSame(0, $this->service->generate('2026-12')['created']);
        $this->employee(2);
        $this->service->generate('2026-12');
        $this->db->table('payroll_header')->update(['is_active' => 0]);
        $this->assertSame(1, $this->service->generate('2026-12')['created']);
        $this->assertSame(1, $this->db->table('payroll_header')->where('is_active', 1)->count());
    }
}
