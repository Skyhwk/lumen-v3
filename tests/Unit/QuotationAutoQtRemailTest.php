<?php

namespace Tests\Unit;

use App\Console\Commands\RemailAutoQtCommand;
use App\Models\MasterKaryawan;
use App\Models\QuotationNonKontrak;
use App\Services\QuotationGenerate\QuotationAutoLinkOpenService;
use App\Services\QuotationGenerate\QuotationAutoQtRemailService;
use App\Services\QuotationGenerate\QuotationGenerateEmailService;
use Carbon\Carbon;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Laravel\Lumen\Application;
use Laravel\Lumen\Testing\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class QuotationAutoQtRemailTest extends TestCase
{
    private $root;
    private $service;
    private $email;

    public function createApplication()
    {
        $this->root = sys_get_temp_dir() . '/remail-qt-test-' . bin2hex(random_bytes(8));
        $app = new Application($this->root);
        $app->withFacades();
        $app->withEloquent();
        $app->register(\Yajra\DataTables\DataTablesServiceProvider::class);
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
        $app['config']->set('quotation_auto', require dirname(__DIR__, 2) . '/config/quotation_auto.php');
        $app['config']->set('quotation_auto.generate.email_test_mode', false);
        $app['config']->set('quotation_auto.generate.email_item_pause_seconds', 0);
        $app['config']->set('logging.default', 'test');
        $app['config']->set('logging.channels.test', ['driver' => 'single', 'path' => $this->root . '/test.log']);
        return $app;
    }

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('Enable pdo_sqlite for isolated Auto QT tests.');
        }
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-14 11:00:00', 'Asia/Jakarta'));
        $this->email = $this->createMock(QuotationGenerateEmailService::class);
        $this->app->instance(QuotationGenerateEmailService::class, $this->email);
        $this->service = $this->app->make(QuotationAutoQtRemailService::class);
        mkdir(public_path('quotation'), 0775, true);
        file_put_contents(public_path('quotation/qt.pdf'), '%PDF-1.4');

        DB::statement('CREATE TABLE promo_pengujian (id INTEGER PRIMARY KEY, kode_promo TEXT)');
        DB::statement('CREATE TABLE order_header (no_document TEXT, id_pelanggan TEXT, tanggal_order TEXT, created_at TEXT, is_active INTEGER DEFAULT 1)');
        DB::statement('CREATE TABLE request_quotation (
            id INTEGER PRIMARY KEY, no_document TEXT, pelanggan_ID TEXT, status_quotation TEXT, flag_status TEXT,
            is_active INTEGER DEFAULT 1, promo_id INTEGER, kode_promo TEXT, filename TEXT, expired TEXT,
            id_token INTEGER, is_approved INTEGER DEFAULT 1, is_rejected INTEGER DEFAULT 0, is_emailed INTEGER DEFAULT 1,
            is_ready_order INTEGER DEFAULT 1, emailed_by TEXT, emailed_at TEXT, email_pic_order TEXT, sales_id INTEGER)');
        DB::statement('CREATE TABLE generate_link_quotation (
            id INTEGER PRIMARY KEY, id_quotation INTEGER, type TEXT, quotation_status TEXT, token TEXT, expired TEXT, fileName_pdf TEXT)');
        foreach ([71 => 'AUTO_NOVEMBER-2026', 72 => 'AUTO_NOVEMBER_2026', 74 => 'Auto_November_2026'] as $id => $code) {
            DB::table('promo_pengujian')->insert(['id' => $id, 'kode_promo' => $code]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if ($this->root) {
            (new Filesystem())->deleteDirectory($this->root);
        }
        parent::tearDown();
    }

    private function quote(int $id, array $fields = [], array $link = []): void
    {
        DB::table('request_quotation')->insert($fields + [
            'id' => $id, 'pelanggan_ID' => 'C' . $id, 'no_document' => 'QT-' . $id, 'flag_status' => 'sp',
            'promo_id' => 72, 'kode_promo' => 'Auto_November_2026', 'emailed_by' => 'Quotation Auto Generate',
            'email_pic_order' => 'pic@example.test', 'sales_id' => 12, 'expired' => '2026-12-30',
            'id_token' => $id, 'filename' => 'qt.pdf',
        ]);
        DB::table('generate_link_quotation')->insert($link + [
            'id' => $id, 'id_quotation' => $id, 'type' => 'quotation', 'quotation_status' => 'non_kontrak',
            'token' => 'token-' . $id, 'expired' => '2026-12-30', 'fileName_pdf' => 'qt.pdf',
        ]);
    }

    public function testDefaultDryRunUsesOnlyActiveNullStatusInTheExactPromoAndOnlyReads(): void
    {
        $this->email->expects($this->never())->method('resendNonKontrakPenawaran');
        $this->quote(1);
        $this->quote(2, ['status_quotation' => 'warm']);
        $this->quote(3, ['status_quotation' => '']);
        $this->quote(4, ['promo_id' => 71]);
        $this->quote(5, ['promo_id' => 74]);
        $this->quote(6, ['is_active' => 0]);
        $this->quote(7, ['kode_promo' => 'Auto_November-2026']);
        $this->quote(8, ['flag_status' => 'draft', 'is_emailed' => 0, 'id_token' => null, 'filename' => null]);
        DB::enableQueryLog();
        $stats = $this->service->run(72);
        $this->assertSame(2, $stats['followed']);
        $this->assertSame(2, $stats['pending']);
        $this->assertSame(1, $stats['missing_documents']);
        $this->assertSame(1, $stats['ready']);
        $this->assertSame(0, $stats['sent']);
        foreach (DB::getQueryLog() as $entry) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $entry['query']);
        }
        $this->assertSame(1, $this->service->run(74)['pending']);
    }

    public function testCommandDefaultsToPreviewAndRejectsAmbiguousOrUnsafeOptions(): void
    {
        $this->quote(1);
        $this->email->expects($this->never())->method('resendNonKontrakPenawaran');
        $this->email->expects($this->never())->method('sendTestNonKontrakPenawaran');
        $command = new RemailAutoQtCommand();
        $command->setLaravel($this->app);
        $cli = new CommandTester($command);
        $this->assertSame(0, $cli->execute(['--promo' => '72', '--detail' => true]));
        $this->assertStringContainsString('DRY RUN', $cli->getDisplay());
        $this->assertStringContainsString('QT-1 | Siap dikirim ulang | 2027-01-29', $cli->getDisplay());
        $this->assertSame(0, $cli->execute([
            '--promo' => '72', '--dry-run' => true, '--test' => true,
            '--email' => 'tester@example.test', '--detail' => true,
        ]));
        $this->assertStringContainsString('DRY RUN', $cli->getDisplay());
        $this->assertStringNotContainsString('2027-01-29', $cli->getDisplay());
        foreach ([
            ['--test' => true],
            ['--email' => 'tester@example.test'],
            ['--test' => true, '--email' => 'not-an-email'],
            ['--test' => true, '--email' => 'a@example.test,b@example.test'],
            ['--execute' => true, '--email' => 'tester@example.test'],
            ['--execute' => true, '--test' => true, '--email' => 'tester@example.test'],
        ] as $args) {
            $this->assertSame(1, $cli->execute(['--promo' => '72'] + $args));
        }
        foreach ([[], ['--promo' => '71'], ['--promo' => '72', '--limit' => '0'],
            ['--promo' => '72', '--customer' => ' '], ['--promo' => '72', '--limit' => ''],
            ['--promo' => '72', '--dry-run' => true, '--execute' => true]] as $args) {
            $this->assertSame(1, $cli->execute($args));
        }
        DB::table('promo_pengujian')->where('id', 72)->update(['kode_promo' => 'Auto_November-2026']);
        $this->assertSame(1, $cli->execute(['--promo' => '72', '--execute' => true]));
    }

    public function testTestCommandHonorsLimitAndKeepsQuotesEligibleWithoutUpdatingThem(): void
    {
        $this->quote(1, ['status_quotation' => 'warm']);
        $this->quote(2, ['filename' => null, 'id_token' => null]);
        foreach ([3, 4, 5] as $id) {
            $this->quote($id);
        }
        $this->email->expects($this->never())->method('resendNonKontrakPenawaran');
        $ids = [];
        $this->email->expects($this->exactly(5))->method('sendTestNonKontrakPenawaran')
            ->with($this->isInstanceOf(QuotationNonKontrak::class), 'tester@example.test')
            ->willReturnCallback(function ($qt) use (&$ids) {
                $ids[] = (int) $qt->id;
            });
        $command = new RemailAutoQtCommand();
        $command->setLaravel($this->app);
        $cli = new CommandTester($command);
        $args = ['--promo' => '72', '--test' => true, '--email' => 'tester@example.test', '--detail' => true];
        DB::enableQueryLog();
        $this->assertSame(0, $cli->execute($args + ['--limit' => '2']));
        $this->assertStringContainsString('Email tes berhasil dikirim: 2', $cli->getDisplay());
        $this->assertStringNotContainsString('diperpanjang', $cli->getDisplay());
        $this->assertSame(0, $cli->execute($args));
        $this->assertSame(0, $cli->execute($args + ['--customer' => 'C5', '--limit' => '1']));
        $this->assertSame([3, 4, 3, 4, 5], $ids);
        $this->assertSame(0, $cli->execute($args + ['--customer' => 'C2']));
        $this->assertStringContainsString('Tidak ada email dikirim', $cli->getDisplay());
        foreach (DB::getQueryLog() as $entry) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $entry['query']);
        }
        $stats = $this->service->run(72);
        $this->assertSame(0, $stats['already_sent']);
        $this->assertSame(3, $stats['ready']);
    }

    public function testTestFailureDoesNotFallBackToCustomerDelivery(): void
    {
        $this->quote(1);
        $this->email->expects($this->never())->method('resendNonKontrakPenawaran');
        $this->email->expects($this->once())->method('sendTestNonKontrakPenawaran')
            ->willThrowException(new \RuntimeException('Simulated failure'));
        $command = new RemailAutoQtCommand();
        $command->setLaravel($this->app);
        $cli = new CommandTester($command);
        $this->assertSame(1, $cli->execute(['--promo' => '72', '--test' => true, '--email' => 'tester@example.test']));
        $this->assertStringContainsString('Gagal diproses: 1', $cli->getDisplay());
        $this->assertSame('Quotation Auto Generate', DB::table('request_quotation')->value('emailed_by'));
        $this->assertSame('2026-12-30', DB::table('generate_link_quotation')->value('expired'));
    }

    public function testSkipsOrdersAndInvalidOrMismatchedDocuments(): void
    {
        $this->email->expects($this->never())->method('resendNonKontrakPenawaran');
        $this->quote(1, ['flag_status' => 'ordered']);
        $this->quote(2);
        $this->quote(3);
        DB::table('order_header')->insert(['id_pelanggan' => 'C2', 'tanggal_order' => '0000-00-00', 'created_at' => '2026-08-01']);
        DB::table('order_header')->insert(['no_document' => 'QT-3']);
        $this->quote(4, ['flag_status' => 'void']);
        $this->quote(5, ['is_rejected' => 1]);
        $this->quote(6, ['is_approved' => 0]);
        $this->quote(7, ['email_pic_order' => 'invalid']);
        $this->quote(8, ['is_emailed' => 0]);
        $this->quote(9, [], ['quotation_status' => 'kontrak']);
        $this->quote(10, [], ['type' => 'jadwal']);
        $this->quote(11, [], ['token' => null]);
        $this->quote(12, ['filename' => 'missing.pdf'], ['fileName_pdf' => 'missing.pdf']);
        $this->quote(13, [], ['fileName_pdf' => 'other.pdf']);
        $this->quote(14);
        DB::table('generate_link_quotation')->insert(['id' => 35, 'id_quotation' => 14, 'type' => 'quotation', 'quotation_status' => 'non_kontrak']);
        $stats = $this->service->run(72, true);
        $this->assertSame(3, $stats['ordered']);
        $this->assertSame(3, $stats['blocked']);
        $this->assertSame(1, $stats['invalid_contact']);
        $this->assertSame(1, $stats['never_sent']);
        $this->assertSame(6, $stats['missing_documents']);
        $this->assertSame(0, $stats['selected']);
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testRemailUsesOriginalSubjectAndBodyWithExistingPdfAndTrackingUrl(): void
    {
        $this->app->configure('view');
        config([
            'view.paths' => [dirname(__DIR__, 2) . '/resources/views'],
            'view.compiled' => $this->root,
            'quotation_auto.link_tracking.portal_base' => 'https://portal.example.test',
            'quotation_auto.link_tracking.portal_redirect_path' => '/public/auth/redirect',
            'quotation_auto.generate.default_email_bcc' => [],
        ]);
        $this->quote(1);
        $qt = QuotationNonKontrak::findOrFail(1);
        $qt->nama_perusahaan = 'PT Contoh';
        $qt->no_document = 'ISL/QT/26-XI/000051';
        $qt->expired = '2027-01-29';
        $qt->syncOriginal();
        $qt->setRelation('sales', (new MasterKaryawan())->setRelation('jabatan', null));
        $mail = \Mockery::mock('alias:App\Services\SendEmail');
        $mail->shouldReceive('where')->twice()->with('to', 'pic@example.test')->andReturnSelf();
        $mail->shouldReceive('where')->once()->with('attachments', \Mockery::any())->andReturnSelf();
        $mail->shouldReceive('where')->once()->with('to', 'tester@example.test')->andReturnSelf();
        $mail->shouldReceive('where')->twice()->with('attachment', [
            ['path' => 'quotation/qt.pdf', 'name' => 'qt.pdf'],
        ])->andReturnSelf();
        $mail->shouldReceive('where')->times(3)->with('subject', 'Surat Penawaran (ISL/QT/26-XI/000051) - PT Contoh')->andReturnSelf();
        $bodies = [];
        $mail->shouldReceive('where')->times(3)->with('body', \Mockery::any())
            ->andReturnUsing(function ($field, $body) use ($mail, &$bodies) {
                $bodies[] = $body;
                return $mail;
            });
        foreach (['cc', 'bcc'] as $field) {
            $mail->shouldReceive('where')->times(3)->with($field, [])->andReturnSelf();
        }
        $mail->shouldReceive('where')->twice()->with('karyawan', 'Test')->andReturnSelf();
        $mail->shouldReceive('where')->once()->with('karyawan', 'Test Auto QT Re-email')->andReturnSelf();
        $mail->shouldReceive('fromAdmsales')->times(3)->andReturnSelf();
        $mail->shouldReceive('send')->times(3)->andReturnTrue();
        $service = new QuotationGenerateEmailService();
        $service->sendNonKontrakPenawaran(clone $qt, 'Test');
        $service->resendNonKontrakPenawaran($qt, 'Test');
        config([
            'quotation_auto.generate.default_email_bcc' => ['sales@example.test'],
            'quotation_auto.generate.email_test_mode' => true,
            'quotation_auto.generate.email_test_to' => 'other@example.test',
        ]);
        $qt->sales->email = 'another-sales@example.test';
        $service->sendTestNonKontrakPenawaran($qt, 'tester@example.test');
        $this->assertSame($bodies[0], $bodies[1]);
        $this->assertSame($bodies[0], $bodies[2]);
        $this->assertStringNotContainsString('29 Januari 2027', $bodies[1]);
        $this->assertStringNotContainsString('Kami mengirimkan kembali', $bodies[1]);
        $this->assertStringContainsString('Berikut kami lampirkan', $bodies[1]);
        $this->assertStringContainsString('https://portal.example.test/public/auth/redirect?no_quotation=ISL-QT-26-XI-000051', $bodies[1]);
        \Mockery::close();
    }

    public function testTestRecipientConfigurationNeverMarksTheCustomerAsResent(): void
    {
        $this->quote(1);
        config(['quotation_auto.generate.email_test_mode' => true]);
        $this->email->expects($this->never())->method('resendNonKontrakPenawaran');
        $this->assertSame(1, $this->service->run(72)['ready']);
        $this->expectException(\InvalidArgumentException::class);
        $this->service->run(72, true);
    }

    public function testResendReusesExistingNumberLinkAndPdfAndDoesNotRepeatOrResetSp(): void
    {
        $this->quote(1, ['promo_id' => 74]);
        $this->quote(2, ['promo_id' => 74, 'expired' => '2026-10-10'], ['expired' => '2026-10-10']);
        $this->quote(3, ['promo_id' => 74], ['expired' => '2027-01-31']);
        $this->quote(4, ['promo_id' => 74, 'expired' => '2027-02-15']);
        DB::table('order_header')->insert(['id_pelanggan' => 'C1', 'tanggal_order' => '2026-07-31']);
        DB::table('order_header')->insert(['id_pelanggan' => 'C2', 'tanggal_order' => '2026-11-28', 'is_active' => 0]);
        $sent = [];
        $this->email->expects($this->exactly(4))->method('resendNonKontrakPenawaran')
            ->willReturnCallback(function ($qt) use (&$sent) {
                $sent[$qt->no_document] = $qt->expired;
            });
        $this->assertSame(1, $this->service->run(74, true, 'C2', 1)['sent']);
        $this->assertSame(1, $this->service->run(74, true, null, 1)['sent']);
        $this->assertSame(2, $this->service->run(74, true)['sent']);
        $this->assertSame(4, $this->service->run(74, true)['already_sent']);
        $this->assertSame(['QT-2' => '2027-01-13', 'QT-1' => '2027-01-29', 'QT-3' => '2027-03-02', 'QT-4' => '2027-03-17'], $sent);
        $this->assertSame(4, DB::table('request_quotation')->count());
        $this->assertSame(4, DB::table('generate_link_quotation')->count());
        foreach (DB::table('request_quotation')->get() as $qt) {
            $this->assertSame($sent[$qt->no_document], $qt->expired);
            $this->assertSame($qt->expired, DB::table('generate_link_quotation')->where('id', $qt->id_token)->value('expired'));
            $this->assertSame('2026-12-14 11:00:00', $qt->emailed_at);
            $this->assertSame('Auto QT Re-email November 2026', $qt->emailed_by);
            $this->assertSame('qt.pdf', $qt->filename);
            $this->assertSame('sp', $qt->flag_status);
            $this->assertSame(1, (int) $qt->is_ready_order);
            $this->assertNull($qt->status_quotation);
            $this->assertSame($qt->id, $qt->id_token);
        }
    }

    public function testTrackingRedirectUsesTheExistingNonContractTokenAfterRemail(): void
    {
        config(['quotation_auto.link_tracking.portal_auth_base' => 'https://portal.example.test/public/auth']);
        DB::statement('CREATE TABLE quotation_auto_link_opens (id INTEGER PRIMARY KEY, quotation_id INTEGER,
            no_document TEXT, promo_id INTEGER, kode_promo TEXT, nama_perusahaan TEXT, nama_pic_order TEXT,
            email_pic_order TEXT, no_telpon_pic_order TEXT, sales_id INTEGER, first_opened_at TEXT,
            last_opened_at TEXT, open_count INTEGER, last_ip_address TEXT, last_user_agent TEXT,
            created_at TEXT, updated_at TEXT)');
        $this->quote(1, ['kode_promo' => 'AUTO_NOVEMBER_2026', 'no_document' => 'ISL/QT/26-XI/000051']);
        $this->email->expects($this->once())->method('resendNonKontrakPenawaran');
        $this->assertSame(1, $this->service->run(72, true)['sent']);
        $result = (new QuotationAutoLinkOpenService())->recordOpenAndResolveRedirectUrl('ISL-QT-26-XI-000051');
        $this->assertSame('https://portal.example.test/public/auth/token-1', $result['redirect_url']);
        $this->assertSame(1, DB::table('generate_link_quotation')->count());
    }

    public function testFailureRollsBackBothDatesAndEmailMarker(): void
    {
        $this->quote(1);
        $this->email->expects($this->once())->method('resendNonKontrakPenawaran')
            ->willThrowException(new \RuntimeException('Simulated email failure'));
        $this->assertSame(1, $this->service->run(72, true)['failed']);
        $this->assertSame('2026-12-30', DB::table('request_quotation')->value('expired'));
        $this->assertSame('2026-12-30', DB::table('generate_link_quotation')->value('expired'));
        $this->assertSame('Quotation Auto Generate', DB::table('request_quotation')->value('emailed_by'));
    }

    public function testFollowUpAndOrderArrivingAfterSelectionPreventDelivery(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->quote($id);
        }
        $this->email->expects($this->once())->method('resendNonKontrakPenawaran');
        $stats = $this->service->run(72, true, null, null, function ($number, $status) {
            if ($status === 'sent' && $number === 'QT-1') {
                DB::table('request_quotation')->where('id', 2)->update(['status_quotation' => 'hot']);
                DB::table('order_header')->insert(['id_pelanggan' => 'C3', 'tanggal_order' => '2026-12-14']);
            }
        });
        $this->assertSame(1, $stats['sent']);
        $this->assertSame(2, $stats['changed'], json_encode($stats));
    }
}
