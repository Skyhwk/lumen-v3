<?php

namespace Tests\Unit;

use App\Http\Controllers\api\LhpManualController;
use App\Jobs\CombineLHPJob;
use Carbon\Carbon;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Laravel\Lumen\Application;
use Laravel\Lumen\Testing\TestCase;
use Mockery;
use Yajra\DataTables\DataTablesServiceProvider;

class LhpManualRevisionTest extends TestCase
{
    private $root;
    private $target;
    private $bus;

    public function createApplication()
    {
        $this->root = sys_get_temp_dir() . '/lhp-test-' . bin2hex(random_bytes(8));
        $app = new Application($this->root);
        $app->withFacades();
        $app->withEloquent();
        $app->register(DataTablesServiceProvider::class);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
        return $app;
    }

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('Enable pdo_sqlite to run LHP tests.');
        }
        parent::setUp();
        $this->bus = Mockery::mock(Dispatcher::class);
        $this->app->instance(Dispatcher::class, $this->bus);
        mkdir(public_path('dokumen/LHP_DOWNLOAD'), 0755, true);
        mkdir(public_path('qr_documents'));
        $this->target = public_path('dokumen/LHP_DOWNLOAD/LHP-TEST-1.pdf');
        file_put_contents($this->target, 'original');
        file_put_contents(public_path('qr_documents/LHP_TEST_1.svg'),
            '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20"><rect width="20" height="20"/></svg>');
        $pdf = new \TCPDF();
        $pdf->AddPage();
        $pdf->Write(5, 'PDF pengganti');
        $pdf->Output($this->root . '/input.pdf', 'F');

        DB::statement('CREATE TABLE lhp_manual (id INTEGER PRIMARY KEY, no_lhp TEXT, no_order TEXT, is_active INTEGER,
            deleted_at TEXT, file_lhp TEXT, file_qr TEXT, tanggal_lhp TEXT, updated_at TEXT, updated_by TEXT,
            is_approved INTEGER, approved_by TEXT, approved_at TEXT)');
        DB::statement("INSERT INTO lhp_manual VALUES (1, 'TEST/1', 'ORDER', 1, NULL, 'LHP-TEST-1.pdf', 'LHP_TEST_1',
            '2026-01-01', '2026-01-02 12:00:00', 'A', 1, 'A', '2026-01-02 12:00:00')");
        DB::statement('CREATE TABLE order_detail (cfr TEXT, no_order TEXT, is_active INTEGER, periode TEXT,
            is_approve INTEGER, status INTEGER, approved_by TEXT, approved_at TEXT)');
        DB::statement("INSERT INTO order_detail VALUES ('TEST/1', 'ORDER', 1, '2026-01', 1, 3, 'A', '2026-01-02 12:00:00')");
        DB::statement('CREATE TABLE link_lhp (no_order TEXT, periode TEXT)');
        DB::statement('CREATE TABLE qr_documents (file TEXT, type_document TEXT, id_document INTEGER)');
        DB::statement('CREATE TABLE history_app_reject (no_lhp TEXT, kategori_2 TEXT, kategori_3 TEXT, menu TEXT,
            status TEXT, approved_by TEXT, approved_at TEXT)');
    }

    protected function tearDown(): void
    {
        if ($this->root) {
            (new Filesystem())->deleteDirectory($this->root);
        }
        parent::tearDown();
    }

    private function submit($action = 'revisePdf', $overrides = [], $access = ['update'])
    {
        $fields = $overrides + [
            'id' => 1, 'no_lhp' => 'TEST/1', 'qr_file' => 'LHP_TEST_1',
            'document_version' => Carbon::parse('2026-01-02 12:00:00')->getTimestamp(),
            'tanggal_lhp' => '2026-01-31',
            'overlays' => '[[{"type":"qr","xPercent":50,"yPercent":50,"wPercent":8,"hPercent":8}]]',
        ];
        $file = new UploadedFile($this->root . '/input.pdf', 'new.pdf', 'application/pdf', null, true);
        $request = Request::create('/', 'POST', $fields, [], ['pdfs' => [$file]]);
        $request->attributes->set('user', (object) [
            'karyawan' => (object) ['nama_lengkap' => 'B', 'id' => 2, 'id_cabang' => 1,
                'id_department' => 1, 'grade' => '', 'privilage_cabang' => '[]'],
            'akses' => (object) ['is_active' => true, 'akses' => [['name' => 'LHP_Manual', 'parent' => 'Laporan', 'access' => $access]]],
        ]);
        return (new LhpManualController($request))->$action($request);
    }

    public function testIndexProvidesDocumentVersion(): void
    {
        $request = Request::create('/', 'POST', ['draw' => 1, 'start' => 0, 'length' => 25]);
        $this->app->instance('request', $request);
        $response = (new LhpManualController($request))->index();
        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertEquals(Carbon::parse('2026-01-02 12:00:00')->getTimestamp(), $response->getData()->data[0]->document_version);
    }

    public function testRevisionArchivesOldPdfWithoutApprovingAgainAndRejectsStaleEditor(): void
    {
        DB::table('link_lhp')->insert(['no_order' => 'ORDER', 'periode' => '2026-01']);
        $this->bus->shouldReceive('dispatch')->once()->with(Mockery::on(function ($job) {
            return $job instanceof CombineLHPJob && DB::transactionLevel() === 0;
        }));
        $order = DB::table('order_detail')->first();
        $original = DB::table('lhp_manual')->first();
        $response = $this->submit();
        $this->assertSame(200, $response->status(), $response->getContent());
        $this->assertNull($response->getData()->warning);
        $this->assertStringStartsWith('%PDF-', file_get_contents($this->target));
        $archives = glob(storage_path('app/lhp-manual/1/*.pdf'));
        $this->assertCount(1, $archives);
        $this->assertSame('original', file_get_contents($archives[0]));
        $updated = DB::table('lhp_manual')->first();
        $this->assertSame('B', $updated->updated_by);
        $this->assertNotSame($original->updated_at, $updated->updated_at);
        unset($original->updated_by, $original->updated_at, $updated->updated_by, $updated->updated_at);
        $this->assertEquals($original, $updated);
        $this->assertEquals($order, DB::table('order_detail')->first());
        $this->assertSame(0, DB::table('history_app_reject')->count());
        $this->assertSame(409, $this->submit()->status());
        $this->assertCount(1, glob(storage_path('app/lhp-manual/1/*.pdf')));
    }

    public function testCreatePermissionAndNormalSubmitCannotReplacePdf(): void
    {
        $this->assertSame(403, $this->submit('revisePdf', [], ['create'])->status());
        $this->assertSame(409, $this->submit('savePdf')->status());
        $this->assertSame(409, $this->submit('revisePdf', ['id' => 2])->status());
        copy(public_path('qr_documents/LHP_TEST_1.svg'), public_path('qr_documents/OTHER.svg'));
        $this->assertSame(409, $this->submit('revisePdf', ['qr_file' => 'OTHER'])->status());
        DB::table('lhp_manual')->update(['is_active' => 0]);
        $this->assertSame(404, $this->submit()->status());
        $this->assertSame('original', file_get_contents($this->target));
    }

    public function testInvalidPdfDoesNotReplaceOriginal(): void
    {
        file_put_contents($this->root . '/input.pdf', 'not a PDF');
        $this->assertSame(422, $this->submit()->status());
        $this->assertSame('original', file_get_contents($this->target));
    }

    public function testRevisionFailureRollsBackAndCleansTemporaryFiles(): void
    {
        mkdir(storage_path('app'), 0755, true);
        file_put_contents(storage_path('app/lhp-manual'), 'unavailable');
        $this->assertSame(500, $this->submit()->status());
        $this->assertSame('original', file_get_contents($this->target));
        $this->assertSame('A', DB::table('lhp_manual')->value('updated_by'));
        $this->assertSame(0, DB::transactionLevel());
        $this->assertEmpty(glob(dirname($this->target) . '/.*.tmp'));
    }

    public function testFailedCommitRestoresThePreviousPdf(): void
    {
        // SQLite checks this constraint only at commit, after the file has been replaced.
        DB::statement('PRAGMA foreign_keys = ON');
        DB::statement('CREATE TABLE deferred_check (manual_id INTEGER REFERENCES lhp_manual(id) DEFERRABLE INITIALLY DEFERRED)');
        DB::statement('CREATE TRIGGER fail_commit AFTER UPDATE ON lhp_manual BEGIN INSERT INTO deferred_check VALUES (99); END');
        $this->assertSame(500, $this->submit()->status());
        $this->assertSame('original', file_get_contents($this->target));
        $this->assertSame('A', DB::table('lhp_manual')->value('updated_by'));
        $this->assertSame(0, DB::transactionLevel());
        $this->assertEmpty(glob(dirname($this->target) . '/.*.tmp'));
    }

    public function testQueueFailureReportsWarningAfterSavingRevision(): void
    {
        DB::table('link_lhp')->insert(['no_order' => 'ORDER', 'periode' => '2026-01']);
        $this->bus->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Queue unavailable'));
        $response = $this->submit();
        $this->assertSame(200, $response->status());
        $this->assertNotEmpty($response->getData()->warning);
        $this->assertSame('B', DB::table('lhp_manual')->value('updated_by'));
        $this->assertStringStartsWith('%PDF-', file_get_contents($this->target));
    }

    public function testFirstSubmissionStillApprovesOnce(): void
    {
        DB::table('lhp_manual')->update(['file_lhp' => null, 'file_qr' => null, 'is_approved' => 0]);
        unlink($this->target);
        $this->assertSame(409, $this->submit()->status());
        $this->assertSame(200, $this->submit('savePdf')->status());
        $this->assertSame(1, DB::table('history_app_reject')->count());
        $this->assertSame('B', DB::table('order_detail')->value('approved_by'));
        $this->assertSame('LHP-TEST-1.pdf', DB::table('lhp_manual')->value('file_lhp'));
        $this->assertFileExists($this->target);
    }
}
