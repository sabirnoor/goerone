<?php

namespace App\Services\Support;

use App\Models\SupportDepartmentStaff;
use App\Models\SupportTicket;
use Illuminate\Database\Eloquent\Builder;

/** Every ticket read / write goes through here. Frontend permissions are never trusted. */
class SupportAccess
{
    /** Base query already limited to what this actor may see. */
    public static function visible(SupportActor $a): Builder
    {
        $q = SupportTicket::query()->where('support_tickets.AgencyID', $a->agencyId);

        return match ($a->type) {
            'admin' => $q,
            'store' => $q->where('support_tickets.raised_by_type', 'store')->where('support_tickets.store_id', $a->id),
            'customer' => $q->where('support_tickets.raised_by_type', 'customer')->where('support_tickets.customer_id', $a->id),
            'staff' => $q->where(function ($w) use ($a) {
                $deptIds = self::departmentIds($a);
                $w->where('support_tickets.assigned_to', $a->id)
                    ->orWhere('support_tickets.relation_manager_id', $a->id)           // RM: visibility only
                    ->orWhere(function ($d) use ($deptIds) {                           // department queue
                        $d->whereNull('support_tickets.assigned_to')->whereIn('support_tickets.department_id', $deptIds);
                    });
            }),
        };
    }

    public static function find(SupportActor $a, int $id): SupportTicket
    {
        $t = self::visible($a)->where('support_tickets.id', $id)->first();
        if (!$t) throw new SupportException('Ticket not found.', 404);
        return $t;
    }

    /** May this actor change the ticket (status, resolution, assignment...)? RM alone may NOT. */
    public static function canWork(SupportActor $a, SupportTicket $t): bool
    {
        if ($a->isAdmin()) return true;
        // once escalated the ticket belongs to level 2 (admin); level 1 can only talk on it
        return $a->isStaff() && (int) $t->assigned_to === $a->id && $t->status !== SupportTicket::ESCALATED;
    }

    /** Staff may write to the ticket if assigned, or if they are the store's Relationship Manager. */
    public static function canMessage(SupportActor $a, SupportTicket $t): bool
    {
        if ($a->isAdmin()) return true;
        return $a->isStaff() && ((int) $t->assigned_to === $a->id || (int) $t->relation_manager_id === $a->id);
    }

    public static function departmentIds(SupportActor $a): array
    {
        return SupportDepartmentStaff::where('AgencyID', $a->agencyId)
            ->where('user_id', $a->id)->where('is_active', 1)->pluck('department_id')->all();
    }
}