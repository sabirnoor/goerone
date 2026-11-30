<?php

namespace App\Services\Support;

use App\Models\SupportTicket;
use Illuminate\Support\Facades\Log;

/**
 * Single hook point. Every notification the spec lists funnels through notify().
 * For now it only logs; add WhatsApp / mail / existing notification_master insert inside send().
 *
 * recipients() already works out WHO should hear about each event, so later you only add the channel.
 */
class SupportNotifier
{
    public const EVENTS = [
        'ticket_created', 'ticket_assigned', 'ticket_unassigned', 'new_message', 'status_changed',
        'info_requested', 'resolution_proposed', 'resolution_rejected', 'resolved', 'closed', 'reopened',
        'escalated', 'sla_warning', 'sla_breached',
    ];

    public static function notify(string $event, SupportTicket $t, array $ctx = []): void
    {
        try {
            foreach (self::recipients($event, $t, $ctx) as [$type, $id]) {
                self::send($type, (int) $id, $event, $t, $ctx);
            }
        } catch (\Throwable $e) {
            Log::warning('support notify failed: ' . $e->getMessage());   // notifications must never break the workflow
        }
    }

    /** @return array<int, array{0:string,1:int}>  [recipientType (admin|staff|store|customer), id] */
    private static function recipients(string $event, SupportTicket $t, array $ctx): array
    {
        $r = [];
        $requester = $t->raised_by_type === 'store' ? ['store', $t->store_id] : ['customer', $t->customer_id];
        $staff = $t->assigned_to ? ['staff', $t->assigned_to] : null;
        $rm = $t->relation_manager_id ? ['staff', $t->relation_manager_id] : null;
        $admin = ['admin', $t->AgencyID];

        switch ($event) {
            case 'ticket_created':      $r = [$requester, $staff, $rm]; break;
            case 'ticket_assigned':     $r = [$staff, $requester]; break;
            case 'ticket_unassigned':   $r = [$admin]; break;                    // nobody eligible -> tell admin
            case 'new_message':         $r = ($ctx['from'] ?? '') === 'requester' ? [$staff] : [$requester]; break;
            case 'status_changed':
            case 'info_requested':
            case 'resolved':
            case 'closed':              $r = [$requester, $rm]; break;
            case 'resolution_proposed': $r = [$admin]; break;                    // needs approval
            case 'resolution_rejected': $r = [$staff]; break;
            case 'reopened':            $r = [$staff, $rm, $admin]; break;
            case 'escalated':           $r = [$admin, $staff, $rm, $requester]; break;
            case 'sla_warning':         $r = [$staff]; break;
            case 'sla_breached':        $r = [$staff, $rm, $admin]; break;
        }
        return array_values(array_filter($r, fn ($x) => $x && $x[1]));
    }

    /** TODO: plug WhatsApp / mail / in-app (NotificationMasterController table) here. */
    private static function send(string $type, int $id, string $event, SupportTicket $t, array $ctx): void
    {
        Log::debug("support:{$event} -> {$type}#{$id} ticket {$t->ticket_no}");
    }
}