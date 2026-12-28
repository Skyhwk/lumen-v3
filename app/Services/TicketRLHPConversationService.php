<?php

namespace App\Services;

use App\Jobs\SendTicketProgrammingConversationJob;
use App\Models\MasterKaryawan;
use App\Models\TicketRLHP;
use App\Models\TicketRLHPConversation;
use App\Models\TicketRLHPConversationRead;
use Carbon\Carbon;

class TicketRLHPConversationService
{
    const TC_DEPARTMENT_ID = 22;
    const IT_DEPARTMENT_ID = 7;
    const EXCLUDED_USERS = [10, 15, 93, 123];

    public static function resolveSenderRole($departmentId)
    {
        $dept = (int) $departmentId;

        return in_array($dept, [self::TC_DEPARTMENT_ID, self::IT_DEPARTMENT_ID], true)
            ? 'admin'
            : 'requester';
    }

    public static function isConversationClosed($status)
    {
        return in_array($status, ['VOID', 'DONE', 'REJECT'], true);
    }

    public static function isConversationOpen($status)
    {
        return ! self::isConversationClosed($status)
            && ! in_array($status, ['WAITING PROCESS'], true);
    }

    public static function createMessage($ticket, $senderId, $senderName, $senderRole, $message, $attachment = null)
    {
        $conversation = TicketRLHPConversation::create([
            'ticket_r_lhp_id' => $ticket->id,
            'sender_id' => $senderId,
            'sender_name' => $senderName,
            'sender_role' => $senderRole,
            'message' => $message,
            'attachment' => $attachment,
            'created_at' => Carbon::now()->format('Y-m-d H:i:s'),
        ]);

        self::notifyParticipants($ticket, $conversation, $senderId);

        return $conversation;
    }

    public static function formatConversation(TicketRLHPConversation $item, $currentUserId)
    {
        return [
            'id' => $item->id,
            'ticket_r_lhp_id' => $item->ticket_r_lhp_id,
            'sender_id' => $item->sender_id,
            'sender_name' => $item->sender_name,
            'sender_role' => $item->sender_role,
            'message' => $item->message,
            'attachment' => $item->attachment,
            'attachment_url' => $item->attachment
                ? 'ticket_rlhp/conversation/' . $item->attachment
                : null,
            'created_at' => $item->created_at,
            'is_own' => (int) $item->sender_id === (int) $currentUserId,
        ];
    }

    public static function getUnreadCount($ticketId, $userId)
    {
        $lastReadId = TicketRLHPConversationRead::where('ticket_r_lhp_id', $ticketId)
            ->where('user_id', $userId)
            ->value('last_read_message_id') ?? 0;

        return TicketRLHPConversation::where('ticket_r_lhp_id', $ticketId)
            ->where('id', '>', $lastReadId)
            ->where(function ($query) use ($userId) {
                $query->where('sender_id', '!=', $userId)
                    ->orWhereNull('sender_id');
            })
            ->count();
    }

    public static function markAsRead($ticketId, $userId)
    {
        $latestMessageId = TicketRLHPConversation::where('ticket_r_lhp_id', $ticketId)
            ->max('id') ?? 0;

        $read = TicketRLHPConversationRead::where('ticket_r_lhp_id', $ticketId)
            ->where('user_id', $userId)
            ->first();

        if ($read) {
            $read->last_read_message_id = $latestMessageId;
            $read->updated_at = Carbon::now()->format('Y-m-d H:i:s');
            $read->save();

            return;
        }

        TicketRLHPConversationRead::create([
            'ticket_r_lhp_id' => $ticketId,
            'user_id' => $userId,
            'last_read_message_id' => $latestMessageId,
            'updated_at' => Carbon::now()->format('Y-m-d H:i:s'),
        ]);
    }

    public static function getParticipantIds(TicketRLHP $ticket)
    {
        $participants = [];

        $creator = MasterKaryawan::where('nama_lengkap', $ticket->created_by)
            ->where('is_active', true)
            ->value('id');
        if ($creator) {
            $participants[] = $creator;
        }

        if (! empty($ticket->request_by) && $ticket->request_by !== $ticket->created_by) {
            $requester = MasterKaryawan::where('nama_lengkap', $ticket->request_by)
                ->where('is_active', true)
                ->value('id');
            if ($requester) {
                $participants[] = $requester;
            }
        }

        $tcUsers = MasterKaryawan::where('id_department', self::TC_DEPARTMENT_ID)
            ->whereNotIn('id', self::EXCLUDED_USERS)
            ->where('is_active', true)
            ->pluck('id')
            ->toArray();

        return array_values(array_unique(array_merge($participants, $tcUsers)));
    }

    public static function notifyParticipants(TicketRLHP $ticket, TicketRLHPConversation $conversation, $excludeUserId = null)
    {
        $participantIds = self::getParticipantIds($ticket);

        if ($excludeUserId) {
            $participantIds = array_values(array_filter(
                $participantIds,
                fn ($id) => (int) $id !== (int) $excludeUserId
            ));
        }

        if (empty($participantIds)) {
            return;
        }

        $users = MasterKaryawan::whereIn('id', $participantIds)
            ->where('is_active', true)
            ->get(['id']);

        $formatted = self::formatConversation($conversation, 0);
        $formatted['is_own'] = false;

        $payload = [
            'type' => 'ticket_rlhp_conversation',
            'ticket_id' => $ticket->id,
            'conversation' => $formatted,
        ];

        $job = new SendTicketProgrammingConversationJob([
            'data' => $payload,
            'users' => $users,
        ]);

        $job->handle();
    }

    public static function notifyConversationClosed(TicketRLHP $ticket, $closedBy)
    {
        $participantIds = self::getParticipantIds($ticket);
        if (empty($participantIds)) {
            return;
        }

        $users = MasterKaryawan::whereIn('id', $participantIds)
            ->where('is_active', true)
            ->get(['id']);

        $payload = [
            'type' => 'ticket_rlhp_conversation_closed',
            'ticket_id' => $ticket->id,
            'status' => $ticket->status,
            'closed_by' => $closedBy,
        ];

        $job = new SendTicketProgrammingConversationJob([
            'data' => $payload,
            'users' => $users,
        ]);

        $job->handle();
    }
}
