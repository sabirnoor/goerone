<?php

namespace App\Services\Support;

use App\Events\SupportMessageCreated;
use App\Models\SupportTicketMessage;
use Illuminate\Support\Facades\Log;

/**
 * Pushes support activity to the socket server (Soketi).
 * Best effort: a broadcast failure is logged and never breaks the API call -
 * the message is already saved and clients still get it on their next refresh.
 */
class SupportRealtime
{
    public static function messageCreated(SupportTicketMessage $m): void
    {
        if (!self::enabled()) return;

        try {
            event(new SupportMessageCreated($m));
        } catch (\Throwable $e) {
            Log::warning('support realtime broadcast failed: ' . $e->getMessage(), ['message_id' => $m->id]);
        }
    }

    /** Only when a real broadcaster is configured (not log / null). */
    private static function enabled(): bool
    {
        return !in_array(config('broadcasting.default'), [null, '', 'null', 'log'], true);
    }
}
