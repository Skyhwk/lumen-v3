<?php

namespace Tests\Unit;

use App\Services\SelfRegistration\PortalSelfRegistrationService;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use PDO;
use PHPUnit\Framework\TestCase;

class PortalSelfRegistrationServiceTest extends TestCase
{
    /** @dataProvider registrationCases */
    public function testRegistrationEligibility($source, string $codes, bool $occupied, bool $eligible): void
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('PDO SQLite is required.');
        }

        $previousFacade = Facade::getFacadeApplication();
        $app = new Container();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        try {
            $database = new Manager($app);
            $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
            DB::swap($database->getDatabaseManager());

            $portal = env('DB_PORTAL_PELANGGAN', 'portal_pelanggan_intilab');
            $schema = DB::connection()->getQueryGrammar()->wrapTable($portal);
            DB::statement("ATTACH DATABASE ':memory:' AS $schema");
            DB::statement("CREATE TABLE $schema.users (id INTEGER, email TEXT, is_active INTEGER, id_pelanggan TEXT, nama_lengkap TEXT, no_telepon TEXT, jabatan TEXT)");
            DB::statement('CREATE TABLE self_registration_customer (token TEXT, email TEXT, user_id INTEGER, is_self_registration INTEGER, id_pelanggan TEXT, status TEXT, nomor_dokumen TEXT)');
            DB::statement('CREATE TABLE master_pelanggan (id INTEGER, id_pelanggan TEXT, nama_pelanggan TEXT, is_active INTEGER)');
            DB::statement('CREATE TABLE pic_pelanggan (pelanggan_id INTEGER, email_pic TEXT, nama_pic TEXT, no_tlp_pic TEXT, wa_pic TEXT, jabatan_pic TEXT, is_active INTEGER)');
            DB::statement('CREATE TABLE alamat_pelanggan (id INTEGER, pelanggan_id INTEGER, alamat TEXT, is_active INTEGER)');

            DB::insert("INSERT INTO $schema.users VALUES (1, 'hse@example.com', 0, '[\"C-01\"]', 'PIC HSE', '123', 'HSE')");
            if ($occupied) {
                DB::insert("INSERT INTO $schema.users VALUES (2, 'purchasing@example.com', 1, '[\"C-01\"]', 'PIC Purchasing', '', '')");
            }
            DB::insert("INSERT INTO master_pelanggan VALUES (1, 'C-01', 'Pelanggan 1', 1), (2, 'C-02', 'Pelanggan 2', 0)");
            DB::insert("INSERT INTO pic_pelanggan VALUES (1, 'purchasing@example.com', 'PIC Purchasing', '', '', 'Purchasing', 1)");

            $token = str_repeat('a', 64);
            DB::table('self_registration_customer')->insert([
                'token' => hash('sha256', $token),
                'email' => 'hse@example.com',
                'user_id' => 1,
                'is_self_registration' => $source,
                'id_pelanggan' => $codes,
                'status' => 'pending',
                'nomor_dokumen' => 'ISL/SPNY/26-XII/0001',
            ]);

            $service = new PortalSelfRegistrationService();
            $result = $service->inspectToken($token);
            $this->assertSame($eligible ? 'pending' : 'invalid', $result['state']);
            if ($eligible) {
                $this->assertSame('PIC HSE', $result['data']['nama_pic']);
                $this->assertSame(['C-01'], array_column($result['data']['companies'], 'id_pelanggan'));
                $signature = $service->completeSignature($token, '', '', '');
                $this->assertSame('Tanda tangan tidak valid. Ulangi tanda tangan Anda.', $signature['message']);
            }
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($previousFacade);
        }
    }

    public function registrationCases(): array
    {
        return [
            'sales email can differ from master PIC' => [0, '["C-01"]', false, true],
            'self-registration requires a PIC match' => [1, '["C-01"]', false, false],
            'unknown source requires a PIC match' => [null, '["C-01"]', false, false],
            'sales cannot claim an occupied customer' => [0, '["C-01"]', true, false],
            'sales requires all selected customers to be active' => [0, '["C-01","C-02"]', false, false],
            'sales requires a selected customer' => [0, '[]', false, false],
        ];
    }
}
