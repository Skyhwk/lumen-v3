<?php

namespace Tests\Unit;

use App\Models\OrderDetail;
use App\Services\WsFinalSnapshotReader;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

class WsFinalSnapshotReaderTest extends TestCase
{
    private $previous;
    private $db;
    private $reader;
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
        $this->reader = new WsFinalSnapshotReader();
        $this->order = new OrderDetail();
        $this->order->forceFill(['id' => 12, 'no_order' => 'O', 'cfr' => 'L', 'no_sampel' => 'A']);
        $this->db->unprepared("CREATE TABLE ws_final_approval_header (
            id INTEGER PRIMARY KEY, no_lhp TEXT, no_order TEXT, is_approved INTEGER);
            INSERT INTO ws_final_approval_header VALUES (1,'L','O',1);
            CREATE TABLE ws_final_approval_detail (
            id INTEGER PRIMARY KEY, ws_final_approval_header_id INTEGER, no_sampel TEXT,
            parameter_lab TEXT, parameter_regulasi TEXT, hasil TEXT, snapshot TEXT,
            approved_by TEXT, approved_at TEXT, is_active INTEGER);");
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

    private function insert(array $values = [], array $detail = []): void
    {
        $snapshot = $values + [
            'source' => 'hasil_direct_udara', 'id_hasil_direct_udara' => 90,
            'id_order_detail' => 12, 'no_sampel' => 'A', 'no_lhp' => 'L',
            'id_parameter' => 8, 'parameter' => 'UV', 'kode_menu' => 'SINAR_UV',
            'hasil_analisa' => ['hasil1' => '1.00', 'hasil2' => '2.00', 'hasil3' => '<0.01'],
        ];
        $this->db->table('ws_final_approval_detail')->insert($detail + [
            'ws_final_approval_header_id' => 1, 'no_sampel' => 'A', 'parameter_lab' => 'UV',
            'is_active' => 1, 'approved_by' => 'Test', 'hasil' => '99', 'snapshot' => json_encode($snapshot),
        ]);
    }

    private function read(): array
    {
        return $this->reader->forLhp('L')->read($this->order, 8, 'UV', ['SINAR_UV']);
    }

    public function testOneQueryForMultipleParametersAndBothFormats(): void
    {
        $this->insert(['hasil_analisa_koreksi' => ['hasil2' => 0], 'evaluasi_tc' => ['nab' => 0]]);
        $this->insert([], ['parameter_lab' => 'Lux', 'snapshot' => json_encode([
            'tipe_sumber' => 'direct', 'id_hasil' => 22, 'kode_menu' => 'PENCAHAYAAN',
            'id_order_detail' => '12', 'no_sampel' => 'A', 'id_parameter' => '9', 'parameter' => 'Lux',
            'hasil' => '0.00', 'hasil_analisa' => ['hasil1' => '20.00'], 'evaluasi_tc' => null,
        ])]);
        $this->db->enableQueryLog();
        $index = $this->reader->forLhp('L');
        $uv = $index->read($this->order, 8, 'UV', ['SINAR_UV']);
        $lux = $index->read($this->order, 9, 'Lux', ['PENCAHAYAAN']);
        self::assertCount(1, $this->db->getQueryLog());
        self::assertSame(0, $uv['hasil']);
        self::assertSame(0, $uv['nab']);
        self::assertSame(['hasil1' => '1.00', 'hasil2' => 0, 'hasil3' => '<0.01'], $uv['hasil_efektif']);
        self::assertSame('2.00', $uv['hasil_analisa']['hasil2']);
        self::assertSame('0.00', $lux['hasil']);
        self::assertSame(22, $lux['id_hasil']);
        self::assertSame('Test', $lux['approved_by']);
    }

    public function testPreservesStructuredResults(): void
    {
        $data = ['x' => '0.000', 'y' => str_repeat('1', 60)];
        $this->insert(['hasil_analisa' => ['hasil1' => $data, 'hasil24' => '[1,2]']]);
        $result = $this->read();
        self::assertSame($data, $result['hasil']);
        self::assertSame('[1,2]', $result['hasil_efektif']['hasil24']);
    }

    public function testOnlyNullWithApprovedEvidenceIsLegacy(): void
    {
        $this->insert([], ['snapshot' => null, 'hasil' => '0']);
        self::assertSame('legacy', $this->read()['status']);
        $this->db->table('ws_final_approval_detail')->update(['hasil' => null]);
        self::assertSame('invalid', $this->read()['status']);
    }

    public function testDuplicateAndRejectedResultsCannotBeUsed(): void
    {
        self::assertSame('missing', $this->read()['status']);
        $this->insert();
        $this->insert();
        self::assertSame('ambiguous', $this->read()['status']);
        $this->db->table('ws_final_approval_header')->update(['is_approved' => 0]);
        self::assertSame('missing', $this->read()['status']);
    }

    /** @dataProvider mismatches */
    public function testUnsafeResultsAreNeverLegacy(array $s, array $d, string $expected): void
    {
        $this->insert($s, $d);
        self::assertSame($expected, $this->read()['status']);
    }

    public static function mismatches(): array
    {
        return [
            [['id_order_detail' => 13], [], 'invalid'],
            [['id_parameter' => 7], [], 'invalid'],
            [['parameter' => 'Other'], [], 'invalid'],
            [['no_lhp' => 'L2'], [], 'invalid'],
            [['no_sampel' => 'B'], [], 'invalid'],
            [['kode_menu' => 'MEDAN_LM'], [], 'invalid'],
            [['tipe_sumber' => 'analyst'], [], 'invalid'],
            [['hasil_analisa' => []], [], 'invalid'],
            [[], ['snapshot' => '{'], 'invalid'],
            [[], ['snapshot' => ''], 'invalid'],
            [[], ['is_active' => 0], 'missing'],
            [[], ['no_sampel' => 'B'], 'missing'],
        ];
    }
}
