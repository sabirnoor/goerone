<?php

namespace App\Console\Commands;

use App\Models\SupportSlaRule;
use App\Models\SupportTicket;
use App\Services\Support\SupportNotifier;
use App\Services\Support\TicketService;
use App\Services\Support\TicketWorkflow;
use Illuminate\Console\Command;

/** Scheduled every 5 minutes: SLA warnings, breaches, auto-escalation to admin, auto-close of resolved tickets. */
class SupportMonitorSla extends Command
{
    protected $signature = 'support:monitor-sla';
    protected $description = 'SLA warnings / breaches, auto-escalate and auto-close support tickets';

    public function handle(): int
    {
        $open = fn () => SupportTicket::whereNotIn('status', SupportTicket::FINISHED);

        // 1. warning: resolution due within 30 minutes
        $open()->whereNull('sla_warned_at')->whereNull('sla_breached_at')
            ->whereBetween('resolution_due_at', [now(), now()->addMinutes(30)])
            ->each(function (SupportTicket $t) {
                $t->update(['sla_warned_at' => now()]);
                SupportNotifier::notify('sla_warning', $t);
            });

        // 2. breach: first response or resolution deadline passed
        $open()->whereNull('sla_breached_at')->where(function ($w) {
            $w->where('resolution_due_at', '<', now())
              ->orWhere(fn ($x) => $x->whereNull('first_response_at')->where('first_response_due_at', '<', now()));
        })->each(function (SupportTicket $t) {
            $t->update(['sla_breached_at' => now()]);
            TicketService::log($t, null, 'sla_breached', null, now()->toDateTimeString());
            SupportNotifier::notify('sla_breached', $t);
        });

        // 3. escalate level 1 -> admin
        $open()->where('status', '!=', SupportTicket::ESCALATED)->where('status', '!=', SupportTicket::RESOLUTION_PROPOSED)
            ->whereNotNull('escalation_due_at')->where('escalation_due_at', '<', now())
            ->each(function (SupportTicket $t) {
                try { TicketWorkflow::escalate(null, $t, 'auto: escalation SLA passed'); }
                catch (\Throwable $e) { $this->warn("{$t->ticket_no}: {$e->getMessage()}"); }
            });

        // 4. auto-close resolved tickets nobody reopened
        SupportTicket::where('status', SupportTicket::RESOLVED)->whereNotNull('resolved_at')->each(function (SupportTicket $t) {
            $rule = SupportSlaRule::where('AgencyID', $t->AgencyID)->where('priority', $t->priority)->first();
            if ($rule && $rule->auto_close_days > 0 && $t->resolved_at->copy()->addDays($rule->auto_close_days)->isPast()) {
                try { TicketWorkflow::close(null, $t, null, true); }
                catch (\Throwable $e) { $this->warn("{$t->ticket_no}: {$e->getMessage()}"); }
            }
        });

        return self::SUCCESS;
    }
}