<?php

namespace App\Services\Support;

use App\Models\NotificationMaster;
use App\Models\SupportTicket;
use App\Models\SupportTicketMessage;
use App\Services\NotifyMasterBellIcon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Single hook point for every support notification. Channel today: the in-app bell (NotifyMasterBellIcon).
 * WhatsApp / mail: add them inside deliver() later - recipients and payload are already worked out here.
 *
 * Who is told (rules you gave):
 *   - admin of the agency ........ every event on every ticket
 *   - staff assigned to the ticket  every event on that ticket
 *   - the store / customer ....... any activity on their ticket (except internal-only events)
 * The person who did the action is never notified about their own action (ctx['by']).
 * Internal notes never notify anyone outside staff (the caller does not even fire an event for them).
 *
 * notify() never throws, so it is safe inside the ticket workflow.
 */
class SupportNotifier
{
    /** event => bell type key in config/notification_master.php (see config/notification_master.support_types.php) */
    public const EVENTS = [
        'ticket_created' => 'support_ticket_created',
        'ticket_assigned' => 'support_ticket_assigned',
        'ticket_unassigned' => 'support_ticket_unassigned',
        'new_message' => 'support_new_message',
        'status_changed' => 'support_status_changed',
        'info_requested' => 'support_info_requested',
        'resolution_proposed' => 'support_resolution_proposed',
        'resolution_rejected' => 'support_resolution_rejected',
        'resolved' => 'support_resolved',
        'closed' => 'support_closed',
        'reopened' => 'support_reopened',
        'escalated' => 'support_escalated',
        'sla_warning' => 'support_sla_warning',
        'sla_breached' => 'support_sla_breached',
    ];

    /** staff-side events: the store / customer is not told about these */
    private const INTERNAL_ONLY = ['ticket_unassigned', 'resolution_proposed', 'resolution_rejected', 'escalated', 'sla_warning', 'sla_breached'];

    /** events that should only ever be sent once per person per ticket */
    private const ONCE = ['sla_warning', 'sla_breached', 'escalated'];

    /** @param array{by?: ?SupportActor, message?: SupportTicketMessage} $ctx */
    public static function notify(string $event, SupportTicket $t, array $ctx = []): void
    {
        try {
            if (!isset(self::EVENTS[$event])) return;
            $by = $ctx['by'] ?? null;

            foreach (self::recipients($event, $t) as [$type, $id]) {
                if ($by && $by->type === $type && (int) $by->id === (int) $id) continue;   // not about their own action
                self::deliver($type, (int) $id, $event, $t, $ctx['message'] ?? null);
            }
        } catch (\Throwable $e) {
            Log::warning('support notify failed: ' . $e->getMessage());
        }
    }

    /** @return array<int, array{0:string,1:int}>  [bell recipient_type (admin|staff|store|customer), id] */
    private static function recipients(string $event, SupportTicket $t): array
    {
        $r = [['admin', $t->AgencyID]];                                           // admin: all tickets (AgencyID == admin user id)
        if ($t->assigned_to) $r[] = ['staff', $t->assigned_to];                   // assigned staff
        if (!in_array($event, self::INTERNAL_ONLY, true)) {                       // requester: any activity
            $r[] = $t->raised_by_type === 'store' ? ['store', $t->store_id] : ['customer', $t->customer_id];
        }
        return array_values(array_filter($r, fn ($x) => $x[1]));
    }

    /** Bell today. WhatsApp / mail later: call your GoerOneNotifier here as well. */
    private static function deliver(string $recipientType, int $recipientId, string $event, SupportTicket $t, ?SupportTicketMessage $m = null): void
    {
        $payload = [
            'ticket_id' => $t->id,
            'ticket_no' => $t->ticket_no,
            'subject' => $t->subject,
            'status' => $t->status,
            'status_label' => ucwords(str_replace('_', ' ', $t->status)),
            'ticket_type' => $t->ticket_type,
            'action_url' => self::urlFor($recipientType, $t->id),     // each audience lands on its own screen
        ];

        $dedupe = in_array($event, self::ONCE, true) ? "support:{$event}:{$t->id}:{$recipientType}:{$recipientId}" : null;

        // Chat: keep ONE bell row per ticket per person - the latest message, on top, unread.
        if ($event === 'new_message') {
            $payload['sender'] = self::senderLabel($m, $t);
            $payload['preview'] = $m ? (Str::limit(trim((string) $m->message), 120) ?: 'Sent an attachment') : $t->subject;
            $dedupe = "support:chat:{$t->id}:{$recipientType}:{$recipientId}";
            self::dropOld($dedupe);
        }

        app(NotifyMasterBellIcon::class)->send(self::EVENTS[$event], $recipientType, $recipientId, (int) $t->AgencyID, $payload, $dedupe);
    }

    /** Who wrote it, as the recipient should read it. */
    private static function senderLabel(?SupportTicketMessage $m, SupportTicket $t): string
    {
        return match ($m?->sender_type) {
            'admin', 'staff' => 'GoerOne Support',
            'store' => (string) (DB::table('stores')->where('id', $t->store_id)->value('store_name') ?: 'Store'),
            'customer' => 'Customer',
            default => 'New message',
        };
    }

    /** Removes the earlier chat notification for this ticket + person (the new one replaces it). */
    private static function dropOld(string $dedupe): void
    {
        try {
            $ids = NotificationMaster::where('dedupe_key', $dedupe)->pluck('id');
            if ($ids->isEmpty()) return;
            NotificationMaster::whereIn('id', $ids)->delete();
            try {
                DB::table('store_staff_notification_reads')->whereIn('notification_id', $ids)->delete();
            } catch (\Throwable $e) {
                // table only exists where store staff login is installed
            }
        } catch (\Throwable $e) {
            Log::warning('support chat bell cleanup failed: ' . $e->getMessage());
        }
    }

    private static function urlFor(string $recipientType, int $ticketId): string
    {
        return match ($recipientType) {
            'store' => "/store-panel/support/{$ticketId}",
            'customer' => "/web/help-support/{$ticketId}",
            default => "/support/tickets/{$ticketId}",                // admin + staff
        };
    }
}