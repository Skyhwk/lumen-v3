<?php

namespace App\Services;

use App\Jobs\SendTicketProgrammingConversationJob;
use App\Models\MasterKaryawan;
use App\Models\TicketSampling;
use App\Models\TicketSamplingConversation;
use App\Models\TicketSamplingConversationRead;
use Carbon\Carbon;

class TicketSamplingConversationService
{
    public static function isClosed(TicketSampling $ticket): bool
    {
        return in_array($ticket->status, ['VOID', 'DONE', 'REJECT'], true);
    }

    public static function isOpen(TicketSampling $ticket): bool
    {
        return !self::isClosed($ticket) && $ticket->status !== 'WAITING PROCESS';
    }

    public static function unreadCountQuery(int $userId)
    {
        $lastRead = TicketSamplingConversationRead::query()
            ->select('last_read_message_id')
            ->whereColumn('ticket_sampling_id', 'ticket_sampling.id')
            ->where('user_id', $userId);

        return TicketSamplingConversation::query()
            ->selectRaw('COUNT(*)')
            ->whereColumn('ticket_sampling_id', 'ticket_sampling.id')
            ->whereRaw('ticket_sampling_conversations.id > COALESCE((' . $lastRead->toSql() . '), 0)', $lastRead->getBindings())
            ->where(function ($query) use ($userId) {
                $query->where('sender_id', '!=', $userId)->orWhereNull('sender_id');
            });
    }

    public static function markAsRead(TicketSampling $ticket, int $userId): void
    {
        $latestId = TicketSamplingConversation::where('ticket_sampling_id', $ticket->id)->max('id') ?? 0;
        TicketSamplingConversationRead::updateOrCreate(
            ['ticket_sampling_id' => $ticket->id, 'user_id' => $userId],
            ['last_read_message_id' => $latestId, 'updated_at' => Carbon::now()]
        );
    }

    public static function format(TicketSamplingConversation $item, int $userId): array
    {
        return [
            'id' => $item->id,
            'ticket_sampling_id' => $item->ticket_sampling_id,
            'sender_id' => $item->sender_id,
            'sender_name' => $item->sender_name,
            'sender_role' => $item->sender_role,
            'message' => $item->message,
            'attachment' => $item->attachment,
            'attachment_url' => $item->attachment ? 'ticket_sampling/conversation/' . $item->attachment : null,
            'created_at' => $item->created_at,
            'is_own' => (int) $item->sender_id === $userId,
        ];
    }

    public static function publish(TicketSampling $ticket, array $teamIds, array $event, ?int $excludeUserId = null): void
    {
        try {
            $creatorIds = MasterKaryawan::where('nama_lengkap', $ticket->created_by)
                ->where('is_active', true)
                ->pluck('id')
                ->all();
            $supervisorIds = GetAtasan::where('nama_lengkap', $ticket->created_by)->get()->pluck('id')->all();
            $participantIds = array_unique(array_merge($creatorIds, $supervisorIds, $teamIds));
            $users = MasterKaryawan::whereIn('id', $participantIds)
                ->where('is_active', true)
                ->when($excludeUserId !== null, function ($query) use ($excludeUserId) {
                    $query->where('id', '!=', $excludeUserId);
                })
                ->get(['id']);

            if ($users->isNotEmpty()) {
                (new SendTicketProgrammingConversationJob([
                    'data' => $event + ['ticket_id' => $ticket->id],
                    'users' => $users,
                ]))->handle();
            }
        } catch (\Throwable $error) {
            report($error);
        }
    }
}
