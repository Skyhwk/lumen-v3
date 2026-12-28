<?php

namespace App\Services;

use App\Jobs\SendTicketProgrammingConversationJob;
use App\Models\MasterKaryawan;
use App\Models\TicketTechnicalControl;
use App\Models\TicketTechnicalControlConversation;
use App\Models\TicketTechnicalControlConversationRead;
use Carbon\Carbon;

class TicketTechnicalControlConversationService
{
    const TECHNICAL_DEPARTMENT_ID = 17;

    public static function resolveSenderRole($departmentId)
    {
        return (int) $departmentId === self::TECHNICAL_DEPARTMENT_ID ? 'admin' : 'requester';
    }

    public static function isConversationClosed($status)
    {
        return in_array($status, ['VOID', 'DONE', 'REJECT']);
    }

    public static function isConversationOpen($status)
    {
        return !self::isConversationClosed($status) && !in_array($status, ['WAITING PROCESS']);
    }

    public static function createMessage($ticket, $senderId, $senderName, $senderRole, $message, $attachment = null)
    {
        $conversation = TicketTechnicalControlConversation::create([
            'ticket_technical_control_id' => $ticket->id,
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

    public static function formatConversation(TicketTechnicalControlConversation $item, $currentUserId)
    {
        return [
            'id' => $item->id,
            'ticket_technical_control_id' => $item->ticket_technical_control_id,
            'sender_id' => $item->sender_id,
            'sender_name' => $item->sender_name,
            'sender_role' => $item->sender_role,
            'message' => $item->message,
            'attachment' => $item->attachment,
            'attachment_url' => $item->attachment
                ? 'ticket_technical_control/conversation/' . $item->attachment
                : null,
            'created_at' => $item->created_at,
            'is_own' => (int) $item->sender_id === (int) $currentUserId,
        ];
    }

    public static function getUnreadCount($ticketId, $userId)
    {
        $lastReadId = TicketTechnicalControlConversationRead::where('ticket_technical_control_id', $ticketId)
            ->where('user_id', $userId)
            ->value('last_read_message_id') ?? 0;

        return TicketTechnicalControlConversation::where('ticket_technical_control_id', $ticketId)
            ->where('id', '>', $lastReadId)
            ->where(function ($query) use ($userId) {
                $query->where('sender_id', '!=', $userId)
                    ->orWhereNull('sender_id');
            })
            ->count();
    }

    public static function markAsRead($ticketId, $userId)
    {
        $latestMessageId = TicketTechnicalControlConversation::where('ticket_technical_control_id', $ticketId)
            ->max('id') ?? 0;

        $read = TicketTechnicalControlConversationRead::where('ticket_technical_control_id', $ticketId)
            ->where('user_id', $userId)
            ->first();

        if ($read) {
            $read->last_read_message_id = $latestMessageId;
            $read->updated_at = Carbon::now()->format('Y-m-d H:i:s');
            $read->save();
        } else {
            TicketTechnicalControlConversationRead::create([
                'ticket_technical_control_id' => $ticketId,
                'user_id' => $userId,
                'last_read_message_id' => $latestMessageId,
                'updated_at' => Carbon::now()->format('Y-m-d H:i:s'),
            ]);
        }
    }

    public static function getParticipantIds(TicketTechnicalControl $ticket)
    {
        $participants = [];

        $creator = MasterKaryawan::where('nama_lengkap', $ticket->created_by)
            ->where('is_active', true)
            ->value('id');
        if ($creator) {
            $participants[] = $creator;
        }

        $technicalUsers = MasterKaryawan::where('id_department', self::TECHNICAL_DEPARTMENT_ID)
            ->where('is_active', true)
            ->pluck('id')
            ->toArray();

        return array_values(array_unique(array_merge($participants, $technicalUsers)));
    }

    public static function notifyParticipants(TicketTechnicalControl $ticket, TicketTechnicalControlConversation $conversation, $excludeUserId = null)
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
            'type' => 'ticket_technical_control_conversation',
            'ticket_id' => $ticket->id,
            'conversation' => $formatted,
        ];

        $job = new SendTicketProgrammingConversationJob([
            'data' => $payload,
            'users' => $users,
        ]);

        $job->handle();
    }

    public static function notifyConversationClosed(TicketTechnicalControl $ticket, $closedBy)
    {
        $participantIds = self::getParticipantIds($ticket);
        if (empty($participantIds)) {
            return;
        }

        $users = MasterKaryawan::whereIn('id', $participantIds)
            ->where('is_active', true)
            ->get(['id']);

        $payload = [
            'type' => 'ticket_technical_control_conversation_closed',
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
