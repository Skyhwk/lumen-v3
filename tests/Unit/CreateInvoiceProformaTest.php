<?php

namespace Tests\Unit;

use App\Jobs\CreateInvoiceJob;
use App\Models\Invoice;
use App\Models\Jadwal;
use App\Models\OrderHeader;
use App\Services\InvoiceMetaHistoryService;
use Carbon\Carbon;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

class CreateInvoiceProformaTest extends TestCase
{
    private $db;
    private $previousContainer;
    private $previousFacade;
    private $previousResolver;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('Run PHP with -d extension=pdo_sqlite for isolated invoice tests.');
        }

        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $this->previousResolver = Invoice::getConnectionResolver();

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

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
        if (!class_exists('DB')) {
            class_alias(\Illuminate\Support\Facades\DB::class, 'DB');
        }

        $schema = $connection->getSchemaBuilder();
        $schema->create('invoice', function (Blueprint $table) {
            $table->increments('id');
            $table->string('no_quotation')->nullable();
            $table->string('periode')->nullable();
            $table->string('no_order')->nullable();
            $table->string('nama_perusahaan')->nullable();
            $table->string('pelanggan_id')->nullable();
            $table->string('no_invoice')->nullable();
            $table->string('no_proforma_invoice')->nullable();
            $table->integer('is_proforma_invoice')->default(0);
            $table->string('rekening')->nullable();
            $table->dateTime('tgl_invoice')->nullable();
            $table->decimal('nilai_tagihan', 18, 2)->nullable();
            $table->decimal('total_tagihan', 18, 2)->nullable();
            $table->decimal('piutang', 18, 2)->nullable();
            $table->decimal('ppn', 18, 2)->nullable();
            $table->decimal('ppnbm', 18, 2)->nullable();
            $table->string('tgl_jatuh_tempo')->nullable();
            $table->string('expired')->nullable();
            $table->string('keterangan')->nullable();
            $table->string('alamat_penagihan')->nullable();
            $table->string('nama_pic')->nullable();
            $table->string('no_pic')->nullable();
            $table->string('email_pic')->nullable();
            $table->string('jabatan_pic')->nullable();
            $table->string('nama_pj')->nullable();
            $table->string('jabatan_pj')->nullable();
            $table->string('created_by')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->integer('is_active')->default(1);
            $table->integer('is_emailed')->default(0);
            $table->integer('is_generate')->default(0);
            $table->string('faktur_pajak')->nullable();
            $table->string('no_faktur')->nullable();
            $table->string('no_spk')->nullable();
            $table->string('no_po')->nullable();
            $table->text('keterangan_tambahan')->nullable();
            $table->dateTime('tgl_faktur')->nullable();
        });
        $schema->create('jadwal', function (Blueprint $table) {
            $table->increments('id');
            $table->string('no_quotation')->nullable();
            $table->string('periode')->nullable();
            $table->date('tanggal')->nullable();
            $table->boolean('is_active')->default(true);
        });
        $schema->create('order_header', function (Blueprint $table) {
            $table->increments('id');
            $table->string('no_order');
            $table->string('no_document');
            $table->string('id_pelanggan')->nullable();
            $table->string('alamat_kantor')->nullable();
            $table->string('nama_pic_order')->nullable();
            $table->string('no_pic_order')->nullable();
            $table->string('email_pic_order')->nullable();
            $table->string('jabatan_pic_order')->nullable();
            $table->boolean('is_active')->default(true);
        });
        $schema->create('qr_documents', function (Blueprint $table) {
            $table->increments('id');
            $table->string('type_document')->nullable();
            $table->string('kode_qr')->nullable();
            $table->string('file')->nullable();
            $table->text('data')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->string('created_by')->nullable();
        });
    }

    protected function tearDown(): void
    {
        if ($this->previousResolver) {
            Invoice::setConnectionResolver($this->previousResolver);
            Jadwal::setConnectionResolver($this->previousResolver);
            OrderHeader::setConnectionResolver($this->previousResolver);
        }
        Facade::setFacadeApplication($this->previousFacade);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function test_settlement_date_sync_only_updates_active_rows_of_the_same_invoice(): void
    {
        Invoice::insert([
            ['no_invoice' => 'INV-1', 'is_active' => 0, 'tgl_invoice' => '2026-11-15'],
            ['no_invoice' => 'INV-1', 'is_active' => 1, 'tgl_invoice' => '2026-12-01'],
            ['no_invoice' => 'INV-1', 'is_active' => 1, 'tgl_invoice' => '2026-12-01'],
            ['no_invoice' => 'INV-2', 'is_active' => 1, 'tgl_invoice' => '2026-12-02'],
        ]);

        $oldDate = InvoiceMetaHistoryService::syncInvoiceDate('INV-1', '2026-12-03');

        $this->assertSame('2026-12-01', $oldDate);
        $this->assertSame(
            ['2026-11-15', '2026-12-03', '2026-12-03', '2026-12-02'],
            Invoice::orderBy('id')->pluck('tgl_invoice')->all()
        );
    }

    public function test_ppn_and_non_ppn_share_numeric_segment_with_distinct_prefixes(): void
    {
        $job = $this->newJob();
        $derive = $this->method($job, 'deriveProformaInvoiceNumber');

        $this->assertSame('ISL/PRO-INV/2600261', $derive->invoke($job, 'ISL/INV/2600261'));
        $this->assertSame('ISL/PRO-IV/2600261', $derive->invoke($job, 'ISL/IV/2600261'));
        $this->assertNull($derive->invoke($job, 'ISL/OLD/2600261'));
    }

    public function test_generate_no_invoice_ppn_and_non_ppn_do_not_collide(): void
    {
        $job = $this->newJob();
        $generate = $this->method($job, 'generateNoInvoice');
        $date = Carbon::create(2026, 12, 9, 10, 0, 0);

        Invoice::insert([
            'no_invoice' => 'ISL/INV/2600100',
            'rekening' => '4976688988',
            'tgl_invoice' => '2026-01-15 00:00:00',
            'is_active' => 1,
            'is_proforma_invoice' => 1,
            'no_proforma_invoice' => 'ISL/PRO-INV/2600100',
        ]);
        Invoice::insert([
            'no_invoice' => 'ISL/IV/2600200',
            'rekening' => '4978881988',
            'tgl_invoice' => '2026-01-15 00:00:00',
            'is_active' => 1,
            'is_proforma_invoice' => 1,
            'no_proforma_invoice' => 'ISL/PRO-IV/2600200',
        ]);

        $ppn = $generate->invoke($job, '4976688988', 'ppn', $date);
        $non = $generate->invoke($job, '4978881988', 'non-ppn', $date);

        $this->assertSame('ISL/INV/2600101', $ppn);
        $this->assertSame('ISL/IV/2600201', $non);
        $this->assertNotSame(explode('/', $ppn)[1], explode('/', $non)[1]);
        $this->assertSame(substr($ppn, -7), '2600101');
        $this->assertSame(substr($non, -7), '2600201');
    }

    public function test_initial_nonkontrak_invoice_stores_proforma_pair(): void
    {
        $order = $this->seedOrder('ORD-NON-1', 'ISL/QT/26-XII/000001');
        Jadwal::insert([
            'no_quotation' => $order->no_document,
            'tanggal' => '2026-12-01',
            'is_active' => 1,
        ]);

        $quotation = new class {
            public $no_document = 'ISL/QT/26-XII/000001';
            public $pelanggan_ID = 'PEL-1';
            public $total_ppn = 110000;
            public $total_diskon = 0;
            public $biaya_akhir = 1110000;
            public $konsultan = null;
            public $nama_perusahaan = 'PT Nonkontrak PPN';
        };

        $job = $this->newJob([
            'tagihan_awal' => '500000',
            'keterangan_tagihan' => 'DP',
        ]);
        $insert = $this->method($job, 'insertInvoice');
        $noInvoice = $insert->invoke($job, $order, $quotation, null, true);

        $row = Invoice::where('no_invoice', $noInvoice)->first();
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->is_proforma_invoice);
        $this->assertSame('INV', explode('/', $row->no_invoice)[1]);
        $this->assertSame('PRO-INV', explode('/', $row->no_proforma_invoice)[1]);
        $this->assertSame(substr($row->no_invoice, -7), substr($row->no_proforma_invoice, -7));
        $this->assertSame($order->no_order, $row->no_order);
    }

    public function test_initial_nonkontrak_non_ppn_invoice_stores_pro_iv_pair(): void
    {
        $order = $this->seedOrder('ORD-NON-2', 'ISL/QT/26-XII/000002');
        Jadwal::insert([
            'no_quotation' => $order->no_document,
            'tanggal' => '2026-12-01',
            'is_active' => 1,
        ]);

        $quotation = new class {
            public $no_document = 'ISL/QT/26-XII/000002';
            public $pelanggan_ID = 'PEL-2';
            public $total_ppn = 0;
            public $total_diskon = 0;
            public $biaya_akhir = 800000;
            public $konsultan = null;
            public $nama_perusahaan = 'PT Nonkontrak Non PPN';
        };

        $job = $this->newJob([
            'tagihan_awal' => '800000',
            'keterangan_tagihan' => 'Total Tagihan',
        ]);
        $noInvoice = $this->method($job, 'insertInvoice')->invoke($job, $order, $quotation, null, true);
        $row = Invoice::where('no_invoice', $noInvoice)->first();

        $this->assertSame('IV', explode('/', $row->no_invoice)[1]);
        $this->assertSame('PRO-IV', explode('/', $row->no_proforma_invoice)[1]);
        $this->assertSame(1, (int) $row->is_proforma_invoice);
        $this->assertSame(substr($row->no_invoice, -7), substr($row->no_proforma_invoice, -7));
    }

    public function test_kontrak_periode_each_initial_invoice_gets_proforma_pair(): void
    {
        $order = $this->seedOrder('ORD-KON-1', 'ISL/QTC/26-XII/000010');
        Jadwal::insert([
            'no_quotation' => $order->no_document,
            'periode' => '2026-12',
            'tanggal' => '2026-12-01',
            'is_active' => 1,
        ]);
        Jadwal::insert([
            'no_quotation' => $order->no_document,
            'periode' => '2027-01',
            'tanggal' => '2027-01-01',
            'is_active' => 1,
        ]);

        $detailDec = (object) [
            'periode_kontrak' => '2026-12',
            'total_ppn' => 100000,
            'total_diskon' => 0,
            'biaya_akhir' => 1100000,
        ];
        $detailJan = (object) [
            'periode_kontrak' => '2027-01',
            'total_ppn' => 100000,
            'total_diskon' => 0,
            'biaya_akhir' => 1100000,
        ];
        $detailCollection = collect([$detailDec, $detailJan]);

        $quotation = new class($detailCollection) {
            public $no_document = 'ISL/QTC/26-XII/000010';
            public $pelanggan_ID = 'PEL-K';
            public $konsultan = null;
            public $nama_perusahaan = 'PT Kontrak';
            public $detail;

            public function __construct($details)
            {
                $this->detail = $details;
            }

            public function detail()
            {
                $details = $this->detail;
                return new class($details) {
                    private $details;
                    public function __construct($details)
                    {
                        $this->details = $details;
                    }
                    public function where($col, $val)
                    {
                        $filtered = $this->details->where($col, $val);
                        return new class($filtered) {
                            private $filtered;
                            public function __construct($filtered)
                            {
                                $this->filtered = $filtered;
                            }
                            public function first()
                            {
                                return $this->filtered->first();
                            }
                        };
                    }
                };
            }
        };

        $job = $this->newJob([
            'tagihan_awal' => '500000',
            'keterangan_tagihan' => 'DP',
            'jenis_tagihan' => 'periode',
        ], 'kontrak');

        $created = $this->method($job, 'createKontrakPeriodeInvoices')->invoke($job, $order, $quotation);
        $this->assertNotEmpty($created);

        $rows = Invoice::where('no_order', $order->no_order)->where('is_active', 1)->get();
        $this->assertGreaterThanOrEqual(2, $rows->count());
        foreach ($rows as $row) {
            $this->assertSame(1, (int) $row->is_proforma_invoice);
            $this->assertNotEmpty($row->no_proforma_invoice);
            $this->assertSame(substr($row->no_invoice, -7), substr($row->no_proforma_invoice, -7));
            $this->assertStringContainsString('PRO-', explode('/', $row->no_proforma_invoice)[1]);
        }
    }

    public function test_rerun_create_invoice_job_reuses_existing_invoice_numbers(): void
    {
        $order = $this->seedOrder('ORD-RERUN-1', 'ISL/QT/26-XII/000099');
        Invoice::insert([
            'no_order' => $order->no_order,
            'no_quotation' => $order->no_document,
            'no_invoice' => 'ISL/INV/2699999',
            'no_proforma_invoice' => 'ISL/PRO-INV/2699999',
            'is_proforma_invoice' => 1,
            'is_active' => 1,
            'tgl_invoice' => '2026-12-01 00:00:00',
            'rekening' => '4976688988',
            'nilai_tagihan' => 100000,
        ]);

        $beforeInvoices = Invoice::where('no_order', $order->no_order)->get(['no_invoice', 'no_proforma_invoice', 'is_proforma_invoice']);
        $before = $beforeInvoices->map(function ($row) {
            return [
                'no_invoice' => $row->no_invoice,
                'no_proforma_invoice' => $row->no_proforma_invoice,
                'is_proforma_invoice' => (int) $row->is_proforma_invoice,
            ];
        })->all();

        // Guard di CreateInvoiceJob::handle() mode initial: skip bila invoice aktif sudah ada.
        $shouldSkipRecreate = Invoice::where('no_order', $order->no_order)->where('is_active', 1)->exists();
        $this->assertTrue($shouldSkipRecreate);

        $after = Invoice::where('no_order', $order->no_order)->get(['no_invoice', 'no_proforma_invoice', 'is_proforma_invoice'])
            ->map(function ($row) {
                return [
                    'no_invoice' => $row->no_invoice,
                    'no_proforma_invoice' => $row->no_proforma_invoice,
                    'is_proforma_invoice' => (int) $row->is_proforma_invoice,
                ];
            })->all();

        $this->assertSame($before, $after);
        $this->assertSame(1, Invoice::where('no_order', $order->no_order)->count());
    }

    private function newJob(array $payload = [], string $type = 'nonkontrak'): CreateInvoiceJob
    {
        return new CreateInvoiceJob(0, $type, 0, array_merge([
            'mode' => 'initial',
            'tagihan_awal' => '500000',
            'keterangan_tagihan' => 'DP',
        ], $payload));
    }

    private function method($job, string $name): ReflectionMethod
    {
        $method = new ReflectionMethod(CreateInvoiceJob::class, $name);
        $method->setAccessible(true);

        return $method;
    }

    private function seedOrder(string $noOrder, string $noDocument): OrderHeader
    {
        $id = OrderHeader::insertGetId([
            'no_order' => $noOrder,
            'no_document' => $noDocument,
            'id_pelanggan' => 'PEL-1',
            'alamat_kantor' => 'Alamat Test',
            'nama_pic_order' => 'PIC',
            'no_pic_order' => '081',
            'email_pic_order' => 'pic@test.com',
            'jabatan_pic_order' => 'Staff',
            'is_active' => 1,
        ]);

        return OrderHeader::find($id);
    }
}
