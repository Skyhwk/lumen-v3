<?php

namespace Tests\Unit;

use App\Models\Hr\HrRequest;
use App\Services\Hr\HrTableMode;
use App\Services\Hr\LegacyHrMirror;
use PHPUnit\Framework\TestCase;

class GreatdayStageTwoRoutingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $app = require __DIR__ . '/../../bootstrap/app.php';
        $app->configure('greatday');
    }

    public function testRuntimeIgnoresLegacyFlags(): void
    {
        config([
            'greatday.use_legacy_hr_tables' => false,
            'greatday.dual_write_legacy_hr' => true,
            'greatday.freeze_legacy_hr_writes' => false,
        ]);
        $this->assertTrue(HrTableMode::usesNativeRequestIds());
        $this->assertTrue(HrTableMode::portalReadsHrTables());
        $this->assertFalse(HrTableMode::dualWriteLegacy());
    }

    public function testNativeModeDoesNotWriteLegacyDecisions(): void
    {
        config([
            'greatday.use_legacy_hr_tables' => false,
            'greatday.dual_write_legacy_hr' => false,
            'greatday.freeze_legacy_hr_writes' => false,
        ]);
        $this->assertTrue(HrTableMode::usesNativeRequestIds());
        $mirror = new LegacyHrMirror();
        $request = new HrRequest();
        $mirror->mirrorCreateFromHrRequest($request);
        $mirror->syncAtasanApproval($request);
        $mirror->syncPortalHrdDecision($request);
        $mirror->syncVoid($request);
    }
}
