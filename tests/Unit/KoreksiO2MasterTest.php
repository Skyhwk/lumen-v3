<?php

namespace Tests\Unit;

use App\Helpers\KoreksiO2Master;
use App\Models\MasterBakumutu;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

class KoreksiO2MasterTest extends TestCase
{
    private $db;
    private $container;
    private $resolver;
    private $order;

    protected function setUp(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('Requires pdo_sqlite');
        }
        $this->container = Container::getInstance();
        $this->resolver = MasterBakumutu::getConnectionResolver();
        $container = new Container();
        Container::setInstance($container);
        $container->instance('config', new Repository());
        $manager = new Manager($container);
        $manager->addConnection(['driver' => 'sqlite', 'database' => ':memory:'], 'mysql');
        $manager->getDatabaseManager()->setDefaultConnection('mysql');
        $manager->bootEloquent();
        $this->db = $manager->getConnection('mysql');
        $this->db->statement('CREATE TABLE master_bakumutu (id_regulasi INTEGER, parameter TEXT, koreksi_o2 REAL, is_active INTEGER)');
        $this->db->statement("INSERT INTO master_bakumutu VALUES (1,'NOx',7,1),(2,'NOx',11,1),(1,'SO2',0,1),(2,'SO2',9,0)");
        $this->order = (object) ['regulasi' => '["1-A","2-B"]'];
    }

    protected function tearDown(): void
    {
        if ($this->container) {
            Container::setInstance($this->container);
            if ($this->resolver) {
                MasterBakumutu::setConnectionResolver($this->resolver);
            } else {
                MasterBakumutu::unsetConnectionResolver();
            }
        }
        parent::tearDown();
    }

    public function testLoadsAllOptionsInOneQuery()
    {
        $this->db->enableQueryLog();
        $rows = KoreksiO2Master::attachToRows([['parameter' => 'NOx'], ['parameter' => 'SO2']], $this->order, null);
        $this->assertCount(1, $this->db->getQueryLog());
        $this->assertNull($rows[0]['regulasi']);
        $this->assertSame(['7.0000', '11.0000'], array_column($rows[0]['pilihan_koreksi_o2'], 'koreksi_o2'));
        $this->assertSame(['0.0000', null], array_column($rows[1]['pilihan_koreksi_o2'], 'koreksi_o2'));
    }

    /** @dataProvider factors */
    public function testSubmit($regulasi, $parameter, $snapshot, $manual, $expected)
    {
        $request = Request::create('/', 'POST', [
            'regulasi' => $regulasi,
            'master_koreksi_o2' => $snapshot,
            'faktor_koreksi' => $manual,
        ]);
        if (is_int($expected)) {
            $this->expectException(\DomainException::class);
            $this->expectExceptionCode($expected);
        }
        $this->assertSame($expected, KoreksiO2Master::resolveFaktor($request, $this->order, $parameter));
    }

    public function factors()
    {
        return [
            ['1-A', 'NOx', '7', 15, 7.0],
            ['2-B', 'NOx', '11.0000', 15, 11.0],
            ['1-A', 'SO2', '0', 15, 0.0],
            ['2-B', 'SO2', '', '12', 12.0],
            ['2-B', 'SO2', '', '0', 0.0],
            ['2-B', 'SO2', '', '', 422],
            ['2-B', 'SO2', '', 'abc', 422],
            ['2-B', 'SO2', '', -1, 422],
            ['2-B', 'SO2', '', 101, 422],
            ['2-B', 'NOx', 7, 7, 409],
            ['2-B', 'SO2', 7, 7, 409],
            ['1-A', 'SO2', '', 12, 409],
            [null, 'NOx', '', 15, 409],
            ['99-X', 'NOx', '', 15, 409],
        ];
    }
}
