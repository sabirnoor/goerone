<?php

namespace App\Services\Support;

use App\Models\SupportSlaRule;
use App\Models\SupportTicket;
use Carbon\Carbon;

class SlaService
{
    public static function rule(int $agencyId, string $priority): ?SupportSlaRule
    {
        return SupportSlaRule::where('AgencyID', $agencyId)->where('priority', $priority)->where('is_active', 1)->first();
    }

    /**
     * Single place that turns "N minutes" into a due date.
     * Calendar minutes today; business hours / holidays go ONLY here later.
     */
    public static function addMinutes(Carbon $from, int $minutes): Carbon
    {
        return $from->copy()->addMinutes($minutes);
    }

    /** (Re)start the SLA clock from $from. No rule configured = no deadlines. */
    public static function start(SupportTicket $t, ?Carbon $from = null): void
    {
        $from = $from ?: now();
        $rule = self::rule($t->AgencyID, $t->priority);
        if (!$rule) {
            $t->forceFill(['first_response_due_at' => null, 'resolution_due_at' => null, 'escalation_due_at' => null]);
            return;
        }
        $t->forceFill([
            'first_response_due_at' => $t->first_response_at ? null : self::addMinutes($from, $rule->first_response_minutes),
            'resolution_due_at' => self::addMinutes($from, $rule->resolution_minutes),
            'escalation_due_at' => self::addMinutes($from, $rule->escalation_minutes),
            'sla_warned_at' => null,
        ]);
    }

    public static function status(SupportTicket $t): string
    {
        if ($t->sla_breached_at) return 'breached';
        if ($t->isFinished() || !$t->resolution_due_at) return 'ok';
        return now()->gt($t->resolution_due_at) ? 'breached' : 'on_track';
    }
}