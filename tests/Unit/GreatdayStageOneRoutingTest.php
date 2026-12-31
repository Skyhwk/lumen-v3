<?php

namespace Tests\Unit;

use App\Models\Greatday\OTP;
use App\Models\Greatday\TemporaryForgot;
use App\Models\Greatday\TemporaryRegister;
use App\Services\Greatday\GreatdayAuthService;
use PHPUnit\Framework\TestCase;

class GreatdayStageOneRoutingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $app = require __DIR__ . '/../../bootstrap/app.php';
        $app->configure('greatday');
    }

    /** @dataProvider legacyFlagProvider */
    public function testRuntimeAlwaysUsesProduksi(bool $legacyFlag): void
    {
        config(['greatday.use_produksi_gd_auth' => $legacyFlag]);
        $auth = new GreatdayAuthService();
        $this->assertTrue($auth->usesProduksiAuth());
        $this->assertFalse($auth->dualWriteAuth());
        foreach ([new TemporaryRegister(), new TemporaryForgot(), new OTP()] as $model) {
            $this->assertSame(config('greatday.produksi_connection'), $model->getConnectionName());
            $this->assertStringStartsWith('gd_', $model->getTable());
            $this->assertSame($model->getTable(), $model->newInstance()->getTable());
            $this->assertSame($model->getTable(), $model->newFromBuilder([])->getTable());
        }
    }

    public function legacyFlagProvider(): array
    {
        return [[false], [true]];
    }
}
