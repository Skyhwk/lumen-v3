<?php

namespace Tests\Unit;

use App\Http\Controllers\api\TqcUdaraLingkunganHidupController;
use App\Services\TqcUlhBakuMutuValidationService;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

class TqcUlhBakuMutuValidationTest extends TestCase
{
    private $previous;
    private $db;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('Requires pdo_sqlite for in-memory tests.');
        }

        $this->previous = [Container::getInstance(), Facade::getFacadeApplication(), Model::getConnectionResolver()];
        $app = new Container();
        Container::setInstance($app);
        $app->instance('config', new Repository(['column_ws' => ['ws_value_udara' => ['min' => 1, 'max' => 23]]]));
        $capsule = new Manager($app);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        if (!class_exists('DB')) {
            class_alias(\Illuminate\Support\Facades\DB::class, 'DB');
        }

        $this->db = $capsule->getConnection();
        $this->db->unprepared(<<<'SQL'
            CREATE TABLE order_detail (id INTEGER PRIMARY KEY, cfr, no_sampel, keterangan_1, kategori_2, kategori_3, parameter, regulasi, is_active, status);
            CREATE TABLE template_satuan (kategori, is_active, satuan, column_number);
            CREATE TABLE mdl_udara (parameter_id INTEGER, hasil1, is_active);
            CREATE TABLE detail_lingkungan_hidup (no_sampel, parameter, durasi_pengambilan);
            CREATE TABLE master_bakumutu (id INTEGER PRIMARY KEY, id_regulasi INTEGER, parameter, durasi_pengukuran, baku_mutu, satuan, method, nama_header, is_active);
            CREATE TABLE detail_lingkungan_kerja (no_sampel);
            CREATE TABLE lingkungan_header (id INTEGER PRIMARY KEY, no_sampel, id_parameter, parameter, lhps, is_approved, approved_by, approved_at, created_by, created_at, status, is_active);
            CREATE TABLE directlain_header (id INTEGER PRIMARY KEY, no_sampel, id_parameter, parameter, lhps, is_approve, approved_by, approved_at, created_by, created_at, status, is_active);
            CREATE TABLE partikulat_header AS SELECT * FROM directlain_header;
            CREATE TABLE subkontrak AS SELECT * FROM directlain_header;
            CREATE TABLE ws_value_udara (id_lingkungan_header, id_direct_lain_header, id_partikulat_header, id_subkontrak, hasil1, is_active);
            CREATE TABLE ws_value_lingkungan (lingkungan_header_id, id_subkontrak, is_active);
            CREATE TABLE tqc_approval (id INTEGER PRIMARY KEY, no_lhp, kategori_2, kategori_3, menu, is_melebihi_baku_mutu, detail_pelanggaran,
                keterangan, approved_by, approved_at, rejected_by, rejected_at, is_active, active_flag);
            CREATE TABLE history_app_reject (no_lhp, no_sampel, kategori_2, kategori_3, menu, status, approved_at, approved_by);
            INSERT INTO order_detail VALUES (1, 'LHP1', 'S1', 'T1', '4-Udara', '11-Udara Ambient', '["1;CO","2;SO2"]', '["100-Reg"]', 1, 1);
            INSERT INTO template_satuan VALUES ('udara', 1, 'ppm', 1);
            INSERT INTO lingkungan_header VALUES (42, 'S1', 1, 'CO', 1, 1, NULL, NULL, NULL, NULL, 0, 1);
            INSERT INTO ws_value_udara VALUES (42, NULL, NULL, NULL, '8', 1);
            INSERT INTO master_bakumutu VALUES (1, 100, 'CO', '8 Jam', '5', 'ppm', NULL, NULL, 1);
            SQL
        );
    }

    protected function tearDown(): void
    {
        if ($this->previous) {
            [$container, $app, $resolver] = $this->previous;
            Container::setInstance($container);
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($app);
            $resolver ? Model::setConnectionResolver($resolver) : Model::unsetConnectionResolver();
        }
        parent::tearDown();
    }

    public function testSameHeaderIdAcrossSourcesCannotHideAnExceedance(): void
    {
        $this->db->unprepared(<<<'SQL'
            INSERT INTO directlain_header VALUES (42, 'S1', 2, 'SO2', 1, 1, NULL, NULL, NULL, NULL, 0, 1);
            INSERT INTO directlain_header VALUES (43, 'S1', 3, 'Excluded', 1, 1, NULL, NULL, NULL, NULL, 1, 1);
            INSERT INTO subkontrak VALUES (42, 'S1', NULL, 'NO2', 1, 1, NULL, NULL, NULL, NULL, 0, 1);
            INSERT INTO partikulat_header VALUES (42, 'S1', 4, 'PM 10', 1, 1, NULL, NULL, NULL, NULL, 0, 1);
            INSERT INTO ws_value_udara VALUES (NULL, 42, NULL, NULL, '2', 1);
            INSERT INTO ws_value_udara VALUES (NULL, NULL, NULL, 42, '3', 1);
            INSERT INTO ws_value_udara VALUES (NULL, NULL, 42, NULL, '4', 1);
            INSERT INTO master_bakumutu VALUES (2, 100, 'SO2', '8 Jam', '5', 'ppm', NULL, NULL, 1);
            SQL
        );
        $this->db->enableQueryLog();
        $result = (new TqcUlhBakuMutuValidationService())->validateByNoLhp('LHP1');
        $this->assertSame(
            ['CO' => '8', 'NO2' => '3', 'SO2' => '2', 'PM 10' => '4'],
            array_column($result['parameters'], 'hasil_uji', 'parameter')
        );
        $this->assertSame(['CO'], array_column($result['detail_pelanggaran'], 'parameter'));
        $this->assertTrue($result['requires_keterangan']);
        $lookups = array_filter($this->db->getQueryLog(), fn ($query) => strpos($query['query'], 'master_bakumutu') !== false);
        $this->assertCount(1, $lookups);
    }

    /** @dataProvider durations */
    public function testSelectsTheCorrectDuration($parameter, $fieldDuration): void
    {
        $this->db->table('lingkungan_header')->update(['parameter' => $parameter]);
        $this->db->table('detail_lingkungan_hidup')->insert([
            'no_sampel' => 'S1', 'parameter' => $parameter, 'durasi_pengambilan' => $fieldDuration,
        ]);
        $this->db->statement("INSERT INTO master_bakumutu VALUES (0, 100, 'CO', '18 Jam', '10', 'ppm', NULL, NULL, 1)");
        $result = (new TqcUlhBakuMutuValidationService())->validateByNoLhp('LHP1');
        $this->assertSame('8 Jam', $result['parameters'][0]['durasi']);
        $this->assertSame('5', $result['parameters'][0]['baku_mutu']);
        $this->assertTrue($result['requires_keterangan']);
    }

    public static function durations(): array
    {
        return [
            ['CO', '8 Jam'],
            ['CO', '8 jam, '],
            ['CO (8 Jam)', null],
        ];
    }

    public function testDetailAndApprovalUseTheSameLimitForEachRegulation(): void
    {
        $this->db->table('order_detail')->update(['regulasi' => '["100-Reg A","101-Reg B"]']);
        $this->db->unprepared(<<<'SQL'
            INSERT INTO detail_lingkungan_hidup VALUES ('S1', 'CO', '8 Jam');
            INSERT INTO master_bakumutu VALUES
                (2, 100, 'CO', '1 Jam', '10', 'ppm', NULL, NULL, 1),
                (3, 101, 'CO', '8 Jam', '20', 'ppm', NULL, NULL, 1),
                (4, 100, 'CO', '8 Jam', '25', 'ppm', NULL, NULL, 0);
            SQL
        );
        $result = (new TqcUlhBakuMutuValidationService())->validateByNoLhp('LHP1');
        $this->assertSame([100 => '5', 101 => '20'], array_column($result['parameters'], 'baku_mutu', 'id_regulasi'));
        $this->assertSame([100], array_column($result['detail_pelanggaran'], 'id_regulasi'));

        $request = Request::create('/', 'POST', ['no_sampel' => 'S1', 'regulasi' => '100']);
        app()->instance('request', $request);
        config(['datatables' => require __DIR__ . '/../../vendor/yajra/laravel-datatables-oracle/src/config/datatables.php']);
        app()->instance('datatables.request', new \Yajra\DataTables\Utilities\Request());
        app()->instance('datatables.config', new \Yajra\DataTables\Utilities\Config(app('config')));
        $response = (new TqcUdaraLingkunganHidupController($request))->detail($request);
        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $row = $response->getData(true)['data'][0];
        $this->assertSame('5', $row['baku_mutu']);
        $this->assertSame('8 Jam', $row['durasi']);
        $this->assertSame('8', $row['nilai_uji']);
    }

    public function testAmbiguousDurationDoesNotSelectARandomLimit(): void
    {
        $this->db->statement("INSERT INTO master_bakumutu VALUES (2, 100, 'CO', '1 Jam', '10', 'ppm', NULL, NULL, 1)");
        $service = new TqcUlhBakuMutuValidationService();
        $result = $service->validateByNoLhp('LHP1');
        $this->assertSame('tanpa_baku_mutu', $result['parameters'][0]['status']);

        $this->db->statement("INSERT INTO master_bakumutu VALUES (3, 100, 'CO', NULL, '7', 'ppm', NULL, NULL, 1)");
        $result = $service->validateByNoLhp('LHP1');
        $this->assertSame('7', $result['parameters'][0]['baku_mutu']);
        $this->assertTrue($result['requires_keterangan']);
    }

    public function testNonDurationSuffixDoesNotDiscardAnExactParameterMatch(): void
    {
        $this->db->table('lingkungan_header')->update(['parameter' => 'CO (NA)']);
        $this->db->table('master_bakumutu')->update(['parameter' => 'CO (NA)']);
        $result = (new TqcUlhBakuMutuValidationService())->validateByNoLhp('LHP1');
        $this->assertSame('5', $result['parameters'][0]['baku_mutu']);
        $this->assertTrue($result['requires_keterangan']);
    }

    public function testNumericResultStillUsesMdl(): void
    {
        $this->db->table('ws_value_udara')->update(['hasil1' => '0.05']);
        $this->db->statement('INSERT INTO mdl_udara VALUES (1, 0.1, 1)');
        $result = (new TqcUlhBakuMutuValidationService())->validateByNoLhp('LHP1');
        $this->assertSame('<0.1', $result['parameters'][0]['hasil_uji']);
        $this->assertFalse($result['requires_keterangan']);
    }

    public function testQualifiedResultRequiresExplanationEvenWithMdl(): void
    {
        $this->db->table('ws_value_udara')->update(['hasil1' => '>5']);
        $this->db->statement('INSERT INTO mdl_udara VALUES (1, 0.1, 1)');
        $request = Request::create('/', 'POST', ['no_lhp' => 'LHP1']);
        $request->headers->set('token', 'Tester');
        $controller = new TqcUdaraLingkunganHidupController($request);
        $preview = $controller->previewApproval($request)->getData(true)['data'];
        $this->assertSame('>5', $preview['parameters'][0]['hasil_uji']);
        $this->assertTrue($preview['requires_keterangan']);
        $this->assertSame(422, $controller->approveData($request)->getStatusCode());
        $this->assertSame(1, (int) $this->db->table('order_detail')->value('status'));
        $this->assertSame(0, $this->db->table('tqc_approval')->count());

        $request->merge(['keterangan' => 'Terverifikasi']);
        $this->assertSame(200, $controller->approveData($request)->getStatusCode());
        $this->assertSame(2, (int) $this->db->table('order_detail')->value('status'));
        $this->assertSame('Terverifikasi', $this->db->table('tqc_approval')->value('keterangan'));
        $this->assertSame(1, (int) $this->db->table('history_app_reject')->count());
    }
}
