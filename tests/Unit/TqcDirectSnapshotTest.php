<?php

namespace Tests\Unit;

use App\Models\TqcApproval;
use App\Services\TqcDirectApprovalService;
use App\Services\TqcDirectBakuMutuValidationService;
use App\Services\TqcDirectSnapshotService;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

class TqcDirectSnapshotTest extends TestCase
{
    private $previous;
    private $db;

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
        // SQLite meniru JSON_CONTAINS untuk daftar parameter Sinar UV.
        $this->db->getPdo()->sqliteCreateFunction('json_contains', static function ($value, $needle) {
            return array_diff(json_decode($needle, true), json_decode($value, true)) === [];
        });
        $this->db->getPdo()->sqliteCreateFunction('regexp', static function ($pattern, $value) {
            return preg_match('/' . $pattern . '/', $value);
        });
        $this->db->unprepared("CREATE TABLE order_detail (id INTEGER PRIMARY KEY, no_order TEXT, cfr TEXT,
            no_sampel TEXT, is_active INTEGER, status INTEGER, kategori_2 TEXT, kategori_3 TEXT,
            parameter TEXT, keterangan_1 TEXT);
            CREATE TABLE data_lapangan_cahaya (no_sampel TEXT, kategori TEXT);
            CREATE TABLE parameter_fdl (nama_fdl TEXT, parameters TEXT, is_active INTEGER);
            INSERT INTO parameter_fdl VALUES ('listrik_dan_magnet','[\"Medan Magnet\",\"Power Density\"]',1);
            CREATE TABLE ws_final_approval_header (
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

    private function sample(string $category, array $parameters): void
    {
        $this->db->table('order_detail')->insert([
            'id' => 12, 'no_order' => 'O', 'cfr' => 'L', 'no_sampel' => 'A',
            'kategori_2' => '4-Udara', 'kategori_3' => $category, 'keterangan_1' => 'T',
            'status' => 1, 'is_active' => 1, 'parameter' => json_encode($parameters),
        ]);
    }

    private function insert(string $param, string $code, array $extra = []): void
    {
        [$id, $name] = explode(';', $param, 2);
        $this->db->table('ws_final_approval_detail')->insert([
            'ws_final_approval_header_id' => 1, 'no_sampel' => 'A', 'parameter_lab' => $name,
            'is_active' => 1, 'hasil' => '99', 'snapshot' => json_encode($extra + [
                'source' => 'hasil_direct_udara', 'id_order_detail' => 12, 'no_sampel' => 'A',
                'id_parameter' => (int) $id, 'parameter' => $name, 'kode_menu' => $code,
                'hasil_analisa' => ['hasil1' => '12'], 'nab' => '10',
            ]),
        ]);
    }

    /** @dataProvider menus */
    public function testValidationUsesApprovedResultsOnly($menu, $category, $param, $code, $extra, $expected): void
    {
        if ($menu === TqcApproval::MENU_SINAR_UV) {
            $this->db->setQueryGrammar(new \Illuminate\Database\Query\Grammars\MySqlGrammar());
        }
        $this->sample($category, [$param]);
        $this->insert($param, $code, $extra);
        $this->db->enableQueryLog();
        $result = (new TqcDirectBakuMutuValidationService())->validateByNoLhp('L', $menu);
        self::assertSame($expected, array_column($result['parameters'], 'hasil_uji'));
        $queries = array_column($this->db->getQueryLog(), 'query');
        self::assertCount(1, preg_grep('/ws_final_approval_detail/', $queries));
        self::assertSame([], preg_grep('/ws_value_udara/', $queries));
    }

    public static function menus(): array
    {
        return [
            [TqcApproval::MENU_KEBISINGAN, '24-Kebisingan (24 Jam)', '268;Kebisingan', 'KEBISINGAN',
                ['hasil_analisa' => ['leq_ls' => '3', 'leq_lm' => '4', 'hasil1' => '5']], ['3', '4', '5']],
            [TqcApproval::MENU_KEBISINGAN_PERSONAL, '23-Kebisingan', '1;Kebisingan (P8J)', 'KEBISINGAN_PERSONAL', [], ['12']],
            [TqcApproval::MENU_PENCAHAYAAN, TqcApproval::KATEGORI_3_PENCAHAYAAN, '2;Pencahayaan', 'PENCAHAYAAN',
                ['tipe_sumber' => 'direct', 'hasil' => '0'], ['0']],
            [TqcApproval::MENU_IKLIM_KERJA, TqcApproval::KATEGORI_3_IKLIM, '3;IKD', 'IKLIM_DINGIN',
                ['tipe_sumber' => 'direct', 'hasil' => '14.23'], ['14.2']],
            [TqcApproval::MENU_GETARAN, '13-Getaran', '4;Getaran', 'GETARAN', [], ['12']],
            [TqcApproval::MENU_GETARAN_PERSONAL, '20-Getaran (Seluruh Tubuh)', '5;Getaran', 'GETARAN_PERSONAL', [], ['12']],
            [TqcApproval::MENU_SINAR_UV, TqcApproval::KATEGORI_3_ULK, '324;Sinar UV', 'SINAR_UV',
                ['hasil_analisa' => ['hasil1' => 1, 'hasil2' => 2, 'hasil3' => 3],
                    'hasil_analisa_koreksi' => ['hasil2' => 0]], ['1', '0', '3']],
            [TqcApproval::MENU_MEDAN_MAGNET, TqcApproval::KATEGORI_3_ULK, '563;Medan Magnet', 'MEDAN_LM', [], ['12']],
            [TqcApproval::MENU_GELOMBANG_MIKRO, TqcApproval::KATEGORI_3_ULK, '236;Power Density', 'MEDAN_LM', [], ['12']],
        ];
    }

    public function testSeparateSpecialistMenusOnSameSample(): void
    {
        $this->sample(TqcApproval::KATEGORI_3_ULK, ['563;Medan Magnet', '236;Power Density', '324;Sinar UV']);
        $this->insert('563;Medan Magnet', 'MEDAN_LM');
        $this->insert('236;Power Density', 'MEDAN_LM', ['hasil_analisa' => ['hasil1' => '22']]);
        $sample = \App\Models\OrderDetail::first();
        $magnet = new TqcDirectSnapshotService('L', TqcApproval::MENU_MEDAN_MAGNET);
        $power = new TqcDirectSnapshotService('L', TqcApproval::MENU_GELOMBANG_MIKRO);
        self::assertSame([563], array_keys($magnet->rows($sample)));
        self::assertSame('22', $power->rows($sample)[236]->hasil1);
    }

    public function testPreviewDetailRejectAndFreshApproval(): void
    {
        $this->db->unprepared("CREATE TABLE history_app_reject (
            no_lhp TEXT, no_sampel TEXT, kategori_2 TEXT, kategori_3 TEXT, menu TEXT,
            status TEXT, approved_at TEXT, approved_by TEXT);
            CREATE TABLE tqc_approval (id INTEGER PRIMARY KEY, no_lhp TEXT, kategori_2 TEXT, kategori_3 TEXT,
            menu TEXT, is_melebihi_baku_mutu INTEGER, detail_pelanggaran TEXT, keterangan TEXT,
            approved_by TEXT, approved_at TEXT, rejected_by TEXT, rejected_at TEXT, is_active INTEGER, active_flag INTEGER);");
        $this->sample('13-Getaran', ['4;Getaran']);
        $this->insert('4;Getaran', 'GETARAN');
        $service = new TqcDirectApprovalService(TqcApproval::MENU_GETARAN, 'Test');
        $request = new \Illuminate\Http\Request(['cfr' => 'L', 'no_sampel' => 'A']);
        self::assertTrue($service->previewApproval($request)->getData(true)['data']['requires_keterangan']);
        $this->db->enableQueryLog();
        $detail = $service->detailHasil($request, static function ($lhp, $source) {
            return [$source->rows(\App\Models\OrderDetail::first())[4]->hasil1];
        });
        self::assertSame(['12'], $detail->getData(true)['data']['tren']);
        self::assertCount(1, preg_grep('/ws_final_approval_detail/', array_column($this->db->getQueryLog(), 'query')));
        $this->db->table('ws_final_approval_header')->update(['is_approved' => 0]);
        self::assertSame(422, $service->previewApproval($request)->getStatusCode());
        self::assertSame(422, $service->handleApproveSelected($request)->getStatusCode());
        self::assertSame(0, $this->db->transactionLevel());
        self::assertSame(1, $this->db->table('order_detail')->value('status'));
        self::assertSame(0, $this->db->table('history_app_reject')->count());
        $this->db->table('ws_final_approval_header')->update(['is_approved' => 1]);
        $this->db->table('ws_final_approval_detail')->delete();
        $this->insert('4;Getaran', 'GETARAN', ['hasil_analisa' => ['hasil1' => '5']]);
        $approval = $service->approveData($request);
        self::assertSame(200, $approval->getStatusCode(), $approval->getContent());
        self::assertSame(2, $this->db->table('order_detail')->value('status'));
        self::assertSame(0, $this->db->table('tqc_approval')->value('is_melebihi_baku_mutu'));
    }

    public function testMissingSnapshotStopsValidation(): void
    {
        $this->sample('13-Getaran', ['4;Getaran']);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('missing');
        (new TqcDirectBakuMutuValidationService())->validateByNoLhp('L', TqcApproval::MENU_GETARAN);
    }

    public function testLegacyRequiresOneActiveMatchingPair(): void
    {
        $this->sample('23-Kebisingan', ['268;Kebisingan']);
        $this->insert('268;Kebisingan', 'KEBISINGAN');
        $this->db->table('ws_final_approval_detail')->update(['snapshot' => null]);
        $this->db->unprepared("CREATE TABLE ws_value_udara (id INTEGER, no_sampel TEXT, is_active INTEGER,
            id_kebisingan_header INTEGER, hasil1 TEXT, nab TEXT);
            CREATE TABLE kebisingan_header (id INTEGER, no_sampel TEXT, id_parameter INTEGER, parameter TEXT);
            INSERT INTO kebisingan_header VALUES (1,'A',268,'Kebisingan'),(2,'A',99,'Other');
            INSERT INTO ws_value_udara VALUES (1,'A',1,1,'7','10'),(2,'A',1,2,'8','10');");
        $service = new TqcDirectBakuMutuValidationService();
        $result = $service->validateByNoLhp('L', TqcApproval::MENU_KEBISINGAN);
        self::assertSame('7', $result['parameters'][0]['hasil_uji']);
        $this->db->unprepared("INSERT INTO ws_value_udara VALUES (3,'A',1,1,'9','10');");
        $this->expectException(\DomainException::class);
        $service->validateByNoLhp('L', TqcApproval::MENU_KEBISINGAN);
    }
}
