<?php

namespace App\Services\Support;

use App\Models\SupportDepartment;
use App\Models\SupportDepartmentStaff;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Picks a level-1 staff member for a ticket. Must run INSIDE a DB transaction (locks the department row
 * so two tickets arriving together cannot both pick the same person / skip the round-robin pointer).
 */
class AssignmentService
{
    /** @return int|null assigned user id (null = stays in department queue) */
    public static function pick(SupportTicket $t): ?int
    {
        if (!$t->department_id) return null;

        $dept = SupportDepartment::where('id', $t->department_id)->where('AgencyID', $t->AgencyID)->lockForUpdate()->first();
        if (!$dept || !$dept->is_active || $dept->assignment_strategy === 'queue') return null;

        $eligible = self::eligible($dept);
        if ($eligible->isEmpty()) return null;

        if ($dept->assignment_strategy === 'least_workload') {
            $picked = $eligible->sortBy([['open', 'asc'], ['user_id', 'asc']])->first()['user_id'];
        } else { // round_robin
            $ids = $eligible->pluck('user_id')->sort()->values();
            $picked = $ids->first(fn ($id) => $id > (int) $dept->last_assigned_user_id) ?? $ids->first();
        }

        $dept->update(['last_assigned_user_id' => $picked]);
        return (int) $picked;
    }

    /** Active account AND active mapping AND marked available AND under their open-ticket cap. */
    public static function eligible(SupportDepartment $dept)
    {
        $maps = SupportDepartmentStaff::where('department_id', $dept->id)
            ->where('is_active', 1)->where('is_available', 1)->get();
        if ($maps->isEmpty()) return collect();

        $users = User::whereIn('id', $maps->pluck('user_id'))
            ->where('UserType', 4)->where('GoerOne', 1)->where('AgencyID', $dept->AgencyID)->where('active', 1)
            ->pluck('id')->all();

        $open = SupportTicket::whereIn('assigned_to', $users)
            ->whereNotIn('status', SupportTicket::FINISHED)
            ->select('assigned_to', DB::raw('COUNT(*) c'))->groupBy('assigned_to')->pluck('c', 'assigned_to');

        return $maps->filter(fn ($m) => in_array($m->user_id, $users))
            ->map(fn ($m) => ['user_id' => (int) $m->user_id, 'open' => (int) ($open[$m->user_id] ?? 0), 'cap' => (int) $m->max_open_tickets])
            ->filter(fn ($m) => $m['cap'] === 0 || $m['open'] < $m['cap'])
            ->values();
    }

    /** Is this user a valid assignee for the ticket's department? (admin manual assign / claim) */
    public static function canTake(SupportTicket $t, int $userId): bool
    {
        return SupportDepartmentStaff::where('department_id', $t->department_id)->where('user_id', $userId)
            ->where('is_active', 1)->exists()
            && User::where('id', $userId)->where('UserType', 4)->where('GoerOne', 1)
                ->where('AgencyID', $t->AgencyID)->where('active', 1)->exists();
    }
}