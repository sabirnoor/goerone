<?php

namespace App\Services\Support;

use App\Models\SupportTicket as T;
use Illuminate\Support\Facades\DB;

/**
 * All status changes live here: valid transitions, who may do them, audit, SLA, notifications.
 * Level 1 = staff, level 2 = admin. Nothing in here touches payments / settlements / rewards.
 */
class TicketWorkflow
{
    private const ALLOWED = [
        T::NEW => [T::ASSIGNED, T::IN_PROGRESS, T::ESCALATED],
        T::ASSIGNED => [T::IN_PROGRESS, T::AWAITING_CUSTOMER, T::AWAITING_VENDOR, T::ESCALATED, T::RESOLUTION_PROPOSED, T::RESOLVED],
        T::IN_PROGRESS => [T::AWAITING_CUSTOMER, T::AWAITING_VENDOR, T::ESCALATED, T::RESOLUTION_PROPOSED, T::RESOLVED],
        T::AWAITING_CUSTOMER => [T::IN_PROGRESS, T::ESCALATED],
        T::AWAITING_VENDOR => [T::IN_PROGRESS, T::ESCALATED],
        T::ESCALATED => [T::IN_PROGRESS, T::RESOLUTION_PROPOSED, T::RESOLVED],
        T::RESOLUTION_PROPOSED => [T::RESOLVED, T::IN_PROGRESS],
        T::RESOLVED => [T::CLOSED, T::REOPENED],
        T::CLOSED => [T::REOPENED],
        T::REOPENED => [T::ASSIGNED, T::IN_PROGRESS, T::AWAITING_CUSTOMER, T::AWAITING_VENDOR, T::ESCALATED, T::RESOLUTION_PROPOSED, T::RESOLVED],
    ];

    /** Core: validate the transition, write it + audit row. Callers do permission checks first. */
    public static function move(T $t, string $to, ?SupportActor $a, ?string $remarks = null, bool $notify = true): void
    {
        if (!in_array($to, self::ALLOWED[$t->status] ?? [], true)) {
            throw new SupportException("A ticket cannot go from '{$t->status}' to '{$to}'.");
        }
        $from = $t->status;
        $t->status = $to;
        $t->save();
        TicketService::log($t, $a, 'status_changed', $from, $to, $remarks);
        if ($notify) DB::afterCommit(fn () => SupportNotifier::notify('status_changed', $t, ['by' => $a]));
    }

    private static function work(SupportActor $a, T $t): void
    {
        if (!SupportAccess::canWork($a, $t)) {
            $why = ($a->isStaff() && $t->status === T::ESCALATED) ? 'This ticket is escalated to the admin.' : 'You are not working on this ticket.';
            throw new SupportException($why, 403);
        }
    }

    // ------------------------------------------------------------ assignment

    /** Staff takes an unassigned ticket from the queue of a department they belong to. */
    public static function claim(SupportActor $a, T $t): void
    {
        if (!$a->isStaff()) throw new SupportException('Only staff can claim tickets.', 403);
        if ($t->assigned_to) throw new SupportException('Ticket is already assigned.');
        if (!AssignmentService::canTake($t, $a->id)) throw new SupportException('This ticket is not in your department.', 403);
        self::setAssignee($t, $a, $a->id, 'claimed from queue');
    }

    public static function assign(SupportActor $a, T $t, int $userId, ?string $remarks): void
    {
        $a->requireAdmin();
        if (!AssignmentService::canTake($t, $userId)) throw new SupportException('That staff member is not active in this ticket\'s department.');
        self::setAssignee($t, $a, $userId, $remarks);
    }

    private static function setAssignee(T $t, SupportActor $a, int $userId, ?string $remarks): void
    {
        DB::transaction(function () use ($t, $a, $userId, $remarks) {
            $old = $t->assigned_to;
            $t->assigned_to = $userId;
            $t->save();
            TicketService::log($t, $a, 'staff_assigned', $old, $userId, $remarks);
            if ($t->status === T::NEW) self::move($t, T::ASSIGNED, $a, null, false);
            DB::afterCommit(fn () => SupportNotifier::notify('ticket_assigned', $t, ['by' => $a]));
        });
    }

    // ------------------------------------------------------------ working the ticket

