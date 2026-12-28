<?php

namespace Tests\Unit;

use App\Services\QuotationGenerate\QuotationAutoQtJobState;
use App\Services\QuotationGenerate\QuotationGenerateAutoQtRunner;
use App\Services\QuotationGenerate\QuotationGenerateCampaign;
use App\Services\QuotationGenerate\QuotationGenerateDiscoveryService;
use Carbon\Carbon;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Laravel\Lumen\Application;
use Laravel\Lumen\Testing\TestCase;

class QuotationAutoQtInactivityTest extends TestCase
{
    private $root;

    public function createApplication()
    {
        $this->root = sys_get_temp_dir() . '/auto-qt-test-' . bin2hex(random_bytes(8));
        $app = new Application($this->root);
        $app->withFacades();
        $app->withEloquent();
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
        $app['config']->set('quotation_auto', require dirname(__DIR__, 2) . '/config/quotation_auto.php');
        foreach (['auto_qt', 'quotation'] as $channel) {
            $app['config']->set('logging.channels.' . $channel, ['driver' => 'single', 'path' => $this->root . '/test.log']);
        }
        return $app;
    }

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('Enable pdo_sqlite for isolated Auto QT tests.');
        }
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-14 10:00:00', 'Asia/Jakarta'));
        QuotationGenerateCampaign::apply('auto_qt');
        config(['quotation_auto.generate.email_test_mode' => false]);
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('JSON_VALID', function ($json) {
            json_decode((string) $json);
            return (int) (json_last_error() === JSON_ERROR_NONE);
        }, 1);
        $pdo->sqliteCreateFunction('JSON_LENGTH', fn($json) => count((array) json_decode((string) $json, true)), 1);
        $pdo->sqliteCreateFunction('JSON_TYPE', fn($json) => gettype(json_decode((string) $json)), 1);

        DB::statement('CREATE TABLE master_pelanggan (id INTEGER PRIMARY KEY, id_pelanggan TEXT,
            nama_pelanggan TEXT, sales_id INTEGER, is_active INTEGER DEFAULT 1)');
        DB::statement('CREATE TABLE kontak_pelanggan (pelanggan_id INTEGER, is_active INTEGER)');
        DB::statement('CREATE TABLE promo_pengujian (id INTEGER PRIMARY KEY, kode_promo TEXT, metode TEXT,
            nama_diskon TEXT, konfigurasi TEXT, status TEXT, created_by TEXT, updated_by TEXT, created_at TEXT, updated_at TEXT)');
        DB::statement('CREATE TABLE order_header (id_pelanggan TEXT, tanggal_order TEXT, created_at TEXT, is_active INTEGER DEFAULT 1)');
        DB::statement('CREATE TABLE request_quotation (
            id INTEGER PRIMARY KEY, pelanggan_ID TEXT, no_document TEXT, tanggal_penawaran TEXT, created_at TEXT,
            is_active INTEGER DEFAULT 1, created_by TEXT, kode_promo TEXT, konsultan TEXT, data_pendukung_sampling TEXT, email_pic_order TEXT,
            no_quotation, flag_status, updated_by, updated_at, data_lama, jadwalfile, keterangan_reject, keterangan,
            is_approved, approved_by, approved_at, is_emailed, is_ready_order, emailed_at, emailed_by, is_generated,
            generated_at, generated_by, id_token, filename, is_rejected, rejected_by, rejected_at, promo_id, sales_id,
            discount_air, discount_non_air, discount_udara, discount_emisi, discount_transport, discount_perdiem,
            discount_perdiem_24jam, discount_gabungan, discount_group, discount_consultant, cash_discount_persen,
            discount_promo, custom_discount, total_discount_air, total_discount_non_air, total_discount_udara,
            total_discount_emisi, total_discount_transport, total_discount_perdiem, total_discount_perdiem_24jam,
            total_discount_gabungan, total_discount_group, total_discount_consultant, total_cash_discount_persen,
            cash_discount, total_discount_promo, total_discount, harga_air, harga_udara, harga_emisi, harga_padatan,
            harga_swab_test, harga_tanah, harga_pangan, grand_total, total_dpp, total_biaya_di_luar_pajak,
            total_ppn, total_pph, piutang, biaya_akhir)');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        if ($this->root) {
            (new Filesystem())->deleteDirectory($this->root);
        }
        parent::tearDown();
    }

    private function quote(string $customer, string $date, array $values = []): int
    {
        DB::table('master_pelanggan')->updateOrInsert(['id_pelanggan' => $customer], ['nama_pelanggan' => $customer]);
        return DB::table('request_quotation')->insertGetId($values + [
            'pelanggan_ID' => $customer,
            'tanggal_penawaran' => $date,
            'created_at' => $date,
            'no_document' => 'QT-' . $customer,
            'email_pic_order' => 'pic@example.test',
            'data_pendukung_sampling' => '[{"kategori_1":"1-Air","jumlah_titik":1}]',
        ]);
    }

    private function candidates()
    {
        return (new QuotationGenerateDiscoveryService())->fetchEligibleWithoutActivity(
            Carbon::parse('2026-08-01'), Carbon::parse('2026-12-14')
        )->keyBy('customer_id');
    }

    public function testContractQuotationDoesNotBlockTheLastNonContractQuotation(): void
    {
        $source = $this->quote('contract', '2026-07-31');
        DB::statement('CREATE TABLE request_quotation_kontrak_H (pelanggan_ID TEXT, tanggal_penawaran TEXT,
            created_at TEXT, is_active INTEGER DEFAULT 1)');
        DB::table('request_quotation_kontrak_H')->insert(['pelanggan_ID' => 'contract', 'tanggal_penawaran' => '2026-12-14']);

        $this->assertSame($source, (int) $this->candidates()['contract']->reference_quotation_id);
    }

    public function testNonContractQuotationOrOrderExcludesCustomerDuringInclusivePeriod(): void
    {
        foreach (['qt', 'auto', 'order', 'fallback', 'future', 'inactive', 'old'] as $customer) {
            $this->quote($customer, '2026-07-31');
        }
        $this->quote('qt', '2026-08-01', ['konsultan' => 'K', 'data_pendukung_sampling' => null]);
        $this->quote('auto', '2026-11-10', ['kode_promo' => 'Auto_November_2026']);
        DB::table('order_header')->insert(['id_pelanggan' => 'order', 'tanggal_order' => '2026-08-01', 'created_at' => '2026-07-31']);
        DB::table('order_header')->insert(['id_pelanggan' => 'fallback', 'tanggal_order' => '0000-00-00', 'created_at' => '2026-12-14 23:59:59']);
        DB::table('order_header')->insert(['id_pelanggan' => 'old', 'tanggal_order' => '2026-07-31']);
        $this->quote('future', '2026-12-15');
        $this->quote('inactive', '2026-10-02', ['is_active' => 0]);
        DB::table('order_header')->insert(['id_pelanggan' => 'inactive', 'tanggal_order' => '2026-09-01', 'is_active' => 0]);

        $this->assertEqualsCanonicalizing(['future', 'inactive', 'old'], $this->candidates()->keys()->all());
    }

    public function testMostRecentSourceUsesOfferDateThenIdAndDoesNotFallBackIfDataIsEmpty(): void
    {
        $this->quote('tie', '2026-07-31');
        $lastId = $this->quote('tie', '2026-07-31');
        $this->quote('tie', '2026-05-10', ['created_at' => '2026-08-03']);
        $this->quote('empty', '2026-04-01');
        $this->quote('empty', '2026-07-25', ['data_pendukung_sampling' => '{}']);
        $this->quote('missing-date', '2026-07-01');
        $this->quote('missing-date', '', ['created_at' => '2026-08-01']);
        $this->quote('promo', '2026-07-01', ['kode_promo' => 'OTHER']);
        $this->quote('consultant', '2026-07-01', ['konsultan' => 'K']);
        $this->quote('new', '2026-10-01');
        $this->quote('disabled', '2026-07-01');
        DB::table('master_pelanggan')->where('id_pelanggan', 'disabled')->update(['is_active' => 0]);

        $candidates = $this->candidates();
        $this->assertSame(['tie'], $candidates->keys()->all());
        $this->assertSame($lastId, (int) $candidates['tie']->reference_quotation_id);
    }

    public function testDryRunUsesExecutionDayIndependentlyOfPromoMonthAndFiltersBeforeLimit(): void
    {
        $this->quote('first', '2026-07-31');
        $this->quote('target', '2024-01-01');
        DB::table('order_header')->insert(['id_pelanggan' => 'target', 'tanggal_order' => '2026-12-15']);
        $options = ['month' => '01-2027', 'dry_run' => true, 'limit' => 1, 'customer' => 'target',
            'phase' => QuotationAutoQtJobState::PHASE_ALL];
        $service = new QuotationGenerateAutoQtRunner();
        $result = $service->run($options);
        $this->assertSame(1, $result['built'], implode("\n", $result['logs']));
        Carbon::setTestNow(Carbon::parse('2026-12-15 00:01:00', 'Asia/Jakarta'));
        $this->assertSame(0, $service->run($options)['built']);
        $this->assertSame(0, DB::table('promo_pengujian')->count());
        $this->assertSame(2, DB::table('request_quotation')->count());
    }

    public function testDryRunCountsUniqueCustomersAndProjectsEmailWithoutAnyWrites(): void
    {
        $this->quote('qt', '2026-08-01');
        $this->quote('qt', '2026-09-03');
        $this->quote('both', '2026-12-14');
        $this->quote('order', '2026-07-20');
        foreach (['order', 'both', 'both'] as $id) {
            DB::table('order_header')->insert(['id_pelanggan' => $id, 'tanggal_order' => '2026-12-14']);
        }
        DB::table('master_pelanggan')->insert([['id_pelanggan' => 'none'], ['id_pelanggan' => 'both']]);
        $this->quote('promo', '2026-07-20', ['kode_promo' => 'OTHER']);
        $this->quote('scalar', '2026-07-20', ['data_pendukung_sampling' => '"invalid"']);
        $this->quote('valid', '2026-07-18');
        $this->quote('empty', '2026-07-17', ['email_pic_order' => null]);
        $this->quote('invalid', '2026-07-16', ['email_pic_order' => 'not-an-email']);
        DB::table('master_pelanggan')->insert(['id_pelanggan' => 'valid']);
        $options = ['month' => '12-2026', 'dry_run' => true, 'phase' => QuotationAutoQtJobState::PHASE_ALL];
        $service = new QuotationGenerateAutoQtRunner();
        DB::enableQueryLog();
        $result = $service->run($options);
        foreach (DB::getQueryLog() as $entry) {
            $this->assertMatchesRegularExpression('/^\s*(select|pragma)\b/i', $entry['query']);
        }
        $counts = $result['preview'];
        $this->assertSame(9, $counts['customers']);
        $this->assertSame(3, $counts['skipped_activity']);
        foreach (['quotation', 'order', 'both', 'no_source', 'excluded_source', 'invalid_sampling'] as $key) {
            $this->assertSame(1, $counts[$key], $key);
        }
        $this->assertSame(3, $result['built']);
        $this->assertSame(3, $result['rendered']);
        $this->assertSame(1, $result['emailed']);
        $this->assertSame(2, $counts['invalid_pic_new']);
        $this->assertSame($this->candidates()->count(), $result['built']);
        $this->assertSame(2, $service->run(['test' => true] + $options)['emailed']);
        $limited = $service->run(['limit' => 1, 'phase' => QuotationAutoQtJobState::PHASE_BUILD] + $options);
        $this->assertSame(3, $limited['preview']['eligible']);
        $this->assertSame(1, $limited['built']);
        $this->assertSame(1, $limited['preview']['email']);
        $this->assertSame(0, $limited['emailed']);
        $this->assertSame(0, DB::table('promo_pengujian')->count());
    }

    public function testAllPreviewIncludesUnsentPromoQuotesOutsideBuildLimit(): void
    {
        $code = 'Auto_Desember_2026';
        $promo = DB::table('promo_pengujian')->insertGetId(['kode_promo' => $code]);
        $values = ['promo_id' => $promo, 'kode_promo' => $code, 'created_by' => 'Quotation Auto Generate', 'sales_id' => 1];
        $this->quote('new', '2026-07-01');
        $this->quote('waiting', '2026-12-02', $values);
        $this->quote('ready', '2026-12-02', ['is_generated' => 1, 'is_emailed' => 0] + $values);
        $this->quote('sent', '2026-12-02', ['is_generated' => 1, 'is_emailed' => 1] + $values);
        $this->quote('blocked', '2026-12-02', ['sales_id' => null, 'is_generated' => 1] + $values);
        $this->quote('other', '2026-12-02', ['promo_id' => 99] + $values);
        $options = ['month' => '12-2026', 'dry_run' => true, 'limit' => 1, 'phase' => QuotationAutoQtJobState::PHASE_ALL];
        $service = new QuotationGenerateAutoQtRunner();
        $result = $service->run($options);
        $this->assertSame(1, $result['built']);
        $this->assertSame(2, $result['rendered']);
        $this->assertSame(3, $result['emailed']);
        $this->assertSame(2, $result['preview']['email_existing']);
        $this->assertSame(1, $result['preview']['blocked_existing']);
        $this->assertSame(1, $service->run(['customer' => 'ready'] + $options)['emailed']);
        $this->assertSame(1, DB::table('request_quotation')->where('is_emailed', 1)->count());
    }

    public function testBuildCopiesLatestEligibleQuoteOnceAcrossCampaigns(): void
    {
        $this->quote('A', '2026-06-15');
        $this->quote('A', '2026-07-31', ['data_pendukung_sampling' => '[{"kategori_1":"1-Air","jumlah_titik":7}]']);
        $this->quote('B', '2026-07-10');
        DB::table('order_header')->insert(['id_pelanggan' => 'B', 'tanggal_order' => '2026-09-30']);
        $service = new QuotationGenerateAutoQtRunner();
        $result = $service->run(['month' => '12-2026']);
        $this->assertSame(1, $result['built'], implode("\n", $result['logs']));
        $new = DB::table('request_quotation')->where('kode_promo', 'Auto_Desember_2026')->first();
        $this->assertSame('A', $new->pelanggan_ID);
        $this->assertSame(7, json_decode($new->data_pendukung_sampling)[0]->jumlah_titik);
        $this->assertSame(1, (int) $new->is_approved);
        $this->assertSame(0, (int) $new->is_emailed);
        $this->assertSame(0, $service->run(['month' => '01-2027'])['built']);
        $this->assertSame(4, DB::table('request_quotation')->count());
    }

    public function testOrderArrivingAfterDiscoveryPreventsTheCopy(): void
    {
        $this->quote('A', '2026-07-31');
        $result = (new QuotationGenerateAutoQtRunner())->run(['month' => '12-2026'], function ($line) {
            if (strpos($line, 'Kandidat terkumpul') === 0) {
                DB::table('order_header')->insert(['id_pelanggan' => 'A', 'tanggal_order' => '2026-12-14']);
            }
        });
        $this->assertSame(1, $result['processed']);
        $this->assertSame(0, $result['failed_count']);
        $this->assertSame(0, $result['built']);
        $this->assertSame(1, DB::table('request_quotation')->count());
    }
}
