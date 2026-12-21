<?php

namespace Tests\Unit;

use App\Models\DataKodeAnalisa;
use App\Models\HargaParameter;
use App\Models\MasterTemplateKodeAnalisa;
use App\Models\OrderDetail;
use App\Models\Parameter;
use App\Services\KodeAnalisaService;
use Carbon\Carbon;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class KodeAnalisaServiceTest extends TestCase
{
    private $db;
    private $service;
    private $previousContainer;
    private $previousFacade;
    private $previousResolver;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('Run PHP with -d extension=pdo_sqlite for isolated Kode Analisa tests.');
        }

        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $this->previousResolver = OrderDetail::getConnectionResolver();

        $container = new Container();
        Container::setInstance($container);
        $container->instance('config', new Repository(['database.default' => 'mysql']));

        $this->db = new Manager($container);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'mysql');
        $this->db->getDatabaseManager()->setDefaultConnection('mysql');
        $this->db->bootEloquent();
        $connection = $this->db->getConnection('mysql');
        $connection->getPdo();
        $connection->setDatabaseName('main');
        $container->instance('db', $this->db->getDatabaseManager());
        $container->bind('db.schema', function () use ($connection) {
            return $connection->getSchemaBuilder();
        });
        $container->instance('validator', new Factory(new Translator(new ArrayLoader(), 'en'), $container));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        if (!class_exists('DB')) {
            class_alias(\Illuminate\Support\Facades\DB::class, 'DB');
        }

        $schema = $connection->getSchemaBuilder();
        $schema->create('order_detail', function (Blueprint $table) {
            $table->increments('id');
            $table->string('no_sampel')->nullable();
            $table->string('kategori_1')->nullable();
            $table->string('kategori_2')->nullable();
            $table->text('parameter')->nullable();
            $table->text('persiapan')->nullable();
            $table->boolean('is_active')->default(true);
        });
        $schema->create('parameter', function (Blueprint $table) {
            $table->increments('id');
            $table->string('nama_lab')->nullable();
            $table->boolean('is_active')->default(true);
        });
        $schema->create('master_harga_parameter', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('id_parameter')->nullable();
            $table->string('nama_parameter')->nullable();
            $table->string('regen')->nullable();
            $table->string('volume')->nullable();
            $table->date('tanggal_berlaku')->nullable();
            $table->boolean('is_active')->default(true);
        });
        $schema->create('master_template_kode_analisa', function (Blueprint $table) {
            $table->increments('id');
            $table->string('kode_analisa', 10);
            $table->string('nama_kategori')->nullable();
            $table->text('nama_parameter')->nullable();
            $table->text('keterangan')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('deleted_at')->nullable();
        });
        $schema->create('data_kode_analisa', function (Blueprint $table) {
            $table->increments('id');
            $table->string('no_sampel', 100);
            $table->string('jenis_botol', 100);
            $table->unsignedInteger('id_parameter');
            $table->string('nama_parameter', 255);
            $table->string('kode_analisa', 10);
            $table->string('no_urut', 10);
            $table->date('tanggal_scanned');
            $table->timestamps();
            $table->unique(['no_sampel', 'jenis_botol', 'id_parameter']);
            $table->unique(['kode_analisa', 'tanggal_scanned', 'no_urut']);
        });
        $schema->create('job_task', function (Blueprint $table) {
            $table->increments('id');
            $table->string('job');
            $table->string('status');
            $table->string('no_document');
            $table->timestamp('timestamp');
        });

        $migration = require __DIR__ . '/../../database/migrations/2026_12_07_090000_add_scanned_by_to_data_kode_analisa.php';
        $migration->up();

        $this->service = new KodeAnalisaService();
        Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if ($this->previousResolver) {
            OrderDetail::setConnectionResolver($this->previousResolver);
        }
        Container::setInstance($this->previousContainer);
        Facade::setFacadeApplication($this->previousFacade);
        Facade::clearResolvedInstances();
        parent::tearDown();
    }

    private function seedSample(string $noSampel, array $params, array $botolTypes, array $templates): void
    {
        $paramStrings = [];
        foreach ($params as $p) {
            Parameter::create(['id' => $p['id'], 'nama_lab' => $p['nama_lab'], 'is_active' => true]);
            HargaParameter::create([
                'id_parameter' => $p['id'],
                'nama_parameter' => $p['nama_lab'],
                'regen' => $p['regen'],
                'volume' => '100',
                'tanggal_berlaku' => '2026-01-01',
                'is_active' => true,
            ]);
            $paramStrings[] = $p['id'] . ';' . $p['nama_lab'];
        }

        $persiapan = [];
        foreach ($botolTypes as $type) {
            $persiapan[] = ['type_botol' => $type, 'koding' => 'K' . $type, 'disiapkan' => 1];
        }

        OrderDetail::create([
            'no_sampel' => $noSampel,
            'kategori_1' => '1-Air',
            'kategori_2' => '1-Air',
            'parameter' => json_encode($paramStrings),
            'persiapan' => json_encode($persiapan),
            'is_active' => true,
        ]);

        foreach ($templates as $tpl) {
            MasterTemplateKodeAnalisa::create([
                'kode_analisa' => $tpl['kode'],
                'nama_kategori' => 'Air',
                'nama_parameter' => json_encode($tpl['params']),
            ]);
        }
    }

    public function testScanCreatesRowsMatchingBotolAndParameter(): void
    {
        $this->seedSample('ORD001/01', [
            ['id' => 10, 'nama_lab' => 'pH', 'regen' => 'ORI'],
            ['id' => 11, 'nama_lab' => 'BOD', 'regen' => 'H2SO4'],
            ['id' => 12, 'nama_lab' => 'COD', 'regen' => 'H2SO4'],
        ], ['ORI', 'H2SO4'], [
            ['kode' => 'PH1', 'params' => ['10;pH']],
            ['kode' => 'ORG', 'params' => ['11;BOD', '12;COD']],
        ]);

        $rows = $this->service->recordForSample('ORD001/01', '2026-12-02');
        $this->assertCount(3, $rows);
        $this->assertSame(3, DataKodeAnalisa::where('no_sampel', 'ORD001/01')->count());

        $ph = DataKodeAnalisa::where('no_sampel', 'ORD001/01')->where('id_parameter', 10)->first();
        $this->assertSame('ORI', $ph->jenis_botol);
        $this->assertSame('pH', $ph->nama_parameter);
        $this->assertSame('PH1', $ph->kode_analisa);

        $bod = DataKodeAnalisa::where('no_sampel', 'ORD001/01')->where('id_parameter', 11)->first();
        $this->assertSame('H2SO4', $bod->jenis_botol);
        $this->assertSame('ORG', $bod->kode_analisa);
        $this->assertSame(['001', '002', '003'], $rows->pluck('no_urut')->all());
    }

    public function testDifferentCodesShareDailySequenceAndNextDayResets(): void
    {
        $this->seedSample('ORD002/01', [
            ['id' => 21, 'nama_lab' => 'Ag', 'regen' => 'ORI'],
        ], ['ORI'], [
            ['kode' => 'AG1', 'params' => ['21;Ag']],
        ]);
        $this->seedSample('ORD002/02', [
            ['id' => 22, 'nama_lab' => 'Ag2', 'regen' => 'ORI'],
        ], ['ORI'], [
            ['kode' => 'AG2', 'params' => ['22;Ag2']],
        ]);

        $a = $this->service->recordForSample('ORD002/01', '2026-12-02')->first();
        $b = $this->service->recordForSample('ORD002/02', '2026-12-02')->first();
        $this->assertSame('001', $a->no_urut);
        $this->assertSame('002', $b->no_urut);

        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'Asia/Jakarta'));
        $c = $this->service->recordForSample('ORD002/01', '2026-12-03')->first();
        // same sample already has row — idempotent, keeps old tanggal/urut
        $this->assertSame('001', $c->no_urut);
        $this->assertSame('2026-12-02', $c->tanggal_scanned);

        // new sample next day starts 001
        OrderDetail::create([
            'no_sampel' => 'ORD002/03',
            'kategori_1' => '1-Air',
            'kategori_2' => '1-Air',
            'parameter' => json_encode(['21;Ag']),
            'persiapan' => json_encode([['type_botol' => 'ORI', 'koding' => 'KX', 'disiapkan' => 1]]),
            'is_active' => true,
        ]);
        Parameter::firstOrCreate(['id' => 21], ['nama_lab' => 'Ag', 'is_active' => true]);
        $d = $this->service->recordForSample('ORD002/03', '2026-12-03')->first();
        $this->assertSame('001', $d->no_urut);
        $this->assertSame('2026-12-03', $d->tanggal_scanned);
    }

    public function testScanThenSubmitAndRepeatAreIdempotent(): void
    {
        $this->seedSample('ORD003/01', [
            ['id' => 31, 'nama_lab' => 'pH', 'regen' => 'ORI'],
            ['id' => 32, 'nama_lab' => 'BOD', 'regen' => 'H2SO4'],
        ], ['ORI', 'H2SO4'], [
            ['kode' => 'AAA', 'params' => ['31;pH']],
            ['kode' => 'BBB', 'params' => ['32;BOD']],
        ]);

        $first = $this->service->recordForSample('ORD003/01');
        $second = $this->service->recordForSample('ORD003/01');
        $third = $this->service->recordForSample('ORD003/01');

        $this->assertCount(2, $first);
        $this->assertSame(2, DataKodeAnalisa::where('no_sampel', 'ORD003/01')->count());
        $this->assertEquals(
            $first->pluck('id')->sort()->values()->all(),
            $third->pluck('id')->sort()->values()->all()
        );
        $this->assertEquals(
            $first->pluck('no_urut')->sort()->values()->all(),
            $second->pluck('no_urut')->sort()->values()->all()
        );
    }

    public function testQueuedRecordSavesOriginalScanner(): void
    {
        $this->seedSample('ORD007/01', [
            ['id' => 71, 'nama_lab' => 'pH', 'regen' => 'ORI'],
        ], ['ORI'], [['kode' => 'PHX', 'params' => ['71;pH']]]);

        Log::swap(new NullLogger());
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects($this->once())->method('dispatch')->willReturnCallback(function ($job) {
            unserialize(serialize($job))->handle();
        });
        Container::getInstance()->instance(Dispatcher::class, $dispatcher);

        $this->service->dispatchRecordForSample('ORD007/01', '2026-12-02', 'verifikasi_lab_submit', 'Petugas Lab');
        $this->service->recordForSample('ORD007/01', '2026-12-02', 'Petugas Lain');

        $row = DataKodeAnalisa::where('no_sampel', 'ORD007/01')->sole();
        $this->assertSame('Petugas Lab', $row->scanned_by);
    }

    public function testMissingTemplateIsRecordedAsNaInTheDailySequence(): void
    {
        $this->seedSample('ORD004/01', [
            ['id' => 41, 'nama_lab' => 'pH', 'regen' => 'ORI'],
            ['id' => 42, 'nama_lab' => 'Missing', 'regen' => 'H2SO4'],
        ], ['ORI', 'H2SO4'], [
            ['kode' => 'PHX', 'params' => ['41;pH']],
        ]);

        $this->service->validateForSample('ORD004/01');
        $this->assertSame(0, DataKodeAnalisa::where('no_sampel', 'ORD004/01')->count());

        $rows = $this->service->recordForSample('ORD004/01', '2026-12-02');
        $this->assertSame(['PHX', 'N/A'], $rows->pluck('kode_analisa')->all());
        $this->assertSame(['001', '002'], $rows->pluck('no_urut')->all());
        $this->assertSame('N/A002', $this->service->resolveKodeLengkap('ORD004/01', 42));
    }

    public function testDailySequenceUsesNumericMaximumOfExistingCodes(): void
    {
        foreach (['OLD1' => '999', 'OLD2' => '1000'] as $code => $number) {
            DataKodeAnalisa::create([
                'no_sampel' => 'LEGACY-' . $code,
                'jenis_botol' => 'ORI',
                'id_parameter' => 1,
                'nama_parameter' => 'Legacy',
                'kode_analisa' => $code,
                'no_urut' => $number,
                'tanggal_scanned' => '2026-12-02',
            ]);
        }

        $this->seedSample('ORD006/01', [
            ['id' => 61, 'nama_lab' => 'pH', 'regen' => 'ORI'],
        ], ['ORI'], [['kode' => 'PHX', 'params' => ['61;pH']]]);

        $row = $this->service->recordForSample('ORD006/01', '2026-12-02')->first();
        $this->assertSame('1001', $row->no_urut);
    }

    public function testResolveMatchesSampleBotolAndParameterIncludingDualBotol(): void
    {
        DataKodeAnalisa::create([
            'no_sampel' => 'ORD005/01',
            'jenis_botol' => 'ORI',
            'id_parameter' => 51,
            'nama_parameter' => 'Dual',
            'kode_analisa' => 'DU1',
            'no_urut' => '001',
            'tanggal_scanned' => '2026-12-02',
        ]);
        DataKodeAnalisa::create([
            'no_sampel' => 'ORD005/01',
            'jenis_botol' => 'H2SO4',
            'id_parameter' => 51,
            'nama_parameter' => 'Dual',
            'kode_analisa' => 'DU1',
            'no_urut' => '002',
            'tanggal_scanned' => '2026-12-02',
        ]);

        $byBotol = $this->service->resolveKodeLengkap('ORD005/01', 51, 'ORI');
        $this->assertSame('DU1001', $byBotol);

        $all = $this->service->resolveKodeLengkap('ORD005/01', 51);
        $this->assertStringContainsString('DU1001 (ORI)', $all);
        $this->assertStringContainsString('DU1002 (H2SO4)', $all);
    }
}