    public static function setStatus(SupportActor $a, T $t, string $to, ?string $remarks): void
    {
        self::work($a, $t);
        $ok = [T::IN_PROGRESS, T::AWAITING_CUSTOMER, T::AWAITING_VENDOR];
        if (!in_array($to, $ok, true)) throw new SupportException('Use the resolve / escalate / close actions for that status.');
        if ($to === T::AWAITING_CUSTOMER && $t->raised_by_type !== 'customer') throw new SupportException('This is not a customer ticket.');
        if ($to === T::AWAITING_VENDOR && $t->raised_by_type !== 'store') throw new SupportException('This is not a store ticket.');
        if (in_array($to, [T::AWAITING_CUSTOMER, T::AWAITING_VENDOR], true) && !$remarks) {
            throw new SupportException('Tell them what information you need (remarks).');
        }

        DB::transaction(function () use ($a, $t, $to, $remarks) {
            self::move($t, $to, $a, $remarks);
            if ($to !== T::IN_PROGRESS) {
                TicketService::log($t, $a, 'info_requested', null, $remarks);
                DB::afterCommit(fn () => SupportNotifier::notify('info_requested', $t, ['by' => $a]));
            }
        });
    }

    public static function changePriority(SupportActor $a, T $t, string $priority, string $reason): void
    {
        self::work($a, $t);
        DB::transaction(function () use ($a, $t, $priority, $reason) {
            $old = $t->priority;
            $t->priority = $priority;
            SlaService::start($t, $t->created_at);     // deadlines recalculated from ticket creation
            $t->save();
            TicketService::log($t, $a, 'priority_changed', $old, $priority, $reason);
        });
    }

    public static function convertToDispute(SupportActor $a, T $t, string $reason): void
    {
        self::work($a, $t);
        if ($t->ticket_type === 'dispute') throw new SupportException('Already a dispute.');
        DB::transaction(function () use ($a, $t, $reason) {
            $t->update(['ticket_type' => 'dispute']);   // same ticket id, same history
            TicketService::log($t, $a, 'converted_to_dispute', 'complaint', 'dispute', $reason);
        });
    }

    // ------------------------------------------------------------ resolution & closure

    /**
     * Staff proposes / admin submits a resolution.
     * Sub-issue "requires admin approval" + staff => Resolution Proposed (admin decides). Otherwise => Resolved.
     */
    public static function resolve(SupportActor $a, T $t, string $details): void
    {
        self::work($a, $t);
        DB::transaction(function () use ($a, $t, $details) {
            // New / waiting tickets can't jump straight to resolved: pick them up first (logged, no extra notification).
            if (in_array($t->status, [T::NEW, T::AWAITING_CUSTOMER, T::AWAITING_VENDOR], true)) {
                self::move($t, T::IN_PROGRESS, $a, 'picked up to resolve', false);
            }
            $t->resolution_details = $details;
            $t->resolution_by = $a->id;

            if ($t->requires_admin_approval && !$a->isAdmin()) {
                self::move($t, T::RESOLUTION_PROPOSED, $a, 'awaiting admin approval', false);
                TicketService::log($t, $a, 'resolution_submitted', null, $details);
                DB::afterCommit(fn () => SupportNotifier::notify('resolution_proposed', $t, ['by' => $a]));
                return;
            }
            self::finishResolved($t, $a, $a->isAdmin() ? $a->id : null);
            TicketService::log($t, $a, 'resolution_submitted', null, $details);
        });
    }

    public static function approveResolution(SupportActor $a, T $t, ?string $remarks): void
    {
        $a->requireAdmin();
        if ($t->status !== T::RESOLUTION_PROPOSED) throw new SupportException('No resolution is waiting for approval.');
        DB::transaction(function () use ($a, $t, $remarks) {
            self::finishResolved($t, $a, $a->id);
            TicketService::log($t, $a, 'resolution_approved', null, null, $remarks);
        });
    }

    public static function rejectResolution(SupportActor $a, T $t, string $remarks): void
    {
        $a->requireAdmin();
        if ($t->status !== T::RESOLUTION_PROPOSED) throw new SupportException('No resolution is waiting for approval.');
        DB::transaction(function () use ($a, $t, $remarks) {
            self::move($t, T::IN_PROGRESS, $a, 'resolution rejected: ' . $remarks, false);
            TicketService::log($t, $a, 'resolution_rejected', null, null, $remarks);
            DB::afterCommit(fn () => SupportNotifier::notify('resolution_rejected', $t, ['by' => $a]));
        });
    }

