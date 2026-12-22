<?php

namespace Tests\Unit;

use App\Http\Controllers\api\WithdrawController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Lumen\Application;

class WithdrawInvoiceTest extends \TestCase
{
    private $controller;

    public function createApplication()
    {
        $app = new Application(dirname(__DIR__, 2));
        $app->withFacades(false);
        $app->configure('database');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
        $app->withEloquent();
        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('Requires pdo_sqlite');
        }

        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        DB::connection()->getPdo()->sqliteCreateFunction('floor', 'floor', 1);
        DB::statement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, no_invoice TEXT, is_active INTEGER,
            nilai_tagihan NUMERIC, nilai_pelunasan NUMERIC, is_proforma_invoice INTEGER, no_proforma_invoice TEXT,
            id_token INTEGER, filename TEXT, upload_file TEXT, filename_proforma TEXT)');
        DB::statement('CREATE TABLE withdraw (id INTEGER PRIMARY KEY, no_invoice TEXT, sisa_tagihan NUMERIC,
            nilai_pembayaran NUMERIC, keterangan_tambahan TEXT, keterangan_pelunasan TEXT,
            created_by TEXT, created_at TEXT, id_sales_in_detail INTEGER)');
        DB::statement('CREATE TABLE sales_in_detail (id INTEGER PRIMARY KEY, nilai_pengurangan NUMERIC)');
        DB::statement('CREATE TABLE generate_link_quotation (id INTEGER PRIMARY KEY, quotation_status TEXT, fileName_pdf TEXT)');
        DB::statement("INSERT INTO generate_link_quotation VALUES (1,'INVOICE','pf.pdf')");
        DB::statement("INSERT INTO invoice VALUES
            (1,'INV',1,800,800,1,'PF',1,'final.pdf',NULL,'pf.pdf'),
            (2,'INV',1,200.5,0,1,'PF',1,'final.pdf',NULL,'pf.pdf'),
            (3,'INV',0,900,0,1,'PF',1,'old.pdf',NULL,'old-pf.pdf')");
        $this->controller = new WithdrawController(new Request());
    }

    private function submit($amount, $reason)
    {
        $response = $this->controller->updateOutstandingData(new Request([
            'no_invoice' => 'INV', 'jumlah_pembayaran' => $amount, 'reason' => $reason,
            'sisa_tagihan' => '200',
        ]));
        $this->assertSame(200, $response->getStatusCode());
    }

    private function assertDocument($flag, $pdf)
    {
        $this->assertEquals([$flag, $flag, 1], DB::table('invoice')->orderBy('id')->pluck('is_proforma_invoice')->all());
        $this->assertSame($pdf, DB::table('generate_link_quotation')->value('fileName_pdf'));
    }

    public function testPartialSettlementAndReversal()
    {
        $this->submit('195', 'PPH');
        $this->assertDocument(1, 'pf.pdf');
        $this->submit('5', 'ADMINISTRASI');
        $this->assertDocument(0, 'final.pdf');
        $this->controller->deleteWithdraw(new Request(['id' => 2]));
        $this->assertDocument(1, 'pf.pdf');
        $this->assertEquals(195, DB::table('withdraw')->sum('nilai_pembayaran'));
    }

    public function testLinkFailureRollsBackPaymentAndDocument()
    {
        DB::statement("CREATE TRIGGER reject_link BEFORE UPDATE ON generate_link_quotation
            BEGIN SELECT RAISE(ABORT, 'link failed'); END");
        try {
            $this->submit('200', 'PPH');
            $this->fail('Expected the link update to fail');
        } catch (\Illuminate\Database\QueryException $error) {
            $this->assertStringContainsString('link failed', $error->getMessage());
        }
        $this->assertSame(0, DB::table('withdraw')->count());
        $this->assertDocument(1, 'pf.pdf');
    }

    public function testDeleteWhileStillPaidAndWithoutProformaHistory()
    {
        DB::table('invoice')->update(['upload_file' => 'upload.pdf']);
        DB::statement('INSERT INTO sales_in_detail VALUES (1,10)');
        DB::statement("INSERT INTO withdraw (no_invoice,nilai_pembayaran,id_sales_in_detail) VALUES ('INV',10,1)");
        $this->submit('200', 'PPN');
        $this->assertDocument(0, 'upload.pdf');
        $this->controller->deleteWithdraw(new Request(['id' => 1]));
        $this->assertDocument(0, 'upload.pdf');
        $this->assertNull(DB::table('sales_in_detail')->value('nilai_pengurangan'));
        DB::table('invoice')->update(['no_proforma_invoice' => null]);
        $this->controller->deleteWithdraw(new Request(['id' => 2]));
        $this->assertDocument(0, 'upload.pdf');
        $this->assertSame(0, DB::table('withdraw')->count());
    }
}
