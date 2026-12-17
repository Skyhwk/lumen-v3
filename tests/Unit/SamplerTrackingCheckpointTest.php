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

    public function testOneNightHasFourSlotsIncludingElevenPm(): void
    {
        $slots = SamplerTrackingCheckpoint::slotsForDate('2026-12-16', 2);
        $this->assertCount(4, $slots);
        $this->assertSame('2026-12-16T20:00', $slots[0]['checkpoint_key']);
        $this->assertSame('2026-12-16T23:00', $slots[1]['checkpoint_key']);
        $this->assertSame('2026-12-17T01:00', $slots[2]['checkpoint_key']);
        $this->assertSame('2026-12-17T04:00', $slots[3]['checkpoint_key']);
        $this->assertSame('2026-12-16 23:00:00', $slots[0]['closes_at']);
        $this->assertSame('2026-12-17 01:00:00', $slots[1]['closes_at']);
    }

    public function testTwoByTwentyFourHoursHasTwoNights(): void
    {
        $slots = SamplerTrackingCheckpoint::slotsForDate('2026-12-16', 3);
        $this->assertCount(8, $slots);
        $this->assertSame(1, $slots[0]['night']);
        $this->assertSame('2026-12-16T20:00', $slots[0]['checkpoint_key']);
        $this->assertSame(2, $slots[4]['night']);
        $this->assertSame('2026-12-17T20:00', $slots[4]['checkpoint_key']);
        $this->assertSame('2026-12-18T04:00', $slots[7]['checkpoint_key']);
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

        $stillOpen = SamplerTrackingCheckpoint::statusForSlot($slot, null, '2026-12-16 22:59:00');
        $this->assertSame('late_open', $stillOpen['status']);
        $this->assertTrue($stillOpen['can_submit']);

        $missed = SamplerTrackingCheckpoint::statusForSlot($slot, null, '2026-12-16 23:00:00');
        $this->assertSame('missed', $missed['status']);
        $this->assertFalse($missed['can_submit']);

        $eleven = SamplerTrackingCheckpoint::slotsForDate('2026-12-16', 2)[1];
        $elevenDue = SamplerTrackingCheckpoint::statusForSlot($eleven, null, '2026-12-16 23:05:00');
        $this->assertSame('due', $elevenDue['status']);
        $this->assertTrue($elevenDue['can_submit']);
        $elevenLate = SamplerTrackingCheckpoint::statusForSlot($eleven, null, '2026-12-16 23:31:00');
        $this->assertSame('late_open', $elevenLate['status']);
        $elevenStillOpen = SamplerTrackingCheckpoint::statusForSlot($eleven, null, '2026-12-17 00:59:00');
        $this->assertTrue($elevenStillOpen['can_submit']);
        $elevenMissed = SamplerTrackingCheckpoint::statusForSlot($eleven, null, '2026-12-17 01:00:00');
        $this->assertSame('missed', $elevenMissed['status']);
    }

    public function testFilledEventKeepsFirstTimestampStatus(): void
    {
        $slot = SamplerTrackingCheckpoint::slotsForDate('2026-12-16', 2)[0];
        $onTime = SamplerTrackingCheckpoint::statusForSlot($slot, ['event_at' => '2026-12-16 20:12:00'], '2026-12-16 21:00:00');
        $late = SamplerTrackingCheckpoint::statusForSlot($slot, ['event_at' => '2026-12-16 20:45:00'], '2026-12-16 21:00:00');

        $this->assertSame('on_time', $onTime['status']);
        $this->assertSame('late', $late['status']);
        $this->assertTrue($onTime['can_submit']);
        $this->assertTrue($onTime['is_open']);
        $this->assertTrue($late['can_submit']);
    }

    public function testCheckpointCannotBeFilledBeforeSlotTime(): void
    {
        $slot = SamplerTrackingCheckpoint::slotsForDate('2026-12-16', 2)[0];
        $before = SamplerTrackingCheckpoint::statusForSlot($slot, null, '2026-12-16 14:20:00');
        $atOpen = SamplerTrackingCheckpoint::statusForSlot($slot, null, '2026-12-16 20:00:00');
        $untilEleven = SamplerTrackingCheckpoint::statusForSlot($slot, null, '2026-12-16 22:59:00');

        $this->assertSame('pending', $before['status']);
        $this->assertSame('Belum waktunya', $before['status_label']);
        $this->assertFalse($before['can_submit']);
        $this->assertFalse($before['is_open']);
        $this->assertSame('due', $atOpen['status']);
        $this->assertTrue($atOpen['can_submit']);
        $this->assertTrue($untilEleven['can_submit']);
        $this->assertSame('2026-12-16 23:00:00', $slot['closes_at']);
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
