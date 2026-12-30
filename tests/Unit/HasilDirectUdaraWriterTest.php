<?php

namespace Tests\Unit;

use App\Models\HasilDirectUdara;
use App\Models\OrderDetail;
use App\Models\Parameter;
use App\Services\HasilDirectUdaraWriter;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class HasilDirectUdaraWriterTest extends TestCase
{
    private $previous;
    private $db;
    private $writer;
    private $order;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires pdo_sqlite.');
        }

        $this->previous = [Container::getInstance(), Facade::getFacadeApplication(), Model::getConnectionResolver()];
        $app = new Container();
        Container::setInstance($app);
        $app->instance('config', new Repository());
        $capsule = new Manager($app);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $this->db = $capsule->getConnection();
        $this->writer = new HasilDirectUdaraWriter();
        $this->db->unprepared("CREATE TABLE order_detail(id INTEGER PRIMARY KEY, no_sampel TEXT, is_active INTEGER);
            INSERT INTO order_detail VALUES (1,'A',1);");
        $this->order = OrderDetail::findOrFail(1);

        // Pakai kedua ekspresi generated dari migration agar pemetaan writer dan tabel diuji bersama.
        $migration = file_get_contents(__DIR__ . '/../../database/migrations/2026_12_29_090000_create_hasil_direct_udara_table.php');
        preg_match_all('/GENERATED ALWAYS AS \((.*?)\) STORED/s', $migration, $cases);
        $this->db->unprepared("CREATE TABLE hasil_direct_udara (
            id INTEGER PRIMARY KEY, id_order_detail INTEGER, no_sampel TEXT, id_parameter INTEGER,
            nama_parameter TEXT, kode_menu TEXT, kelompok_hasil TEXT AS ({$cases[1][0]}) STORED,
            parameter_kunci INTEGER AS ({$cases[1][1]}) STORED, id_stp INTEGER,
            input_fdl TEXT, hasil_analisa TEXT, input_koreksi TEXT, hasil_analisa_koreksi TEXT,
            evaluasi_tc TEXT, is_active INTEGER DEFAULT 1, is_approved INTEGER, lhps INTEGER,
            approved_atasan_by TEXT, approved_atasan_at TEXT, approved_tc_by TEXT, approved_tc_at TEXT,
            notes_reject TEXT, rejected_by TEXT, rejected_at TEXT, created_by TEXT, created_at TEXT,
            updated_by TEXT, updated_at TEXT, legacy_header_type TEXT, legacy_header_id INTEGER,
            legacy_ws_value_udara_id INTEGER, legacy_ws_value_lingkungan_id INTEGER,
            UNIQUE(id_order_detail, kelompok_hasil, parameter_kunci))");
        $config = require __DIR__ . '/../../config/direct_udara.php';
        config(['direct_udara.menus' => array_fill_keys(array_keys($config['menus']), 'dual')]);
    }

    protected function tearDown(): void
    {
        if ($this->previous) {
            Facade::clearResolvedInstances();
            Container::setInstance($this->previous[0]);
            Facade::setFacadeApplication($this->previous[1]);
            if ($this->previous[2]) {
                Model::setConnectionResolver($this->previous[2]);
            } else {
                Model::unsetConnectionResolver();
            }
        }
        parent::tearDown();
    }

    private function param(int $id): Parameter
    {
        return (new Parameter())->forceFill(['id' => $id, 'nama_lab' => 'Parameter ' . $id]);
    }

    private function write(string $menu, int $id = 25, $value = 0, array $options = [])
    {
        return $this->writer->write($menu, $this->order, $this->param($id),
            ['id_fdl' => [10, 11], 'shift' => ['L1', 'L2']],
            ['hasil1' => $value, 'hasil2' => '<0.01'], 'Petugas', $options);
    }

    public function testAllMenusMatchGeneratedIdentityAndRetry(): void
    {
        $menus = config('direct_udara.menus');
        self::assertCount(14, $menus);
        foreach (array_keys($menus) as $menu) {
            $this->db->beginTransaction();
            $row = $this->write($menu);
            self::assertNotEmpty($row->kelompok_hasil);
            self::assertSame($row->id, $this->write($menu)->id);
            self::assertSame(0, $row->hasil_analisa['hasil1']);
            self::assertSame('<0.01', $row->hasil_analisa['hasil2']);
            self::assertSame($menu === 'PENCAHAYAAN', $row->lhps);
            self::assertSame(1, HasilDirectUdara::count());
            $this->db->rollBack();
        }
    }

    public function testLegacyAndInvalidConfiguration(): void
    {
        config(['direct_udara.menus.SINAR_UV' => 'legacy']);
        self::assertNull($this->write('SINAR_UV'));
        self::assertTrue($this->writer->enabled('IKLIM_DINGIN'));
        config(['direct_udara.menus.SINAR_UV' => 'bad']);
        $this->expectException(RuntimeException::class);
        $this->write('SINAR_UV');
    }

    public function testUnknownMenuFails(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->write('UNKNOWN');
    }

    public function testTransactionRequired(): void
    {
        $this->expectException(RuntimeException::class);
        $this->write('KEBISINGAN');
    }

    public function testRejectAndReapproveProtectsEvaluation(): void
    {
        $this->db->transaction(function () {
            $row = $this->write('KEBISINGAN', 25, 70, ['legacy_header_type' => 'kebisingan_header', 'legacy_header_id' => 3]);
            $row->update(['evaluasi_tc' => ['nab' => 85], 'lhps' => true, 'hasil_analisa_koreksi' => ['f_koreksi_1' => 0]]);
            $rejected = $this->writer->reject('KEBISINGAN', $this->order, $this->param(25), 11, 'QC', 'Periksa');
            self::assertFalse($rejected->is_approved);
            self::assertTrue($rejected->is_active);
            $new = $this->write('KEBISINGAN', 25, 71);
            self::assertSame($row->id, $new->id);
            self::assertTrue($new->is_approved);
            self::assertTrue($new->lhps);
            self::assertSame(71, $new->hasil_analisa['hasil1']);
            self::assertSame(85, $new->evaluasi_tc['nab']);
            self::assertSame(0, $new->hasil_analisa_koreksi['f_koreksi_1']);
            self::assertEquals(3, $new->legacy_header_id);
            self::assertSame('QC', $new->rejected_by);
        });
    }

    public function testMultipleParametersAndInactiveHistory(): void
    {
        $this->db->transaction(function () {
            foreach ([1, 2] as $n) {
                $row = $this->write('LINGKUNGAN_KERJA');
                $row->update(['is_active' => false]);
                self::assertNull($row->refresh()->parameter_kunci);
            }
            $this->write('LINGKUNGAN_KERJA');
            $this->write('LINGKUNGAN_KERJA', 26);
            self::assertSame(4, HasilDirectUdara::count());
        });
    }

    public function testRejectRequiresMemberOfGroup(): void
    {
        $this->db->beginTransaction();
        $row = $this->write('KEBISINGAN');
        try {
            $this->writer->reject('KEBISINGAN', $this->order, $this->param(25), 99, 'QC');
            self::fail('ID dari kelompok lain harus ditolak.');
        } catch (RuntimeException $e) {
            self::assertTrue($row->refresh()->is_approved);
        }
        $this->db->rollBack();
    }

    public function testInactiveOrderAndChangedSampleFail(): void
    {
        $this->db->beginTransaction();
        foreach ([['no_sampel' => 'B'], ['no_sampel' => 'A', 'is_active' => 0]] as $data) {
            $this->db->table('order_detail')->where('id', 1)->update($data);
            try {
                $this->write('DIRECT_LAIN');
                self::fail('Order tidak sesuai.');
            } catch (RuntimeException $e) {
                self::assertSame(0, HasilDirectUdara::count());
            }
        }
        $this->db->rollBack();
    }

    public function testWrongHeaderIsNotSilentlyReused(): void
    {
        $this->db->beginTransaction();
        $this->write('MEDAN_LM', 25, 0, ['legacy_ws_value_udara_id' => 10]);
        $this->expectException(RuntimeException::class);
        $this->write('MEDAN_LM', 25, 0, ['legacy_ws_value_udara_id' => 11]);
    }

    public function conflicts(): array
    {
        return [
            ['KEBISINGAN', 'KEBISINGAN_SOUND_METER', 25],
            ['GETARAN', 'GETARAN_PERSONAL', 26],
            ['IKLIM_PANAS', 'IKLIM_DINGIN', 26],
            ['IKLIM_DINGIN', 'IKLIM_PANAS', 26],
            ['IKLIM_PANAS', 'IKLIM_PANAS', 26],
            ['PENCAHAYAAN', 'PENCAHAYAAN', 26],
            ['DIRECT_LAIN', 'DIRECT_LAIN', 25],
        ];
    }

    /** @dataProvider conflicts */
    public function testConflictRollsBackWholeOperation($first, $second, $parameter): void
    {
        try {
            $this->db->transaction(function () use ($first, $second, $parameter) {
                $this->write($first);
                $this->write($second, $parameter, 99);
            });
            self::fail('Konflik harus membatalkan transaksi.');
        } catch (RuntimeException $e) {
            self::assertSame(RuntimeException::class, get_class($e));
            self::assertSame(0, HasilDirectUdara::count());
        }
    }
}
