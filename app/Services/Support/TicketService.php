<?php

namespace App\Services\Support;

use App\Models\SupportCategory;
use App\Models\SupportTicket;
use App\Models\SupportTicketHistory;
use App\Models\SupportTicketMessage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class TicketService
{
    /** Append one audit row. $actor null = system (SLA job). */
    public static function log(SupportTicket $t, ?SupportActor $a, string $action, $old = null, $new = null, ?string $remarks = null): void
    {
        SupportTicketHistory::create([
            'AgencyID' => $t->AgencyID,
            'UserSysId' => $a?->id,
            'ticket_id' => $t->id,
            'action' => $action,
            'old_value' => $old === null ? null : (string) $old,
            'new_value' => $new === null ? null : (string) $new,
            'actor_type' => $a?->type ?? 'system',
            'actor_id' => $a?->id,
            'remarks' => $remarks,
        ]);
    }

    /** GR-2026-000001, per agency per year. Row lock => no duplicates under concurrency. Call inside a transaction. */
    public static function nextNumber(int $agencyId): string
    {
        $year = (int) now()->format('Y');
        DB::table('support_ticket_counters')->insertOrIgnore(['AgencyID' => $agencyId, 'year' => $year, 'last_number' => 0]);
        $row = DB::table('support_ticket_counters')->where('AgencyID', $agencyId)->where('year', $year)->lockForUpdate()->first();
        $next = $row->last_number + 1;
        DB::table('support_ticket_counters')->where('AgencyID', $agencyId)->where('year', $year)->update(['last_number' => $next]);

        return sprintf('GR-%d-%06d', $year, $next);
    }

    public static function create(SupportActor $a, array $d, ?UploadedFile $file): SupportTicket
    {
        if (!$a->isRequester()) {
            throw new SupportException('Only customers and stores can raise tickets.', 403);
        }

        $cat = SupportCategory::where('AgencyID', $a->agencyId)->whereNull('parent_id')->where('is_active', 1)->find($d['category_id']);
        if (!$cat) throw new SupportException('Invalid category.');

        $sub = null;
        if (!empty($d['subcategory_id'])) {
            $sub = SupportCategory::where('AgencyID', $a->agencyId)->where('parent_id', $cat->id)->where('is_active', 1)->find($d['subcategory_id']);
            if (!$sub) throw new SupportException('Invalid sub-issue for this category.');
        }
        $leaf = $sub ?: $cat;

        foreach ([$cat, $leaf] as $c) {
            if (!in_array($c->applies_to, [$a->type, 'both'], true)) {
                throw new SupportException("'{$c->name}' is not available for your account.");
            }
        }

        [$module, $recordId] = self::verifyRelated($a, $d['related_module'] ?? null, $d['related_id'] ?? null);

        $path = SupportUploader::store($file);   // saved first; removed again if the DB part fails

        try {
            return DB::transaction(function () use ($a, $d, $cat, $sub, $leaf, $module, $recordId, $path) {
                $t = new SupportTicket([
                    'AgencyID' => $a->agencyId,
                    'UserSysId' => $a->id,
                    'ticket_no' => self::nextNumber($a->agencyId),
                    'raised_by_type' => $a->type,
                    'raised_by_id' => $a->id,
                    'store_id' => $a->type === 'store' ? $a->id : null,
                    'customer_id' => $a->type === 'customer' ? $a->id : null,
                    'ticket_type' => $d['ticket_type'],
                    'category_id' => $cat->id,
                    'subcategory_id' => $sub?->id,
                    'subject' => $d['subject'],
                    'description' => $d['description'],
                    'priority' => $leaf->default_priority ?: ($cat->default_priority ?: 'medium'),
                    'status' => SupportTicket::NEW,
                    'department_id' => $cat->department_id,   // set on the category (sub-issues inherit); never from the request
                    // Relationship Manager: ONLY store tickets, snapshot of the store's CURRENT RM
                    'relation_manager_id' => $a->type === 'store' ? ($a->model->relation_manager ?: null) : null,
                    'related_module' => $module,
                    'related_id' => $recordId,
                    'requires_admin_approval' => (bool) $leaf->requires_admin_approval,
                    'attachment' => $path,
                ]);
                SlaService::start($t);
                $t->save();

                self::log($t, $a, 'created', null, $t->ticket_no);
                self::log($t, $a, 'department_assigned', null, $t->department_id ?: 'none');
                if ($t->relation_manager_id) self::log($t, $a, 'rm_associated', null, $t->relation_manager_id);
                if ($path) self::log($t, $a, 'evidence_uploaded', null, $path);

                $staffId = AssignmentService::pick($t);
                if ($staffId) {
                    $t->update(['assigned_to' => $staffId, 'status' => SupportTicket::ASSIGNED]);
                    self::log($t, null, 'staff_assigned', null, $staffId, 'auto: ' . ($t->department?->assignment_strategy ?? 'rule'));
                }

                DB::afterCommit(function () use ($t, $staffId, $a) {
                    // one bell per person: assigned -> admin + that staff hear 'created'; nobody available -> admin hears 'unassigned'
                    SupportNotifier::notify($staffId ? 'ticket_created' : 'ticket_unassigned', $t, ['by' => $a]);
                });

                return $t;
            });
        } catch (\Throwable $e) {
            if ($path) @unlink(public_path(ltrim(str_replace(rtrim(config('app.url'), '/'), '', $path), '/')));
            throw $e;
        }
    }

    /** Customer / store may only link their OWN record. Unconfigured modules are rejected, never trusted. */
    private static function verifyRelated(SupportActor $a, ?string $module, $id): array
    {
        if (!$module && !$id) return [null, null];
        if (!$module || !$id) throw new SupportException('Select both the record type and the record.');

        $cfg = config("support.related_modules.$module");
        if (!is_array($cfg) || ($cfg['owner'] ?? null) !== $a->type) {
            throw new SupportException('Linking this record type is not available yet.');
        }
        $ok = DB::table($cfg['table'])->where('id', (int) $id)->where($cfg['owner_column'], $a->id)->exists();
        if (!$ok) throw new SupportException('That record was not found on your account.');

        return [$module, (int) $id];
    }

    // ---------------------------------------------------------------- conversation

    public static function addMessage(SupportActor $a, SupportTicket $t, string $text, bool $internal, ?UploadedFile $file): SupportTicketMessage
    {
        if ($a->isRequester()) {
            $internal = false;                                   // requesters can never write internal notes
            if ($t->status === SupportTicket::CLOSED) throw new SupportException('This ticket is closed. Reopen it to reply.');
        } elseif (!SupportAccess::canMessage($a, $t)) {
            throw new SupportException('Claim or get assigned to this ticket first.', 403);
        } elseif ($internal && !SupportAccess::canWork($a, $t)) {
            throw new SupportException('Only the person working on the ticket can add internal notes.', 403);
        }

        $path = SupportUploader::store($file);

        return DB::transaction(function () use ($a, $t, $text, $internal, $path) {
            $m = SupportTicketMessage::create([
                'AgencyID' => $t->AgencyID, 'UserSysId' => $a->id, 'ticket_id' => $t->id,
                'sender_type' => $a->type, 'sender_id' => $a->id,
                'message' => $text, 'is_internal' => $internal, 'attachment' => $path,
                $a->isRequester() ? 'read_by_requester_at' : 'read_by_staff_at' => now(),
            ]);
            self::log($t, $a, $internal ? 'internal_note_added' : 'message_added', null, $m->id);
            if ($path) self::log($t, $a, 'evidence_uploaded', null, $path);

            if ($a->isInternal() && !$internal && !$t->first_response_at) {
                $t->update(['first_response_at' => now()]);
                self::log($t, $a, 'first_response', null, now()->toDateTimeString());
            }
            // support replied on a New ticket -> it is being worked on
            if ($a->isInternal() && !$internal && $t->status === SupportTicket::NEW) {
                TicketWorkflow::move($t, SupportTicket::IN_PROGRESS, $a, 'support replied', false);
            }

            // requester answered a question -> back to work
            $awaiting = [SupportTicket::AWAITING_CUSTOMER, SupportTicket::AWAITING_VENDOR];
            if ($a->isRequester() && in_array($t->status, $awaiting, true)) {
                TicketWorkflow::move($t, SupportTicket::IN_PROGRESS, $a, 'requester replied', false);
            }

            if (!$internal) {
                DB::afterCommit(fn () => SupportNotifier::notify('new_message', $t, ['by' => $a, 'message' => $m]));
            }
            DB::afterCommit(fn () => SupportRealtime::messageCreated($m));   // live chat (best effort, never throws)
            return $m;
        });
    }

    /** Messages this actor is allowed to see; marks them read for their side. */
    public static function messagesFor(SupportActor $a, SupportTicket $t)
    {
        $q = SupportTicketMessage::where('ticket_id', $t->id)->orderBy('id');
        if ($a->isRequester()) $q->where('is_internal', 0);

        $col = $a->isRequester() ? 'read_by_requester_at' : 'read_by_staff_at';
        (clone $q)->whereNull($col)->where('sender_type', '!=', $a->type)->update([$col => now()]);

        return $q->get();
    }
}