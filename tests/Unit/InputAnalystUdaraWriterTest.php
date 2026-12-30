<?php

namespace Tests\Unit;

use App\Http\Controllers\api\InputParameterController;
use App\Http\Controllers\api\InputHasilAnalisaController;
use App\Models\DustFallHeader;
use App\Models\HasilAnalisaUdara;
use App\Models\LingkunganHeader;
use App\Models\MicrobioHeader;
use App\Models\OrderDetail;
use App\Models\Subkontrak;
use App\Models\WsValueLingkungan;
use App\Models\WsValueMicrobio;
use App\Models\WsValueUdara;
use App\Services\InputAnalystUdaraWriter;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class InputAnalystUdaraWriterTest extends TestCase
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
        $app['config']->set('input_analyst_udara', require __DIR__ . '/../../config/input_analyst_udara.php');
        $app['config']->set('input_analyst_udara.mode', 'legacy');
        $capsule = new Manager($app);
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $this->db = $capsule->getConnection();
        $this->writer = new InputAnalystUdaraWriter();
        $this->order = (new OrderDetail())->forceFill(['id' => 12, 'tanggal_terima' => '2026-01-01']);
        $this->db->unprepared("
            CREATE TABLE hasil_analisa_udara (
                id_data_kode_analisa INTEGER, kode_analisa TEXT, approved_tc_by TEXT,
                data_perhitungan TEXT, tipe_koreksi INTEGER, no_sampel_lama TEXT, lhps INTEGER,
                id INTEGER PRIMARY KEY, id_order_detail INTEGER NOT NULL, no_sampel TEXT NOT NULL, tanggal_terima TEXT,
                id_parameter INTEGER NOT NULL, nama_parameter TEXT, id_stp INTEGER, jenis_analisa TEXT, jenis_pengujian TEXT,
                is_personal INTEGER, sumber_analisa TEXT NOT NULL, referensi_analisa TEXT NOT NULL, input_analis TEXT NOT NULL,
                hasil_analisa TEXT NOT NULL, input_koreksi TEXT, hasil_analisa_koreksi TEXT, is_active INTEGER,
                is_approved INTEGER, approved_atasan_by TEXT, approved_atasan_at TEXT, note TEXT, created_by TEXT,
                created_at TEXT, updated_by TEXT, updated_at TEXT, legacy_header_type TEXT, legacy_header_id INTEGER,
                legacy_ws_value_udara_id INTEGER, legacy_ws_value_lingkungan_id INTEGER,
                UNIQUE(id_order_detail,id_parameter,sumber_analisa,referensi_analisa)
            );
            CREATE TABLE parameter (id INTEGER PRIMARY KEY, nama_lab, id_kategori, is_active);
            CREATE TABLE analyst_formula (id_parameter, is_active, function);
            CREATE TABLE mdl (parameter_id, is_active, function, value);
            CREATE TABLE detail_lingkungan_hidup (no_sampel, parameter, pengukuran, waktu_pengukuran);
            CREATE TABLE dustfall_header (id INTEGER PRIMARY KEY, no_sampel, parameter, template_stp, id_parameter,
                note, tanggal_terima, is_active, created_by, created_at, inputan_analis);
            CREATE TABLE ws_value_lingkungan (id INTEGER PRIMARY KEY, dustfall_header_id, no_sampel, tanggal_terima,
                flow, durasi, tekanan_u, suhu, k_sample, k_blanko, Qs, w1, w2, b1, b2, C5, vl, st, Vstd, V, Vu, Vs,
                Ta, t, a, created_at, created_by);
            CREATE TABLE ws_value_udara (id INTEGER PRIMARY KEY, id_dustfall_header, no_sampel, hasil6, satuan,
                id_lingkungan_header, id_subkontrak, f_koreksi_1, f_koreksi_2);
            INSERT INTO parameter VALUES (223,'Dust',5,1);
            INSERT INTO analyst_formula VALUES (223,1,'DustFall');
        ");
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

    private function dual(string $method): void
    {
        config(['input_analyst_udara.mode' => 'dual', 'input_analyst_udara.methods' => [$method]]);
    }

    private function dustFall(bool $complete = true)
    {
        $sample = ['no_sampel' => 'A1', 'parameter' => 'Dust', 'waktu_pengukuran' => '08:00'];
        $this->db->table('detail_lingkungan_hidup')->insert($sample + [
            'pengukuran' => json_encode(['luas_botol' => 2, 'tanggal_pemasangan' => '2026-01-01']),
        ]);
        if ($complete) {
            $this->db->table('detail_lingkungan_hidup')->insert($sample + [
                'pengukuran' => json_encode(['tanggal_selesai' => '2026-01-31']),
            ]);
        }
        $request = new Request([
            'no_sample' => 'A1', 'parameter' => 'Dust', 'id_stp' => 19, 'jenis_pengujian' => 'sample',
            'bk1' => 1, 'bk2' => 1, 'bki1' => 2, 'bki2' => 2, 'vl' => 1, 'note' => 'uji',
        ]);
        $request->headers->set('token', 'Analis QA');

        return (new InputParameterController($request))->HelperDustFall(
            $request, (object) ['category_id' => 5], $this->order, null
        );
    }

    public function testLegacyAndInactiveMethodWorkWithoutNewTable(): void
    {
        $this->db->getSchemaBuilder()->drop('hasil_analisa_udara');
        self::assertSame(200, $this->dustFall()->status);
        $this->dual('icp');
        self::assertSame(200, $this->dustFall()->status);
        self::assertSame(2, WsValueUdara::count());
    }

    public function testDustFallCopiesTheActualFormulaOutputAndBothIdsOnce(): void
    {
        $this->dual('dust_fall');
        $response = $this->dustFall();
        self::assertSame(200, $response->status, $response->message);
        self::assertSame('Value Parameter berhasil disimpan.!', $response->message);
        $row = HasilAnalisaUdara::sole();
        $ws = WsValueUdara::sole();
        self::assertSame('2.0000', $ws->hasil6);
        self::assertSame($ws->hasil6, WsValueLingkungan::sole()->C5);
        self::assertSame(['hasil6' => $ws->hasil6, 'satuan' => $ws->satuan], $row->hasil_analisa);
        self::assertSame('ANALIS', $row->sumber_analisa);
        self::assertSame('LEGACY-DUSTFALL-1', $row->referensi_analisa);
        self::assertSame('Analis QA', $row->created_by);
        self::assertSame('uji', $row->note);
        self::assertSame(1, $row->legacy_ws_value_udara_id);
        self::assertSame(1, $row->legacy_ws_value_lingkungan_id);
        self::assertSame(['bk1' => 1, 'bk2' => 1, 'bki1' => 2, 'bki2' => 2, 'vl' => 1], $row->input_analis);
        self::assertFalse($row->is_approved);
        self::assertSame(0, $this->db->transactionLevel());
    }

    public function testIncompleteDustFallDoesNotProduceResults(): void
    {
        $this->dual('dust_fall');
        self::assertSame(404, $this->dustFall(false)->status);
        self::assertSame(0, DustFallHeader::count());
        self::assertSame(0, HasilAnalisaUdara::count());
    }

    public function testDisablingDualOnlyAffectsLaterSubmits(): void
    {
        $this->dual('dust_fall');
        self::assertSame(200, $this->dustFall()->status);
        config(['input_analyst_udara.mode' => 'legacy']);
        self::assertSame(200, $this->dustFall()->status);
        self::assertSame(2, WsValueUdara::count());
        self::assertSame(1, HasilAnalisaUdara::sole()->legacy_ws_value_udara_id);
    }

    public function testDualRequiresAnExplicitValidMethodList(): void
    {
        foreach ([[], [''], ['icp', 'invalid']] as $methods) {
            config(['input_analyst_udara.mode' => 'dual', 'input_analyst_udara.methods' => $methods]);
            self::assertSame(500, $this->dustFall()->status);
            self::assertSame(0, DustFallHeader::count());
        }
    }

    public function testFailedMirrorRollsBackOriginalHeaderAndBothWsRows(): void
    {
        $this->dual('dust_fall');
        $this->db->unprepared("CREATE TRIGGER fail_copy BEFORE INSERT ON hasil_analisa_udara
            BEGIN SELECT RAISE(ABORT, 'private SQL failure'); END;");
        $response = $this->dustFall();
        self::assertSame(500, $response->status);
        self::assertStringContainsString('Gagal menyimpan salinan', $response->message);
        self::assertStringNotContainsString('private SQL failure', $response->message);
        self::assertSame(0, DustFallHeader::count());
        self::assertSame(0, WsValueUdara::count());
        self::assertSame(0, WsValueLingkungan::count());
        self::assertSame(0, HasilAnalisaUdara::count());
        self::assertSame(0, $this->db->transactionLevel());
    }

    public function testUnrecognizedModeCannotDisableLegacyWrites(): void
    {
        config(['input_analyst_udara.mode' => 'new_only']);
        $response = $this->dustFall();
        self::assertSame(500, $response->status);
        self::assertStringContainsString('Konfigurasi', $response->message);
        self::assertSame(0, DustFallHeader::count());
    }

    public function testUdaraLabelSelectsExactScanAndPreservesFormulaPayload(): void
    {
        $this->db->unprepared(<<<'SQL'
            CREATE TABLE master_kategori (id INTEGER PRIMARY KEY, nama_kategori);
            INSERT INTO master_kategori VALUES (4, 'Udara');
            CREATE TABLE template_stp (id INTEGER PRIMARY KEY, category_id INTEGER, is_active INTEGER, param TEXT);
            INSERT INTO template_stp VALUES (13, 4, 1, '["H2S"]');
            CREATE TABLE order_detail (no_sampel, kategori_2, is_active INTEGER);
            INSERT INTO order_detail VALUES ('A1', '4-Udara', 1);
            CREATE TABLE data_kode_analisa (id INTEGER PRIMARY KEY, no_sampel, nama_parameter, kode_analisa, no_urut, tanggal_scanned);
            INSERT INTO data_kode_analisa VALUES (1, 'OLD', 'H2S', 'H2S', '001', '2026-01-01'),
                (2, 'A1', 'H2S', 'H2S', '001', '2026-01-02'), (3, 'A1', 'H2S', 'H2S', '002', '2026-01-02');
SQL
        );
        $this->dual('spektro_uv_vis');
        $input = ['no_sample' => 'A1', 'parameter' => 'H2S', 'id_stp' => 13, 'tgl' => '2026-01-02',
            'jenis_pengujian' => 'sample', 'ks' => ['0.0120'], 'is_follow' => 0];
        $label = ['id_data_kode_analisa' => 2, 'kode_analisa' => 'H2S', 'no_urut' => '001', 'category' => '4-Udara'];
        $request = Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($input + $label));
        $controller = new InputHasilAnalisaController($request);
        self::assertSame('A1', $controller->resolveByKode($request)->getData()->no_sampel);
        $wrong = Request::create('/', 'POST', ['tgl' => '2026-01-01'] + $input + $label);
        self::assertSame(422, $controller->storeInput($wrong)->getStatusCode());

        $legacy = $this->createMock(InputParameterController::class);
        $legacy->expects(self::once())->method('addValueParamApi')->willReturnCallback(function ($received) use ($input) {
            self::assertSame($input, $received->all());
            $header = (new LingkunganHeader())->forceFill(['id' => 71, 'no_sampel' => 'A1', 'parameter' => 'H2S',
                'id_parameter' => 51, 'template_stp' => 13, 'note' => 'uji']);
            $ws = (new WsValueUdara())->forceFill(['id' => 18, 'hasil1' => '<0.05']);
            $this->db->transaction(function () use ($received, $header, $ws) {
                $this->writer->copy('spektro_uv_vis', $received, $this->order, $header, $ws);
            });
            return response()->json(['status' => 200]);
        });
        app()->instance(InputParameterController::class, $legacy);
        self::assertSame(200, $controller->storeInput($request)->getStatusCode());
        self::assertSame($input + $label, $request->all());
        $saved = HasilAnalisaUdara::sole();
        self::assertSame(2, (int) $saved->id_data_kode_analisa);
        self::assertSame('H2S', $saved->kode_analisa);
        self::assertSame('<0.05', $saved->hasil_analisa['hasil1']);
        $saved->update(['approved_tc_by' => 'TC']);
        $response = $controller->index(new Request($input + $label));
        self::assertSame(200, $response->getStatusCode(), $response->getContent());
        $rows = $response->getData()->data[0];
        self::assertSame('H2S - 001', $rows[0]->kode_lengkap);
        self::assertTrue($rows[0]->check2);
        self::assertTrue($rows[0]->check3);
        self::assertSame('uji', $rows[0]->ket);
        self::assertFalse($rows[1]->check2);
        self::assertFalse($rows[1]->check3);
    }

    /** @dataProvider methods */
    public function testCopiesOnlyExistingIndicesWithoutReformatting($method, $class, $values, $personal): void
    {
        $this->dual($method);
        $header = (new $class())->forceFill([
            'id' => 71, 'no_sampel' => 'A1', 'id_parameter' => 51, 'parameter' => 'P',
            'template_stp' => 13, 'is_approved' => 1, 'use_absorbansi' => true,
            'data_shift' => '[{"sample":"0.0000","blanko":"0.0120"}]',
        ]);
        $ws = (new WsValueUdara())->forceFill($values + ['id' => 18, 'flow' => 5]);
        $request = new Request([
            'ks' => [0, 1], 'is_follow' => '0', 'jenis_pengujian' => 'sample', 'token' => 'omit',
            'flow' => 3, 'data_shift' => [], 'Ta' => 306.1, 'tekanan_udara' => '755.4',
        ]);
        $this->db->transaction(function () use ($request, $header, $ws, $method) {
            $this->writer->copy($method, $request, $this->order, $header, $ws);
        });

        $row = HasilAnalisaUdara::sole();
        self::assertSame($values, $row->hasil_analisa);
        self::assertNull($row->id_data_kode_analisa);
        self::assertNull($row->kode_analisa);
        self::assertSame(18, $row->legacy_ws_value_udara_id);
        self::assertSame(71, $row->legacy_header_id);
        self::assertSame($personal, $row->is_personal);
        self::assertSame('sample', $row->jenis_pengujian);
        self::assertTrue($row->is_approved);
        $expected = in_array($method, ['spektro_uv_vis', 'icp'], true) ? ['ks' => [0, 1]] : [];
        self::assertSame($expected + ['is_follow' => '0'], $row->input_analis);
    }

    public static function methods(): array
    {
        return [
            ['spektro_uv_vis', LingkunganHeader::class, ['hasil1' => '<0.05', 'hasil2' => '0.0120'], false],
            ['icp', LingkunganHeader::class, ['hasil1' => null, 'hasil16' => 0, 'satuan' => 'ppm'], false],
            ['gravimetri', LingkunganHeader::class, ['hasil1' => '0', 'hasil17' => '1.20'], false],
            ['debu_personal', \App\Models\DebuPersonalHeader::class, ['hasil16' => '0.300', 'hasil17' => '0.4'], true],
            ['mikrobiologi', MicrobioHeader::class, ['hasil9' => '0.20'], false],
            ['mikrobiologi', MicrobioHeader::class, [
                'hasil10' => 2, 'hasil11' => 0, 'hasil13' => null, 'hasil14' => '<1', 'hasil19' => 15,
            ], false],
        ];
    }

    public function testSwabKeepsFormCalculationAndResultsSeparate(): void
    {
        $this->dual('swab_test');
        $request = new Request(['volume' => '0.00', 'fp' => 0, 'jumlah_pengencer' => 2,
            'jumlah_mikroba' => 4, 'luas' => 99, 'token' => 'omit']);
        $header = (new \App\Models\SwabTestHeader())->forceFill([
            'id' => 9, 'id_parameter' => 5, 'no_sampel' => 'A1', 'no_sampel_lama' => 'A0',
            'luas' => 25, 'tipe_koreksi' => '0', 'volume_shift' => '[0,2]', 'lhps' => 0,
        ]);
        $results = ['hasil10' => 0, 'hasil11' => null, 'hasil13' => '<1', 'hasil14' => '0.020',
            'hasil19' => 2, 'satuan' => 'CFU', 'nab' => 0];
        $ws = (new WsValueUdara())->forceFill(['id' => 20] + $results);
        $this->db->transaction(function () use ($request, $header, $ws) {
            $this->writer->copy('swab_test', $request, $this->order, $header, $ws, null,
                ['Ta' => 0, 'luas' => 25.5, 'token' => 'omit', 'use_absorbansi' => false]);
        });
        $row = HasilAnalisaUdara::sole();
        self::assertSame('SWAB TEST', $row->jenis_analisa);
        self::assertSame('LEGACY-SWAB-9', $row->referensi_analisa);
        self::assertSame('A0', $row->no_sampel_lama);
        self::assertFalse($row->lhps);
        self::assertSame(0, $row->tipe_koreksi);
        self::assertSame($request->except(['luas', 'token']), $row->input_analis);
        self::assertSame(['Ta' => 0, 'luas' => 25.5, 'use_absorbansi' => false,
            'volume_shift' => [0, 2]], $row->data_perhitungan);
        self::assertSame($results, $row->hasil_analisa);
    }

    public function testRetestsUseTheirOwnSourceAndDoNotForgeUdaraIds(): void
    {
        $header = ['id' => 5, 'id_parameter' => 1, 'no_sampel' => 'A1'];
        $request = new Request(['jenis_pengujian' => 'retest']);
        $this->db->transaction(function () use ($header, $request) {
            $this->dual('dust_fall');
            $this->writer->copy('dust_fall', $request, $this->order,
                (new DustFallHeader())->forceFill($header), (new WsValueLingkungan())->forceFill(['id' => 9, 'C' => '0.0000']));
            $this->dual('mikrobiologi');
            $this->writer->copy('mikrobiologi', $request, $this->order,
                (new MicrobioHeader())->forceFill($header), (new WsValueMicrobio())->forceFill(['id' => 88, 'hasil' => '12.30']));
        });

        $dust = HasilAnalisaUdara::where('legacy_header_type', 'dustfall_header')->sole();
        self::assertSame(['hasil6' => '0.0000'], $dust->hasil_analisa);
        self::assertNull($dust->legacy_ws_value_udara_id);
        self::assertSame(9, $dust->legacy_ws_value_lingkungan_id);
        $micro = HasilAnalisaUdara::where('legacy_header_type', 'microbio_header')->sole();
        self::assertSame(['hasil9' => '12.30'], $micro->hasil_analisa);
        self::assertSame('retest', $micro->jenis_pengujian);
        self::assertNull($micro->legacy_ws_value_udara_id);
        self::assertNull($micro->legacy_ws_value_lingkungan_id);
    }

    public function testDebuPersonalMatchesBothUnitsAndStoresOnlyAnalystWeights(): void
    {
        $this->dual('debu_personal');
        $this->db->unprepared("
            CREATE TABLE data_lapangan_debu_personal (no_sampel, flow, total_waktu, suhu, tekanan_udara);
            CREATE TABLE debu_personal_header (id INTEGER PRIMARY KEY, no_sampel, parameter, id_parameter,
                template_stp, note, tanggal_terima, is_active DEFAULT 1, created_by, created_at, inputan_analis);
            INSERT INTO parameter VALUES (222,'DP',5,1);
            INSERT INTO analyst_formula VALUES (222,1,'DebuPersonal');
            INSERT INTO data_lapangan_debu_personal VALUES ('A1',2,10,20,760),('A1',4,20,30,762);
            ALTER TABLE ws_value_udara ADD id_debu_personal_header;
            ALTER TABLE ws_value_udara ADD hasil16;
            ALTER TABLE ws_value_udara ADD hasil17;
            ALTER TABLE ws_value_lingkungan ADD debu_personal_header_id;
        ");
        foreach (range(0, 16) as $i) {
            if ($i !== 5) {
                $this->db->statement('ALTER TABLE ws_value_lingkungan ADD C' . ($i ?: ''));
            }
        }
        $request = new Request([
            'no_sample' => 'A1', 'parameter' => 'DP', 'id_stp' => 19,
            'b1' => 1, 'b2' => 1, 'w1' => 2, 'w2' => 2.1,
        ]);
        $controller = new InputParameterController($request);
        $stp = (object) ['category_id' => 5];
        $response = $controller->HelperDebuPersonal($request, $stp, $this->order);
        self::assertSame(200, $response->status, $response->message);
        $row = HasilAnalisaUdara::sole();
        self::assertSame(['w1' => 2, 'w2' => 2.1, 'b1' => 1, 'b2' => 1], $row->input_analis);
        self::assertSame('mg/m3', $row->hasil_analisa['satuan']);
        self::assertSame(WsValueLingkungan::sole()->C15, $row->hasil_analisa['hasil16']);
        self::assertSame(WsValueLingkungan::sole()->C16, $row->hasil_analisa['hasil17']);
        self::assertSame(401, $controller->HelperDebuPersonal($request, $stp, $this->order)->status);
        self::assertSame(1, HasilAnalisaUdara::count());
    }

    public function testMicrobiologyUsesExistingShiftAndFormulaValues(): void
    {
        $this->dual('mikrobiologi');
        $this->db->unprepared("
            CREATE TABLE detail_microbiologi (no_sampel, parameter, is_active, pengukuran, suhu, tekanan_udara, kelembapan);
            CREATE TABLE microbio_header (id INTEGER PRIMARY KEY, no_sampel, parameter, id_parameter,
                template_stp, note, tanggal_terima, is_active DEFAULT 1, created_by, created_at, volume,
                flow, durasi, data_shift, data_pershift, volume_shift);
            INSERT INTO parameter VALUES (587,'Micro',5,1);
            INSERT INTO analyst_formula VALUES (587,1,'MikroUdara');
            ALTER TABLE ws_value_udara ADD id_microbiologi_header;
            ALTER TABLE ws_value_udara ADD hasil9;
        ");
        foreach ([10, 20] as $minutes) {
            $this->db->table('detail_microbiologi')->insert([
                'no_sampel' => 'A1', 'parameter' => 'Micro', 'is_active' => 1,
                'suhu' => 24, 'tekanan_udara' => 760, 'kelembapan' => 50,
                'pengukuran' => json_encode(['Flow Rate' => 100, 'Durasi' => $minutes]),
            ]);
        }
        $request = new Request([
            'no_sample' => 'A1', 'parameter' => 'Micro', 'id_stp' => 32,
            'jumlah_coloni' => [12, 9], 'cfu' => 21, 'debit' => 100, 'waktu' => 30,
        ]);
        $response = (new InputParameterController($request))->HelperMikrobiologi(
            $request, (object) ['category_id' => 5], $this->order
        );
        self::assertSame(200, $response->status, $response->message);
        $row = HasilAnalisaUdara::sole();
        self::assertSame([
            'jumlah_coloni' => [12, 9], 'cfu' => 21, 'debit' => 100, 'waktu' => 30,
        ], $row->input_analis);
        self::assertEquals(WsValueUdara::sole()->hasil9, $row->hasil_analisa['hasil9']);
    }

    public function testSpektroUsesTheSameWsOutputInLegacyAndDual(): void
    {
        $this->db->unprepared("
            CREATE TABLE order_detail (id INTEGER PRIMARY KEY, no_sampel, is_active, tanggal_terima);
            CREATE TABLE mdl_udara (id INTEGER PRIMARY KEY, parameter_id, is_active, hasil1);
            INSERT INTO mdl_udara VALUES (1,250,1,100);
            CREATE TABLE lingkungan_header (id INTEGER PRIMARY KEY, no_sampel, parameter, id_parameter,
                template_stp, note, tanggal_terima, is_active DEFAULT 1, created_by, created_at, use_absorbansi,
                is_approved, data_shift, data_pershift);
            CREATE TABLE detail_lingkungan_kerja (no_sampel, parameter);
            CREATE TABLE detail_senyawa_volatile (no_sampel, parameter);
            ALTER TABLE detail_lingkungan_hidup ADD suhu;
            ALTER TABLE detail_lingkungan_hidup ADD tekanan_udara;
            INSERT INTO parameter VALUES (250,'H2S',5,1);
            INSERT INTO analyst_formula VALUES (250,1,'LingkunganHidupH2S');
        ");
        $fields = ['flow','durasi','tekanan_udara','suhu','k_sample','k_blanko','Qs','w1','w2','b1','b2',
            'vl','st','Vstd','V','Vu','Vs','Ta','t','a'];
        foreach (range(1, 19) as $index) {
            if ($index !== 6) {
                $fields[] = 'hasil' . $index;
            }
        }
        foreach ($fields as $field) {
            $this->db->statement("ALTER TABLE ws_value_udara ADD $field");
        }
        $stp = (object) ['name' => 'SPEKTRO UV-VIS', 'category_id' => 5];
        foreach (['A1', 'A2'] as $sample) {
            if ($sample === 'A2') {
                $this->dual('spektro_uv_vis');
            }
            $this->db->table('order_detail')->insert([
                'no_sampel' => $sample, 'is_active' => 1, 'tanggal_terima' => '2026-01-01',
            ]);
            $this->db->table('detail_lingkungan_hidup')->insert(array_fill(0, 4, [
                'no_sampel' => $sample, 'parameter' => 'H2S', 'suhu' => 25, 'tekanan_udara' => 760,
                'pengukuran' => json_encode(['Flow' => 2, 'Durasi' => '10 menit']),
            ]));
            $input = ['ks' => ['1','1','1','1'], 'kb' => ['1','1','1','1'], 'is_follow' => '0'];
            $request = new Request($input + [
                'no_sample' => $sample, 'parameter' => 'H2S', 'id_stp' => 13,
            ]);
            $response = (new InputParameterController($request))->HelperLingkungan($request, $stp, true, null, null);
            self::assertSame(200, $response->status, $response->message);
        }

        $row = HasilAnalisaUdara::sole();
        self::assertSame('A2', $row->no_sampel);
        self::assertSame('SPEKTRO UV-VIS', $row->jenis_analisa);
        self::assertFalse($row->is_approved);
        self::assertSame($input, $row->input_analis);
        $results = $row->hasil_analisa;
        self::assertSame(['Shift 1' => 0, 'Shift 2' => 0, 'Shift 3' => 0, 'Shift 4' => 0], $results['data_pershift']);
        unset($results['data_pershift']);
        $legacy = WsValueUdara::where('no_sampel', 'A1')->sole();
        $dual = WsValueUdara::where('no_sampel', 'A2')->sole();
        foreach ($results as $key => $value) {
            self::assertEquals($legacy->$key, $dual->$key);
            self::assertEquals($legacy->$key, $value);
        }
        self::assertSame('<100', $row->hasil_analisa['hasil1']);
        self::assertNull($row->legacy_ws_value_lingkungan_id);
    }

    private function subcontract(): Subkontrak
    {
        return (new Subkontrak())->forceFill([
            'id' => 17, 'no_sampel' => 'A1', 'parameter' => 'P', 'jenis_pengujian' => 'sample',
            'is_approve' => 1, 'approved_by' => 'QA', 'created_by' => 'QA',
        ]);
    }

    public function testNewSubcontractOnlyContainsCorrections(): void
    {
        $this->dual('other');
        $this->db->transaction(function () {
            $ws = WsValueUdara::create(['id_subkontrak' => 17, 'f_koreksi_1' => '0.00']);
            $this->writer->copyOther(new Request(['hp' => '0.00']), $this->order, $this->subcontract(), $ws, 77);
        });
        $row = HasilAnalisaUdara::sole();
        self::assertSame([], $row->hasil_analisa);
        self::assertSame(['hp' => '0.00'], $row->input_analis);
        self::assertSame(['f_koreksi_1' => '0.00'], $row->hasil_analisa_koreksi);
        self::assertTrue($row->is_approved);
        self::assertSame('QA', $row->approved_atasan_by);
        self::assertSame(17, $row->input_koreksi['id_subkontrak']);
    }

    public function testCorrectionOnlyTouchesMatchingResultAndRollsBackWhenMissing(): void
    {
        $this->dual('other');
        $this->db->table('ws_value_udara')->insert(['id' => 7, 'id_lingkungan_header' => 23, 'f_koreksi_1' => 12]);
        foreach ([7, 8] as $id) {
            HasilAnalisaUdara::create([
                'id_order_detail' => 12, 'id_parameter' => 77, 'no_sampel' => 'A1',
                'sumber_analisa' => 'ANALIS', 'referensi_analisa' => 'test-'.$id,
                'legacy_header_type' => 'lingkungan_header', 'legacy_header_id' => 23,
                'legacy_ws_value_udara_id' => $id, 'input_analis' => [], 'hasil_analisa' => ['hasil1' => '0.500'],
            ]);
        }

        $save = function ($value, $parameter) {
            $this->db->transaction(function () use ($value, $parameter) {
                $ws = WsValueUdara::findOrFail(7);
                $ws->f_koreksi_1 = $value;
                $ws->save();
                $this->writer->copyOther(new Request(['hp' => $value]), $this->order, $this->subcontract(), $ws, $parameter);
            });
        };
        $save(0, 77);
        $row = HasilAnalisaUdara::where('legacy_ws_value_udara_id', 7)->sole();
        self::assertSame(0, $row->hasil_analisa_koreksi['f_koreksi_1']);
        self::assertSame(['hasil1' => '0.500'], $row->hasil_analisa);
        self::assertNull(HasilAnalisaUdara::where('legacy_ws_value_udara_id', 8)->sole()->hasil_analisa_koreksi);
        try {
            $save(90, 78);
            self::fail('Missing pair should roll back the WS update.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Gagal menyimpan salinan', $e->getMessage());
        }
        self::assertSame(0, WsValueUdara::findOrFail(7)->f_koreksi_1);
    }
}
