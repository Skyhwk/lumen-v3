<?php

namespace App\Services;

use Carbon\Carbon;

/**
 * Checkpoint malam untuk pekerjaan 1×24 jam ke atas.
 * Slot: 20:00, 23:00, 01:00, 04:00 per malam. Pertim, first-win, late > 30 menit.
 */
class SamplerTrackingCheckpoint
{
    public const EVENT_TYPE = 'checkpoint';
    public const GRACE_MINUTES = 30;
    public const SLOTS = [
        ['time' => '20:00:00', 'label' => '20.00', 'day_offset' => 0],
        ['time' => '23:00:00', 'label' => '23.00', 'day_offset' => 0],
        ['time' => '01:00:00', 'label' => '01.00', 'day_offset' => 1],
        ['time' => '04:00:00', 'label' => '04.00', 'day_offset' => 1],
    ];

    public static function requiresCheckpoint($memberOrDuration): bool
    {
        $duration = is_numeric($memberOrDuration)
            ? (int) $memberOrDuration
            : SamplerTrackingActivity::duration($memberOrDuration);

        // durasi 2 = 1×24 jam, 3 = 2×24 jam, dst.
        return $duration >= 2;
    }

    public static function nightCount($memberOrDuration): int
    {
        $duration = is_numeric($memberOrDuration)
            ? (int) $memberOrDuration
            : SamplerTrackingActivity::duration($memberOrDuration);

        return self::requiresCheckpoint($duration) ? max(1, $duration - 1) : 0;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function slotsForDate($sessionDate, $duration): array
    {
        $nights = self::nightCount($duration);
        if ($nights <= 0 || !$sessionDate) {
            return [];
        }

        $start = Carbon::parse($sessionDate, 'Asia/Jakarta')->startOfDay();
        $slots = [];
        $index = 1;

        for ($night = 0; $night < $nights; $night++) {
            foreach (self::SLOTS as $slot) {
                $scheduled = $start->copy()->addDays($night + (int) $slot['day_offset'])->setTimeFromTimeString($slot['time']);
                $slots[] = [
                    'index' => $index,
                    'night' => $night + 1,
                    'label' => 'Checkpoint ' . $slot['label'],
                    'slot_time' => substr($slot['time'], 0, 5),
                    'scheduled_at' => $scheduled->toDateTimeString(),
                    'checkpoint_key' => $scheduled->format('Y-m-d\TH:i'),
                    'on_time_until' => $scheduled->copy()->addMinutes(self::GRACE_MINUTES)->toDateTimeString(),
                ];
                $index++;
            }
        }

        foreach ($slots as $i => $slot) {
            $next = $slots[$i + 1]['scheduled_at'] ?? null;
            $close = $next
                ? Carbon::parse($next, 'Asia/Jakarta')
                : Carbon::parse($slot['scheduled_at'], 'Asia/Jakarta')->copy()->setTime(20, 0, 0);
            if (!$next && $close->lte(Carbon::parse($slot['scheduled_at'], 'Asia/Jakarta'))) {
                $close->addDay();
            }
            $slots[$i]['closes_at'] = $close->toDateTimeString();
        }

        return $slots;
    }

    public static function slotByKey($sessionDate, $duration, $checkpointKey): ?array
    {
        foreach (self::slotsForDate($sessionDate, $duration) as $slot) {
            if ($slot['checkpoint_key'] === $checkpointKey) {
                return $slot;
            }
        }

        return null;
    }

    public static function firstEventForSlot($events, string $checkpointKey)
    {
        return collect($events)
            ->filter(function ($event) use ($checkpointKey) {
                $type = is_array($event) ? ($event['event_type'] ?? null) : ($event->event_type ?? null);
                $key = is_array($event) ? ($event['checkpoint_key'] ?? null) : ($event->checkpoint_key ?? null);

                return $type === self::EVENT_TYPE && (string) $key === (string) $checkpointKey;
            })
            ->sortBy(function ($event) {
                $at = is_array($event) ? ($event['event_at'] ?? '') : ($event->event_at ?? '');
                $id = is_array($event) ? ($event['id'] ?? 0) : ($event->id ?? 0);

                return sprintf('%s-%010d', $at, (int) $id);
            })
            ->first();
    }

    public static function statusForSlot(array $slot, $event, $now = null, $checkoutAt = null): array
    {
        $now = $now ? Carbon::parse($now, 'Asia/Jakarta') : Carbon::now('Asia/Jakarta');
        $open = Carbon::parse($slot['scheduled_at'], 'Asia/Jakarta');
        $onTimeUntil = Carbon::parse($slot['on_time_until'], 'Asia/Jakarta');
        $close = Carbon::parse($slot['closes_at'], 'Asia/Jakarta');
        if ($checkoutAt) {
            $checkout = Carbon::parse($checkoutAt, 'Asia/Jakarta');
            if ($checkout->lt($close) && $checkout->gte($open)) {
                $close = $checkout;
            }
        }

        $eventAt = null;
        if ($event) {
            $raw = is_array($event) ? ($event['event_at'] ?? null) : ($event->event_at ?? null);
            if ($raw) {
                $eventAt = Carbon::parse($raw, 'Asia/Jakarta');
            }
        }

        if ($eventAt) {
            $late = $eventAt->gt($onTimeUntil);
            $windowOpen = $now->gte($open) && $now->lt($close);
            return [
                'status' => $late ? 'late' : 'on_time',
                'status_label' => $late ? 'Terlambat' : 'Tepat waktu',
                'can_submit' => $windowOpen,
                'is_open' => $windowOpen,
            ];
        }

        if ($now->lt($open)) {
            return [
                'status' => 'pending',
                'status_label' => 'Belum waktunya',
                'can_submit' => false,
                'is_open' => false,
            ];
        }

        if ($now->gte($close)) {
            return [
                'status' => 'missed',
                'status_label' => 'Tidak mengisi',
                'can_submit' => false,
                'is_open' => false,
            ];
        }

        $lateWindow = $now->gt($onTimeUntil);

        return [
            'status' => $lateWindow ? 'late_open' : 'due',
            'status_label' => $lateWindow ? 'Terlambat — isi checkpoint' : 'Isi checkpoint',
            'can_submit' => true,
            'is_open' => true,
        ];
    }

    public static function attachToSessions($sessions, $now = null)
    {
        return collect($sessions)->map(function ($session) use ($now) {
            $session->checkpoints = self::forSession($session, $now);
            $session->requires_checkpoint = self::sessionRequires($session);
            return $session;
        })->values();
    }

    public static function forSession($session, $now = null): array
    {
        $members = collect($session->activeMembers ?? $session->teamMembers ?? []);
        $duration = $members->map(function ($member) {
            return SamplerTrackingActivity::duration($member);
        })->max() ?: (int) ($session->durasi ?? 0);

        if (!self::requiresCheckpoint($duration)) {
            return [];
        }

        $events = $members->flatMap(function ($member) {
            return collect($member->events ?? []);
        });
        $checkoutAt = self::firstCheckoutAt($events);
        $slots = self::slotsForDate($session->tanggal_sampling ?? null, $duration);

        $mapped = array_map(function ($slot) use ($events, $now, $checkoutAt) {
            $event = self::firstEventForSlot($events, $slot['checkpoint_key']);
            $status = self::statusForSlot($slot, $event, $now, $checkoutAt);

            return array_merge($slot, $status, [
                'event_at' => $event ? (is_array($event) ? ($event['event_at'] ?? null) : $event->event_at) : null,
                'photo' => $event ? (is_array($event) ? ($event['photo'] ?? null) : $event->photo) : null,
                'photos' => $event ? (is_array($event) ? ($event['photos'] ?? null) : $event->photos) : null,
                'triggered_by' => $event
                    ? (is_array($event)
                        ? ($event['triggered_by']['name'] ?? null)
                        : optional($event->triggeredBy ?? null)->sampler_name)
                    : null,
            ]);
        }, $slots);

        return $mapped;
    }

    public static function forTrackingRow(array $row, $now = null): array
    {
        $duration = collect($row['members'] ?? [])->map(function ($member) {
            return is_object($member)
                ? SamplerTrackingActivity::duration($member)
                : (int) ($member['effective_duration'] ?? $member['durasi_personal'] ?? $member['duration'] ?? $member['durasi'] ?? 0);
        })->max();

        if (!$duration) {
            $duration = (int) preg_replace('/\D+/', '', (string) ($row['durasi'] ?? 0));
        }

        $session = (object) [
            'tanggal_sampling' => $row['tanggal_sampling'] ?? null,
            'durasi' => $duration,
            'activeMembers' => collect($row['members'] ?? [])->map(function ($member) use ($row) {
                if (is_object($member)) {
                    return $member;
                }
                $obj = (object) $member;
                $obj->events = collect($row['events'] ?? [])->filter(function ($event) use ($member) {
                    $eventMember = is_array($event)
                        ? ($event['sampler_tracking_member_id'] ?? null)
                        : ($event->sampler_tracking_member_id ?? null);
                    return (string) $eventMember === (string) ($member['id'] ?? '');
                })->values();
                return $obj;
            }),
        ];

        if (collect($session->activeMembers)->every(function ($member) {
            return collect($member->events ?? [])->isEmpty();
        })) {
            foreach ($session->activeMembers as $member) {
                $member->events = collect($row['events'] ?? []);
            }
        }

        return self::forSession($session, $now);
    }

    public static function openSlot(array $checkpoints): ?array
    {
        foreach ($checkpoints as $slot) {
            if (!empty($slot['is_open']) && empty($slot['event_at']) && !empty($slot['can_submit'])) {
                return $slot;
            }
        }

        foreach ($checkpoints as $slot) {
            if (!empty($slot['is_open'])) {
                return $slot;
            }
        }

        return null;
    }

    private static function sessionRequires($session): bool
    {
        $members = collect($session->activeMembers ?? $session->teamMembers ?? []);
        $duration = $members->map(function ($member) {
            return SamplerTrackingActivity::duration($member);
        })->max() ?: (int) ($session->durasi ?? 0);

        return self::requiresCheckpoint($duration);
    }

    private static function firstCheckoutAt($events)
    {
        $checkout = collect($events)
            ->filter(function ($event) {
                $type = is_array($event) ? ($event['event_type'] ?? null) : ($event->event_type ?? null);
                return $type === 'checkout';
            })
            ->sortBy(function ($event) {
                return is_array($event) ? ($event['event_at'] ?? '') : ($event->event_at ?? '');
            })
            ->first();

        if (!$checkout) {
            return null;
        }

        return is_array($checkout) ? ($checkout['event_at'] ?? null) : ($checkout->event_at ?? null);
    }
}
