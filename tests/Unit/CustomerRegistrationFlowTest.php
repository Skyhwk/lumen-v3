<?php

namespace Tests\Unit;

use App\Http\Controllers\api\FollowUpController;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

class CustomerRegistrationFlowTest extends TestCase
{
    private $previous;
    private $db;
    private $portal;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires pdo_sqlite for in-memory tests.');
        }

        $this->previous = [Container::getInstance(), Facade::getFacadeApplication(), Model::getConnectionResolver()];
        $app = new Container();
        Container::setInstance($app);
        $app->instance('config', new Repository());
        $capsule = new Manager($app);
        foreach (['default', 'portal_customer'] as $connection) {
            $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], $connection);
        }
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $this->db = $capsule->getConnection();
        $this->portal = $capsule->getConnection('portal_customer');
        $this->db->unprepared('
            CREATE TABLE master_pelanggan(id INTEGER PRIMARY KEY, id_pelanggan TEXT, nama_pelanggan TEXT,
                no_urut TEXT, id_cabang, sales_id, sales_penanggung_jawab, created_by, created_at);
            CREATE TABLE kontak_pelanggan(id INTEGER PRIMARY KEY, pelanggan_id, no_tlp_perusahaan, is_active);
        ');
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

    public static function candidateScenarios(): array
    {
        return [
            'all rejected' => ['AJGX12', 500, 'Gagal menghasilkan id_pelanggan yang unik'],
            'last attempt available' => ['QXZY12', 200, 'Created Successfully'],
        ];
    }

    /** @dataProvider candidateScenarios */
    public function test_follow_up_result_depends_on_code_availability($lastCode, $status, $message): void
    {
        $this->db->unprepared('
            CREATE TABLE master_pelanggan_blacklist(nama_pelanggan, id_pelanggan);
            CREATE TABLE master_pelanggan_backup(id, id_pelanggan);
            CREATE TABLE kontak_pelanggan_blacklist(no_tlp_perusahaan);
            CREATE TABLE log_webphone(karyawan_id, number, created_at);
            CREATE TABLE master_karyawan(id, nama_lengkap);
        ');
        $controller = new class($lastCode) extends FollowUpController {
            public $karyawan = 'Test';
            private $lastCode;

            public function __construct($lastCode)
            {
                $this->lastCode = $lastCode;
            }

            public function randomstr($str, $no)
            {
                return $no === 50 ? $this->lastCode : 'AJGX12';
            }
        };
        $response = $controller->saveFollowUp(new Request([
            'nama_pelanggan' => 'Demo',
            'no_tlp_perusahaan' => '081234',
        ]));

        self::assertSame($status, $response->getStatusCode());
        self::assertSame($message, $response->getData()->message);
    }
}
