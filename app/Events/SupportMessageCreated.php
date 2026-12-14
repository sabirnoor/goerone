<?php

namespace App\Events;

use App\Models\SupportTicketMessage;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Live support chat: a message was added to a ticket.
 *
 *   private-support.ticket.{id}           public conversation  (requester + staff)
 *   private-support.ticket.{id}.internal  internal notes only  (admin / staff)
 *
 * Internal notes never go on the requester's channel. Who may listen is decided
 * in routes/channels.php using the same SupportAccess rules as the API.
 * Payload "message" has the same shape as the messages in /support/tickets/show.
 */
class SupportMessageCreated implements ShouldBroadcastNow
{
    public function __construct(public SupportTicketMessage $message) {}

    public function broadcastOn(): array
    {
        $id = (int) $this->message->ticket_id;

        return [new PrivateChannel(
            $this->message->is_internal ? "support.ticket.{$id}.internal" : "support.ticket.{$id}"
        )];
    }

    public function broadcastAs(): string
    {
        return 'message.created';
    }

    public function broadcastWith(): array
    {
        return [
            'ticket_id' => (int) $this->message->ticket_id,
            'message' => $this->message->toArray(),
        ];
    }
}