    private static function finishResolved(T $t, SupportActor $a, ?int $approvedBy): void
    {
        self::move($t, T::RESOLVED, $a, null, false);
        $t->update(['resolved_at' => now(), 'approved_by' => $approvedBy]);
        DB::afterCommit(fn () => SupportNotifier::notify('resolved', $t, ['by' => $a]));
    }

    public static function close(SupportActor $a, T $t, ?string $remarks): void
    {
        $own = $a->isRequester() && SupportAccess::visible($a)->where('support_tickets.id', $t->id)->exists();
        if (!$own) self::work($a, $t);
        DB::transaction(fn () => self::finishClose($a, $t, $remarks ?: null));
    }

    public static function autoCloseIfDue(T $candidate): void
    {
        DB::transaction(function () use ($candidate) {
            $t = T::where('AgencyID', $candidate->AgencyID)->where('status', T::RESOLVED)
                ->lockForUpdate()->find($candidate->id);
            if (!$t?->resolved_at) return;

            $days = (int) SlaService::rule($t->AgencyID, $t->priority)?->auto_close_days;
            if ($days > 0 && $t->resolved_at->copy()->addDays($days)->isPast()) {
                self::finishClose(null, $t, 'auto-closed, no reopen');
            }
        });
    }

    private static function finishClose(?SupportActor $a, T $t, ?string $remarks): void
    {
        if ($t->status !== T::RESOLVED) throw new SupportException('Only a resolved ticket can be closed.');
        if (!trim((string) $t->resolution_details)) throw new SupportException('Resolution details are missing.');
        if ($t->requires_admin_approval && !$t->approved_by) throw new SupportException('This ticket needs admin approval before it can be closed.');

        self::move($t, T::CLOSED, $a, $remarks, false);
        $t->update(['closed_at' => now()]);
        DB::afterCommit(fn () => SupportNotifier::notify('closed', $t, ['by' => $a]));
    }

    public static function reopen(SupportActor $a, T $t, string $reason): void
    {
        if (!in_array($t->status, [T::RESOLVED, T::CLOSED], true)) throw new SupportException('Only resolved or closed tickets can be reopened.');
        if (!$a->isAdmin() && !($a->isRequester()) && !SupportAccess::canWork($a, $t)) throw new SupportException('Not allowed.', 403);

        $rule = SlaService::rule($t->AgencyID, $t->priority);
        if ($a->isRequester() && $rule) {
            $since = $t->closed_at ?: $t->resolved_at;
            if ($since && now()->gt($since->copy()->addDays($rule->reopen_days))) {
                throw new SupportException("The reopen window ({$rule->reopen_days} days) is over. Please raise a new ticket.");
            }
        }

        DB::transaction(function () use ($a, $t, $reason, $rule) {
            self::move($t, T::REOPENED, $a, $reason, false);
            $t->reopen_count++;
            $t->resolved_at = null;
            $t->closed_at = null;
            $t->approved_by = null;
            SlaService::start($t);
            $t->save();
            TicketService::log($t, $a, 'reopened', null, $t->reopen_count, $reason);
            DB::afterCommit(fn () => SupportNotifier::notify('reopened', $t, ['by' => $a]));

            if ($rule && $rule->escalate_after_reopens > 0 && $t->reopen_count >= $rule->escalate_after_reopens) {
                self::escalate(null, $t, "reopened {$t->reopen_count} times");
            }
        });
    }

    // ------------------------------------------------------------ escalation (level 1 -> admin)

    /** $a = null for automatic (SLA job / repeated reopen). Level 1, the RM, or admin may escalate manually. */
    public static function escalate(?SupportActor $a, T $t, string $reason): void
    {
        if ($t->status === T::ESCALATED) throw new SupportException('Already escalated.');
        if ($t->isFinished()) throw new SupportException('A resolved / closed ticket cannot be escalated.');
        if ($a && !SupportAccess::canMessage($a, $t)) throw new SupportException('Not allowed.', 403);

        DB::transaction(function () use ($a, $t, $reason) {
            self::move($t, T::ESCALATED, $a, $reason, false);
            $t->update(['escalated_to' => $t->AgencyID, 'escalated_at' => now()]);   // AgencyID == the admin user id
            TicketService::log($t, $a, 'escalated', $t->assigned_to, $t->AgencyID, $reason);
            DB::afterCommit(fn () => SupportNotifier::notify('escalated', $t, ['by' => $a]));
        });
    }
}
