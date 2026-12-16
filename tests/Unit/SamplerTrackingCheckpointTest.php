<?php

namespace Tests\Unit;

use App\Services\SamplerTrackingCheckpoint;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class SamplerTrackingCheckpointTest extends TestCase
{
    public function testOnlyTwentyFourHourWorkRequiresCheckpoint(): void
    {
        $this->assertFalse(SamplerTrackingCheckpoint::requiresCheckpoint(0));
        $this->assertFalse(SamplerTrackingCheckpoint::requiresCheckpoint(1));
        $this->assertTrue(SamplerTrackingCheckpoint::requiresCheckpoint(2));
        $this->assertSame(1, SamplerTrackingCheckpoint::nightCount(2));
        $this->assertSame(2, SamplerTrackingCheckpoint::nightCount(3));
    }

    public function testOneNightHasThreeSlots(): void
    {
        $slots = SamplerTrackingCheckpoint::slotsForDate('2026-12-16', 2);
        $this->assertCount(3, $slots);
        $this->assertSame('2026-12-16T20:00', $slots[0]['checkpoint_key']);
        $this->assertSame('2026-12-17T01:00', $slots[1]['checkpoint_key']);
        $this->assertSame('2026-12-17T04:00', $slots[2]['checkpoint_key']);
        $this->assertSame('2026-12-17 01:00:00', $slots[0]['closes_at']);
    }

    public function testFirstThirtyMinutesAreOnTimeThenLateUntilNextSlot(): void
    {
        $slot = SamplerTrackingCheckpoint::slotsForDate('2026-12-16', 2)[0];

        $due = SamplerTrackingCheckpoint::statusForSlot($slot, null, '2026-12-16 20:10:00');
        $this->assertSame('due', $due['status']);
        $this->assertTrue($due['can_submit']);

        $lateOpen = SamplerTrackingCheckpoint::statusForSlot($slot, null, '2026-12-16 20:31:00');
        $this->assertSame('late_open', $lateOpen['status']);
        $this->assertTrue($lateOpen['can_submit']);

        $stillOpen = SamplerTrackingCheckpoint::statusForSlot($slot, null, '2026-12-17 00:59:00');
        $this->assertSame('late_open', $stillOpen['status']);
        $this->assertTrue($stillOpen['can_submit']);

        $missed = SamplerTrackingCheckpoint::statusForSlot($slot, null, '2026-12-17 01:15:00');
        $this->assertSame('missed', $missed['status']);
        $this->assertFalse($missed['can_submit']);
    }

    public function testFilledEventKeepsFirstTimestampStatus(): void
    {
        $slot = SamplerTrackingCheckpoint::slotsForDate('2026-12-16', 2)[0];
        $onTime = SamplerTrackingCheckpoint::statusForSlot($slot, ['event_at' => '2026-12-16 20:12:00'], '2026-12-16 21:00:00');
        $late = SamplerTrackingCheckpoint::statusForSlot($slot, ['event_at' => '2026-12-16 20:45:00'], '2026-12-16 21:00:00');

        $this->assertSame('on_time', $onTime['status']);
        $this->assertSame('late', $late['status']);
    }

    public function testCheckpointCannotBeFilledBeforeSlotTime(): void
    {
        $slot = SamplerTrackingCheckpoint::slotsForDate('2026-12-16', 2)[0];
        $before = SamplerTrackingCheckpoint::statusForSlot($slot, null, '2026-12-16 14:20:00');
        $atOpen = SamplerTrackingCheckpoint::statusForSlot($slot, null, '2026-12-16 20:00:00');
        $untilMidnight = SamplerTrackingCheckpoint::statusForSlot($slot, null, '2026-12-17 00:59:00');

        $this->assertSame('pending', $before['status']);
        $this->assertSame('Belum waktunya', $before['status_label']);
        $this->assertFalse($before['can_submit']);
        $this->assertFalse($before['is_open']);
        $this->assertSame('due', $atOpen['status']);
        $this->assertTrue($atOpen['can_submit']);
        $this->assertTrue($untilMidnight['can_submit']);
        $this->assertSame('2026-12-17 01:00:00', $slot['closes_at']);
    }

    public function testFirstEventWinsWhenMultipleCheckpointRowsExist(): void
    {
        $first = SamplerTrackingCheckpoint::firstEventForSlot([
            ['id' => 2, 'event_type' => 'checkpoint', 'checkpoint_key' => '2026-12-16T20:00', 'event_at' => '2026-12-16 20:20:00'],
            ['id' => 1, 'event_type' => 'checkpoint', 'checkpoint_key' => '2026-12-16T20:00', 'event_at' => '2026-12-16 20:05:00'],
        ], '2026-12-16T20:00');

        $this->assertSame('2026-12-16 20:05:00', $first['event_at']);
    }
}
