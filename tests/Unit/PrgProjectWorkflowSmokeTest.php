<?php

namespace Tests\Unit;

use App\Services\PrgProjectRules;
use PHPUnit\Framework\TestCase;

/**
 * Smoke alur charter → paket → tes → QA tanpa DB.
 * Transisi harus sama dengan PrgProjectWorkflowService / controller.
 */
class PrgProjectWorkflowSmokeTest extends TestCase
{
    public function testHappyPathCharterToReadyForQaToDone(): void
    {
        $project = 'ready';
        $package = 'todo';

        $this->assertTrue(PrgProjectRules::canStartDev($package, $project));

        $project = 'in_progress';
        $package = 'in_dev';
        $this->assertTrue(PrgProjectRules::canStartDev($package, $project));

        $package = PrgProjectRules::packageStatusAfterFinishDev();
        $this->assertSame('in_test', $package);

        $package = PrgProjectRules::packageStatusAfterFinishTest(true);
        $this->assertSame('done', $package);

        $next = PrgProjectRules::projectStatusAfterAllPackagesDone($project);
        $this->assertSame('ready_for_qa', $next);

        $project = $next;
        $this->assertSame('done', PrgProjectRules::projectStatusAfterQaPass());
        $this->assertSame('in_progress', PrgProjectRules::projectStatusAfterQaFail());
    }

    public function testFailedPackageTestReturnsToDev(): void
    {
        $this->assertSame('in_dev', PrgProjectRules::packageStatusAfterFinishTest(false));
    }

    public function testHoldResumeCancelContract(): void
    {
        $this->assertTrue(PrgProjectRules::canHold('in_progress'));
        $this->assertTrue(PrgProjectRules::canHold('qa'));
        $this->assertFalse(PrgProjectRules::canHold('done'));
        $this->assertFalse(PrgProjectRules::canHold('released'));

        $this->assertTrue(PrgProjectRules::canResume('on_hold'));
        $this->assertFalse(PrgProjectRules::canResume('in_progress'));
        $this->assertSame('qa', PrgProjectRules::statusAfterResume('qa'));
        $this->assertSame('in_progress', PrgProjectRules::statusAfterResume('done'));

        $this->assertTrue(PrgProjectRules::canCancel('done'));
        $this->assertTrue(PrgProjectRules::canCancel('on_hold'));
        $this->assertFalse(PrgProjectRules::canCancel('released'));
        $this->assertFalse(PrgProjectRules::canCancel('closed'));
    }

    public function testFrozenProjectBlocksDev(): void
    {
        $this->assertTrue(PrgProjectRules::isFrozen('on_hold'));
        $this->assertFalse(PrgProjectRules::canStartDev('todo', 'on_hold'));
        $this->assertFalse(PrgProjectRules::canStartDev('todo', 'cancelled'));
        $this->assertFalse(PrgProjectRules::canStartDev('todo', 'closed'));
        $this->assertTrue(PrgProjectRules::canStartDev('rework', 'in_progress'));
    }

    public function testSequentialPackageWaitsParallelCanStart(): void
    {
        $this->assertTrue(PrgProjectRules::isDependencySatisfied(null));
        $this->assertTrue(PrgProjectRules::isDependencySatisfied(0, 'todo'));
        $this->assertTrue(PrgProjectRules::isDependencySatisfied(12, 'done'));
        $this->assertFalse(PrgProjectRules::isDependencySatisfied(12, 'todo'));
        $this->assertFalse(PrgProjectRules::isDependencySatisfied(12, 'in_dev'));
        $this->assertFalse(PrgProjectRules::isDependencySatisfied(12, 'rework'));

        $this->assertTrue(PrgProjectRules::packageMayStartDev('todo', 'in_progress'));
        $this->assertTrue(PrgProjectRules::packageMayStartDev('todo', 'in_progress', null, null));
        $this->assertTrue(PrgProjectRules::packageMayStartDev('todo', 'in_progress', 9, 'done'));
        $this->assertFalse(PrgProjectRules::packageMayStartDev('todo', 'in_progress', 9, 'todo'));
        $this->assertFalse(PrgProjectRules::packageMayStartDev('todo', 'on_hold', 9, 'done'));
    }

    public function testCharterEditOnlyEarlyStatuses(): void
    {
        $this->assertTrue(PrgProjectRules::canEditCharter('ready'));
        $this->assertTrue(PrgProjectRules::canEditCharter('on_hold'));
        $this->assertFalse(PrgProjectRules::canEditCharter('in_progress'));
        $this->assertFalse(PrgProjectRules::canEditCharter('done'));
    }
}
