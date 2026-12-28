<?php

namespace Tests\Unit;

use App\Http\Controllers\api\AbsensiController;
use App\Models\MasterShiftKaryawan;
use App\Services\Hr\MonthlyAbsensiDataBuilder;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class AbsensiDailyTest extends TestCase
{
    private $db;
    private $controller;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('Enable pdo_sqlite to run the attendance integration tests.');
        }
        $app = new class extends Container {
            public function basePath($path = '')
            {
                return sys_get_temp_dir() . '/attendance-' . getmypid();
            }
        };
        Container::setInstance($app);
        $app->instance('config', new Repository(['greatday' => ['apps_connection' => 'default']]));
        $capsule = new Manager($app);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        Facade::setFacadeApplication($app);
        class_alias(\Illuminate\Support\Facades\DB::class, 'DB');
        $this->db = $capsule->getConnection();
        $this->controller = new class extends AbsensiController {
            public function __construct()
            {
                $this->privilageCabang = [1];
            }
        };
        MasterShiftKaryawan::seedCacheForTesting([
            'SHREGULAR' => ['time_in' => '08:00', 'time_out' => '17:00'],
            'SHSECURITY2' => ['time_in' => '20:00', 'time_out' => '08:00'],
        ]);
        $this->db->unprepared("
            CREATE TABLE master_karyawan(id INTEGER PRIMARY KEY, nik_karyawan TEXT, nama_lengkap TEXT, is_active INTEGER, id_department INTEGER, id_cabang INTEGER);
            CREATE TABLE master_divisi(id INTEGER PRIMARY KEY, kode_divisi TEXT, nama_divisi TEXT, is_active INTEGER);
            CREATE TABLE shift_karyawan(karyawan_id INTEGER, tanggal TEXT, shift TEXT, time_in TEXT, time_out TEXT);
            CREATE TABLE absensi(karyawan_id INTEGER, tanggal TEXT, jam TEXT, status TEXT, kode_mesin TEXT, kode_kartu TEXT, id INTEGER PRIMARY KEY);
            CREATE TABLE absensi_mobile(karyawan_id INTEGER, tanggal TEXT, jam TEXT, latitude TEXT, longitude TEXT, selfie TEXT);
            CREATE TABLE rekap_libur_kalender(tahun INTEGER, is_active INTEGER, tanggal TEXT);
            CREATE TABLE permission_requests(employee_id INTEGER, is_active INTEGER, status TEXT);
            CREATE TABLE leave_requests(employee_id INTEGER, is_active INTEGER, status TEXT, type TEXT, start_date TEXT, end_date TEXT);
            INSERT INTO master_divisi VALUES (1,'AA','Alpha',1),(2,'BB','Beta',1);
            INSERT INTO master_karyawan VALUES (1,'A1','Ana',1,1,1),(2,'B2','Budi',0,1,1),(3,'C3','Cici',1,2,1),(4,'D4','Dedi',1,2,2),(5,'E5','Endah',1,2,1);
            INSERT INTO shift_karyawan VALUES (3,'2026-12-17','SHREGULAR','08:00','17:00'),(5,'2026-12-17','OFF',null,null);
            INSERT INTO absensi(karyawan_id,tanggal,jam) VALUES (1,'2026-12-17','07:55:00'),(1,'2026-12-17','17:05:00'),(2,'2026-12-17','08:07:00'),(3,'2026-12-17','08:00:00'),(3,'2026-12-17','12:01:00');
            INSERT INTO absensi_mobile VALUES (1,'2026-12-17','07:55:00','-6','106','a.jpg');
            INSERT INTO leave_requests VALUES (2,1,'Approved HRD','Annual Leave','2026-12-17','2026-12-17');
            ALTER TABLE master_karyawan ADD COLUMN grade TEXT;
        ");
        $this->db->enableQueryLog();
    }

    private function daily(string $status = 'all'): array
    {
        return $this->controller->generateAbsen(new Request([
            'mode' => 'daily', 'tanggal' => '2026-12-17', 'employee_status' => $status,
        ]))->getData(true)['data'];
    }

    private function assertBatchReads(): void
    {
        $queries = array_column($this->db->getQueryLog(), 'query');
        foreach (['shift_karyawan', 'absensi'] as $table) {
            $reads = array_filter($queries, fn ($sql) => strpos($sql, 'from "' . $table . '"') !== false);
            $this->assertCount(1, $reads, "Expected one read of $table");
        }
    }

    private function monthly(int $id): array
    {
        $rows = $this->controller->generateAbsen(new Request([
            'mode' => 'monthly', 'bulan' => '2026-12', 'id' => $id,
        ]))->getData(true)['data'];
        return array_column($rows, null, 'tanggal');
    }

    public function testMonthlyMatchesMobilePunchesIncludingNextMonthWithOneRead(): void
    {
        $this->db->unprepared("
            INSERT INTO shift_karyawan VALUES (1,'2026-12-31','SHSECURITY2','20:00','08:00');
            INSERT INTO absensi(karyawan_id,tanggal,jam) VALUES
                (1,'2026-12-31','20:05:44'),(1,'2027-01-01','08:10:20');
            INSERT INTO absensi_mobile VALUES
                (2,'2026-12-17','17:05:00','-5','105','other.jpg'),
                (1,'2026-12-31','20:05:00','-4','104','earlier.jpg'),
                (1,'2026-12-31','20:05:44','-7','107','night.jpg'),
                (1,'2027-01-01','08:10:20','-8','108','end.jpg');
        ");
        $days = $this->monthly(1);
        $regular = $days['2026-12-17'];
        $this->assertSame('07:55', $regular['masuk']);
        $this->assertSame('-6', $regular['masuk_latitude']);
        $this->assertSame('106', $regular['masuk_longitude']);
        $this->assertSame('a.jpg', $regular['masuk_selfie']);
        $this->assertNull($regular['keluar_latitude']);
        $this->assertNull($days['2026-12-18']['masuk_latitude']);
        $night = $days['2026-12-31'];
        $this->assertSame('20:05', $night['masuk']);
        $this->assertSame('night.jpg', $night['masuk_selfie']);
        $this->assertSame('2027-01-01', $night['tgl_keluar']);
        $this->assertSame('-8', $night['keluar_latitude']);
        $this->assertSame('108', $night['keluar_longitude']);
        $this->assertSame('end.jpg', $night['keluar_selfie']);
        $queries = array_column($this->db->getQueryLog(), 'query');
        $this->assertCount(1, array_filter($queries, fn ($sql) => strpos($sql, 'from "absensi_mobile"') !== false));
        $this->assertBatchReads();
    }

    public function testDailyBatchesPunchesAndShiftsWithoutChangingAttendance(): void
    {
        $rows = $this->daily();
        $this->assertSame(['A1 - Ana', 'B2 - Budi', 'C3 - Cici', 'E5 - Endah'], array_column($rows, 'nama'));
        $this->assertSame(['+5m', '-7m', '-0m', ''], array_column($rows, 'selisih'));
        $this->assertSame(['9h 10m', '0h 0m', '4h 1m', ''], array_column($rows, 'jam_kerja'));
        $this->assertSame('a.jpg', $rows[0]['masuk_selfie']);
        $this->assertSame('-6', $rows[0]['masuk_latitude']);
        $this->assertFalse($rows[1]['is_active']);
        $this->assertStringContainsString('Cuti', $rows[1]['keterangan']);
        $this->assertSame('OFF', $rows[3]['shift']);
        $this->assertBatchReads();
        $this->assertSame([$rows[1]], $this->daily('inactive'));
    }

    public function testOvernightAnd24HourShiftsMatchStandaloneComparison(): void
    {
        $this->db->unprepared("
            INSERT INTO shift_karyawan VALUES (1,'2026-12-17','SHSECURITY2','20:00','08:00'),(2,'2026-12-17','24JAM','08:00','08:00');
            INSERT INTO absensi(karyawan_id,tanggal,jam) VALUES (1,'2026-12-17','20:05:00'), (1,'2026-12-18','08:10:00'),
                (2,'2026-12-17','16:00:00'),(2,'2026-12-18','08:00:00');
            INSERT INTO absensi_mobile VALUES (1,'2026-12-18','08:10:00','-7','107','end.jpg');
        ");
        $rows = $this->daily();
        $this->assertBatchReads();
        $this->assertSame('20:05:00', $rows[0]['masuk']);
        $this->assertSame('08:10:00', $rows[0]['keluar']);
        $this->assertSame('end.jpg', $rows[0]['keluar_selfie']);
        $this->assertSame('08:07:00', $rows[1]['masuk']);
        $this->assertSame('08:00:00', $rows[1]['keluar']);
        // Preserve the legacy Daily clock difference even when the exit punch is on H+1.
        $this->assertSame('11h 55m', $rows[0]['jam_kerja']);
        $this->assertSame('0h 7m', $rows[1]['jam_kerja']);
        $this->assertSame('-5m', $rows[0]['selisih']);
        $this->assertSame('-7m', $rows[1]['selisih']);
        foreach ([[1, 'SHSECURITY2', '20:00', 'A1', 'Ana'], [2, '24JAM', '08:00', 'B2', 'Budi']] as [$id, $shift, $in, $nik, $name]) {
            $actual = $this->controller->compareshift($id, '2026-12-17', $shift, $in, '08:00', $nik, $name);
            $this->assertSame(array_slice($rows[$id - 1], 0, 8), $actual);
        }
    }

    /**
     * @dataProvider exportModes
     */
    public function testDailyWorkbookKeepsOriginalCellsAndBatchesAcrossSheets(string $mode): void
    {
        require_once dirname(__DIR__, 2) . '/vendor/yajra/laravel-datatables-oracle/src/lumen.php';
        $response = $this->controller->exportAbsenDaily(new Request([
            'tanggal' => '2026-12-17', 'export' => $mode, 'idDivisi' => 1, 'employee_status' => 'all',
        ]));
        $file = public_path() . '/absensi/' . $response->getData(true)['data'];
        try {
            $book = \PhpOffice\PhpSpreadsheet\IOFactory::load($file);
            $this->assertSame($mode === 'single' ? ['Alpha'] : ['Alpha', 'Beta'], $book->getSheetNames());
            $sheet = $book->getSheet(0);
            $this->assertSame('A1', $sheet->getCell('B3')->getValue());
            $this->assertSame('Budi', $sheet->getCell('C4')->getValue());
            $this->assertSame($mode === 'single' ? '5' : '+5m', (string) $sheet->getCell('H3')->getValue());
            $this->assertSame('9h 10m', $sheet->getCell('I3')->getValue());
            $this->assertSame('', (string) $sheet->getCell('I4')->getValue());
            if ($mode === 'all') {
                $this->assertSame('Cici', $book->getSheet(1)->getCell('C3')->getValue());
                $this->assertSame('OFF', $book->getSheet(1)->getCell('J4')->getValue());
            }
            $this->assertBatchReads();
        } finally {
            unlink($file);
            rmdir(dirname($file));
            rmdir(public_path());
        }
    }

    public function exportModes(): array
    {
        return [['single'], ['all']];
    }

    public function testLargeDailyRetainsOrderAndBoundsQueryGrowth(): void
    {
        $this->db->unprepared("
            WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM seq WHERE i < 1000)
            INSERT INTO master_karyawan SELECT 5+i, 'ID'||i, printf('Staff%04d',i),1,1,1,NULL FROM seq;
            INSERT INTO absensi(karyawan_id,tanggal,jam) VALUES (1005,'2026-12-17','14:00:00');
        ");
        $this->db->flushQueryLog();
        $rows = $this->daily();
        $this->assertCount(1004, $rows);
        $this->assertSame('ID1000 - Staff1000', $rows[1003]['nama']);
        $this->assertSame('14:00:00', $rows[1003]['masuk']);
        $this->assertSame('0h 0m', $rows[1003]['jam_kerja']);
        $this->assertLessThanOrEqual(24, count($this->db->getQueryLog()));
    }

    public function testStandaloneShiftUsesMasterIdentityForPunches(): void
    {
        $args = [3, '2026-12-17', 'SHREGULAR', '08:00', '17:00', 'old', 'old'];
        $this->assertSame('C3 - Cici', $this->controller->compareshift(...$args)['nama']);
    }

    public function testHolidayKeepsLabelAndActualPunchesForScheduledAndUnscheduledEmployees(): void
    {
        $this->db->table('rekap_libur_kalender')->insert([
            'tahun' => 2026, 'is_active' => 1, 'tanggal' => '[["2026-12-16"]]',
        ]);
        $rows = $this->daily();
        $this->assertBatchReads();
        $this->assertSame(['Libur', 'Libur', 'Libur', 'Libur'], array_column($rows, 'shift'));
        $this->assertSame(['07:55:00', '08:07:00', '08:00:00', ''], array_column($rows, 'masuk'));
        $this->assertSame(['17:05:00', '', '12:01:00', ''], array_column($rows, 'keluar'));
        $this->assertSame(['9h 10m', '', '4h 1m', ''], array_column($rows, 'jam_kerja'));
        $this->assertSame(['', '', '', ''], array_column($rows, 'selisih'));
        $this->assertSame('a.jpg', $rows[0]['masuk_selfie']);
        $this->assertStringContainsString('Cuti', $rows[1]['keterangan']);
        $monthly = $this->monthly(3)['2026-12-17'];
        $this->assertSame(['Libur', '08:00', '12:01'], [$monthly['shift'], $monthly['masuk'], $monthly['keluar']]);
        $bulk = array_column($this->controller->getMonthlyAttendanceBulk([3], '2026-12'), null, 'tanggal');
        $this->assertSame('', $bulk['2026-12-17']['masuk']);
    }

    public function testOffDayShowsPunchesOnlyInHrdReports(): void
    {
        $this->db->unprepared("
            INSERT INTO shift_karyawan VALUES (5,'2026-12-18','Libur',NULL,NULL),(5,'2026-12-19','OFF',NULL,NULL),
                (5,'2026-12-20','OFF',NULL,NULL);
            INSERT INTO absensi(karyawan_id,tanggal,jam,status) VALUES
                (5,'2026-12-17','18:19:08','Keluar'),(5,'2026-12-17','06:05:58','Masuk'),
                (5,'2026-12-17','06:06:04','Masuk'),(5,'2026-12-18','16:15:00','Keluar'),
                (5,'2026-12-19','07:30:00','Masuk'),(5,'2026-12-19','11:05:00','Keluar'),
                (5,'2026-12-20','14:35:00','Masuk'),(5,'2026-12-20','14:35:02','Masuk');
            INSERT INTO absensi_mobile VALUES (5,'2026-12-17','18:19:08','-6','106','off.jpg');
        ");
        $row = $this->daily()[3];
        $this->assertSame(['OFF', '06:05:58', '18:19:08'], [$row['shift'], $row['masuk'], $row['keluar']]);
        $this->assertSame('off.jpg', $row['keluar_selfie']);
        $monthly = $this->monthly(5);
        $off = $monthly['2026-12-17'];
        $this->assertSame(['OFF', '06:05', '18:19', 'off.jpg'], [$off['shift'], $off['masuk'], $off['keluar'], $off['keluar_selfie']]);
        $this->assertTrue($off['is_rest_day']);
        $this->assertSame('', $off['selisih']);
        $this->assertSame('', $monthly['2026-12-18']['masuk']);
        $this->assertSame('16:15', $monthly['2026-12-18']['keluar']);
        $this->assertSame('11:05', $monthly['2026-12-19']['keluar']);
        $this->assertSame('14:35', $monthly['2026-12-20']['masuk']);
        $this->assertSame('', $monthly['2026-12-20']['keluar']);
        $payroll = array_column((new MonthlyAbsensiDataBuilder())->buildForKaryawan(5, '2026-12'), null, 'tanggal');
        $this->assertSame('', $payroll['2026-12-17']['masuk']);
    }

    public function testHolidayNightShiftUsesNextDayExitWithoutCountingItAsOffDayArrival(): void
    {
        $this->db->unprepared("
            INSERT INTO rekap_libur_kalender VALUES (2026,1,'[[\"2026-12-18\"]]');
            INSERT INTO shift_karyawan VALUES
                (1,'2026-12-17','SHSECURITY2','20:00','08:00'),(1,'2026-12-18','OFF',NULL,NULL),
                (5,'2026-12-16','SHSECURITY2','20:00','08:00');
            INSERT INTO absensi(karyawan_id,tanggal,jam) VALUES
                (1,'2026-12-17','19:32:49'), (1,'2026-12-17','19:33:05'), (1,'2026-12-18','08:07:01'),
                (5,'2026-12-16','20:00:00'), (5,'2026-12-17','08:01:54'), (5,'2026-12-17','08:02:01');
            INSERT INTO absensi_mobile VALUES (1,'2026-12-18','08:07:01','-7','107','night-exit.jpg');
        ");
        $rows = $this->daily();
        $this->assertSame(['19:32:49', '08:07:01', 'night-exit.jpg'], [$rows[0]['masuk'], $rows[0]['keluar'], $rows[0]['keluar_selfie']]);
        $this->assertSame('', $rows[3]['masuk']);
        $this->assertSame('', $rows[3]['keluar']);
        $days = $this->monthly(1);
        $this->assertSame('19:32', $days['2026-12-17']['masuk']);
        $this->assertSame('2026-12-18', $days['2026-12-17']['tgl_keluar']);
        $this->assertSame('night-exit.jpg', $days['2026-12-17']['keluar_selfie']);
        $this->assertSame('', $days['2026-12-18']['masuk']);
    }

    public function testFullDayHolidayShiftAcrossMonthBoundary(): void
    {
        $this->db->unprepared("
            INSERT INTO rekap_libur_kalender VALUES (2026,1,'[[\"2026-11-27\",\"2026-12-01\"]]');
            INSERT INTO shift_karyawan VALUES (5,'2026-11-30','24JAM','08:00','08:00'),(5,'2026-12-01','OFF',NULL,NULL);
            INSERT INTO absensi(karyawan_id,tanggal,jam) VALUES (5,'2026-11-30','08:00:00'),(5,'2026-12-01','08:00:00');
        ");
        $day = $this->controller->generateAbsen(new Request([
            'mode' => 'daily', 'tanggal' => '2026-11-30',
        ]))->getData(true)['data'][2];
        $this->assertSame(['08:00:00', '08:00:00'], [$day['masuk'], $day['keluar']]);
        $this->assertSame('24h 0m', $day['jam_kerja']);
        $this->assertSame('', $this->monthly(5)['2026-12-01']['masuk']);
    }

    public function testHolidayPunchesInDailyAndMonthlyExcel(): void
    {
        require_once dirname(__DIR__, 2) . '/vendor/yajra/laravel-datatables-oracle/src/lumen.php';
        $this->db->unprepared("INSERT INTO rekap_libur_kalender VALUES (2026,1,'[[\"2026-12-16\"]]')");
        foreach (['exportAbsenDaily' => 3, 'exportAbsenMonthly' => 19] as $method => $line) {
            $response = $this->controller->$method(new Request([
                'tanggal' => '2026-12-17', 'bulan' => '2026-12', 'export' => 'single', 'idDivisi' => 1, 'id_karyawan' => 1,
            ]));
            $this->assertSame(200, $response->getStatusCode());
            $file = public_path() . '/absensi/' . $response->getData(true)['data'];
            try {
                $sheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file)->getSheet(0);
                $this->assertSame('07:55:00', $sheet->getCell('F' . $line)->getValue());
                $this->assertSame('17:05:00', $sheet->getCell('G' . $line)->getValue());
                $this->assertSame('Libur', $sheet->getCell('J' . $line)->getValue());
            } finally {
                unlink($file);
                rmdir(dirname($file));
                rmdir(public_path());
            }
        }
    }

    public function testEmptyScheduleWithoutPunchReturnsBlankShift(): void
    {
        $this->db->unprepared("INSERT INTO master_karyawan VALUES (6,'F6','Fani',1,1,1,NULL);
            INSERT INTO shift_karyawan VALUES (6,'2026-12-17',NULL,NULL,NULL)");
        $shift = $this->daily()[4]['shift'];
        $this->assertSame('', $shift);
    }
}
