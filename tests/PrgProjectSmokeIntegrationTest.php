<?php

use App\Services\PrgProjectSmokeRunner;
use Illuminate\Support\Facades\Schema;

class PrgProjectSmokeIntegrationTest extends TestCase
{
    public function testCharterPackageQaSmokeRollsBack(): void
    {
        if (!Schema::hasTable('prg_projects')) {
            $this->markTestSkipped('Tabel prg_projects belum ada');
        }

        $runner = $this->app->make(PrgProjectSmokeRunner::class);
        $result = $runner->run(false);

        if (!empty($result['skipped'])) {
            $this->markTestSkipped($result['message'] ?? 'smoke dilewati');
        }

        $this->assertTrue(!empty($result['ok']), $result['message'] ?? 'smoke gagal');
        $this->assertSame('done', $result['steps']['status'] ?? null);
    }
}
