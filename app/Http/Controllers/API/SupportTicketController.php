<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\SupportCategory;
use App\Models\SupportTicket;
use App\Services\Support\SlaService;
use App\Services\Support\SupportAccess;
use App\Services\Support\SupportActor;
use App\Services\Support\SupportException;
use App\Services\Support\SupportUploader;
use App\Services\Support\TicketService;
use App\Services\Support\TicketWorkflow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * One controller for all three front ends (admin / store panel / customer web).
 * The caller's role comes from the token (SupportActor) - nothing role-related is read from the request.
 * Controller only validates + delegates; the rules live in Services\Support\*.
 */
class SupportTicketController extends Controller
{
    private function run(Request $request, callable $fn)
    {
        try {
            $a = SupportActor::from($request);
            [$message, $data] = $fn($a);
            return response()->json(['status' => ['success' => true, 'httpStatus' => 200], 'message' => $message, 'data' => $data]);
        } catch (SupportException $e) {
            return response()->json(['status' => ['success' => false, 'httpStatus' => $e->http], 'message' => $e->getMessage()], in_array($e->http, [401, 403, 404]) ? $e->http : 200);
        } catch (\Throwable $th) {
            report($th);
            return response()->json(['status' => ['success' => false, 'httpStatus' => 500], 'message' => 'Something went wrong. Please try again.'], 500);
        }
    }

    private function validate(Request $request, array $rules): array
    {
        $v = Validator::make($request->all(), $rules);
        if ($v->fails()) throw new SupportException(implode(', ', $v->errors()->all()));
        return $v->validated();
    }

    private function ticket(SupportActor $a, Request $request): SupportTicket
    {
        return SupportAccess::find($a, (int) $request->input('id'));
    }

    // ------------------------------------------------------------------ pickers

    /** POST /support/options -> categories + sub-issues this actor may raise (no department info for store / customer) */
    public function options(Request $request)
    {
        return $this->run($request, function (SupportActor $a) {
            $cats = SupportCategory::where('AgencyID', $a->agencyId)->whereNull('parent_id')->where('is_active', 1)
                ->whereIn('applies_to', [$a->type === 'staff' || $a->type === 'admin' ? 'both' : $a->type, 'both'])
                ->with(['children' => fn ($q) => $q->where('is_active', 1)->whereIn('applies_to', [$a->type, 'both'])])
                ->orderBy('sort_order')->orderBy('name')
                ->get(['id', 'name', 'description', 'ticket_type', 'applies_to']);
            $cats->each(fn ($c) => $c->children->each->makeHidden(['department_id', 'requires_admin_approval', 'default_priority', 'AgencyID', 'UserSysId']));
            return ['Success', ['categories' => $cats, 'related_modules' => $this->relatedModulesFor($a)]];
        });
    }

    private function relatedModulesFor(SupportActor $a): array
    {
        return collect(config('support.related_modules'))->filter(fn ($c) => is_array($c) && ($c['owner'] ?? null) === $a->type)->keys()->values()->all();
    }

    /** POST /support/rm -> the store's current Relationship Manager (store panel "Contact Relationship Manager") */
    public function rm(Request $request)
    {
        return $this->run($request, function (SupportActor $a) {
            if ($a->type !== 'store') throw new SupportException('Only stores have a Relationship Manager.', 403);
            $rm = $a->model->relation_manager
                ? \App\Models\User::where('id', $a->model->relation_manager)->where('AgencyID', $a->agencyId)->first(['name', 'mobile', 'email'])
                : null;
            return ['Success', $rm];
        });
    }

    // ------------------------------------------------------------------ create (customer / store)

    /** POST /support/tickets/create  multipart: ticket_type, category_id, subcategory_id?, subject, description, related_module?, related_id?, attachment? */
    public function create(Request $request)
    {
        return $this->run($request, function (SupportActor $a) use ($request) {
            $d = $this->validate($request, [
                'ticket_type' => ['required', Rule::in(['complaint', 'dispute'])],
                'category_id' => ['required', 'integer'],
                'subcategory_id' => ['nullable', 'integer'],
                'subject' => ['required', 'string', 'max:255'],
                'description' => ['required', 'string', 'max:5000'],
                'related_module' => ['nullable', 'string', 'max:30'],
                'related_id' => ['nullable', 'integer'],
                'attachment' => SupportUploader::rules(),
            ]);
            $t = TicketService::create($a, $d, $request->file('attachment'));
            return ['Ticket ' . $t->ticket_no . ' raised successfully.', $this->present($t->fresh(), $a)];
        });
    }

    // ------------------------------------------------------------------ lists

    /**
     * POST /support/tickets?per_page=&page=
     * body: scope (all|mine|unassigned|escalated|rm|open|resolved), keyword, ticket_type, category_id, department_id,
     *       assigned_to, priority, status, from, to, sla_breached, store_id, customer_id
     */
    public function index(Request $request)
    {
        return $this->run($request, function (SupportActor $a) use ($request) {
            $q = SupportAccess::visible($a);
            $f = $request->all();
            $perPage = ($request->per_page > 0 && $request->per_page <= 100) ? (int) $request->per_page : 25;

            switch ($f['scope'] ?? 'all') {
                case 'mine':       $a->isInternal() ? $q->where('support_tickets.assigned_to', $a->id) : null; break;
                case 'unassigned': $q->whereNull('support_tickets.assigned_to')->whereNotIn('support_tickets.status', SupportTicket::FINISHED); break;
                case 'escalated':  $q->where('support_tickets.status', SupportTicket::ESCALATED); break;
                case 'rm':         $q->where('support_tickets.relation_manager_id', $a->id); break;   // staff: my stores' tickets
                case 'open':       $q->whereNotIn('support_tickets.status', SupportTicket::FINISHED); break;
                case 'resolved':   $q->whereIn('support_tickets.status', SupportTicket::FINISHED); break;
            }

            $kw = trim((string) ($f['keyword'] ?? ''));
            $q->when($kw !== '', fn ($w) => $w->where(fn ($x) => $x->where('support_tickets.ticket_no', 'like', "%{$kw}%")->orWhere('support_tickets.subject', 'like', "%{$kw}%")))
              ->when(!empty($f['ticket_type']), fn ($w) => $w->where('support_tickets.ticket_type', $f['ticket_type']))
              ->when(!empty($f['category_id']), fn ($w) => $w->where('support_tickets.category_id', (int) $f['category_id']))
              ->when(!empty($f['priority']), fn ($w) => $w->where('support_tickets.priority', $f['priority']))
              ->when(!empty($f['status']), fn ($w) => $w->where('support_tickets.status', $f['status']))
              ->when(!empty($f['from']), fn ($w) => $w->whereDate('support_tickets.created_at', '>=', $f['from']))
              ->when(!empty($f['to']), fn ($w) => $w->whereDate('support_tickets.created_at', '<=', $f['to']));

            if ($a->isInternal()) {   // these filters are meaningless (and would leak) for store / customer
                $q->when(!empty($f['department_id']), fn ($w) => $w->where('support_tickets.department_id', (int) $f['department_id']))
                  ->when(!empty($f['assigned_to']), fn ($w) => $w->where('support_tickets.assigned_to', (int) $f['assigned_to']))
                  ->when(!empty($f['store_id']), fn ($w) => $w->where('support_tickets.store_id', (int) $f['store_id']))
                  ->when(!empty($f['customer_id']), fn ($w) => $w->where('support_tickets.customer_id', (int) $f['customer_id']))
                  ->when(!empty($f['sla_breached']), fn ($w) => $w->where(fn ($x) => $x->whereNotNull('support_tickets.sla_breached_at')
                        ->orWhere(fn ($y) => $y->whereNotIn('support_tickets.status', SupportTicket::FINISHED)->where('support_tickets.resolution_due_at', '<', now()))));
            }

            $page = $q->with(['category:id,name', 'subcategory:id,name', 'department:id,name', 'assignee:id,name',
                    'store:id,store_name', 'customer:id,name', 'relationshipManager:id,name'])
                ->orderByDesc('support_tickets.id')->paginate($perPage);
            $page->getCollection()->transform(fn ($t) => $this->present($t, $a));

            return ['Success', $page];
        });
    }

    /** POST /support/dashboard -> counts over what this actor can see (admin: everything) */
    public function dashboard(Request $request)
    {
        return $this->run($request, function (SupportActor $a) {
            $a->requireInternal();
            $base = fn () => SupportAccess::visible($a);
            $byStatus = $base()->select('support_tickets.status', DB::raw('COUNT(*) c'))->groupBy('support_tickets.status')->pluck('c', 'status');
            $open = $base()->whereNotIn('support_tickets.status', SupportTicket::FINISHED);

            return ['Success', [
                'total' => (int) $byStatus->sum(),
                'by_status' => $byStatus,
                'open' => (clone $open)->count(),
                'sla_breached' => $base()->where(fn ($x) => $x->whereNotNull('support_tickets.sla_breached_at')
                    ->orWhere(fn ($y) => $y->whereNotIn('support_tickets.status', SupportTicket::FINISHED)->where('support_tickets.resolution_due_at', '<', now())))->count(),
                'by_raiser' => $base()->select('support_tickets.raised_by_type', DB::raw('COUNT(*) c'))->groupBy('support_tickets.raised_by_type')->pluck('c', 'raised_by_type'),
                'by_type' => $base()->select('support_tickets.ticket_type', DB::raw('COUNT(*) c'))->groupBy('support_tickets.ticket_type')->pluck('c', 'ticket_type'),
                'by_department' => $base()->leftJoin('support_departments as d', 'd.id', '=', 'support_tickets.department_id')
                    ->select(DB::raw("COALESCE(d.name,'Unrouted') as name"), DB::raw('COUNT(*) c'))->groupBy('d.name')->pluck('c', 'name'),
                'staff_workload' => (clone $open)->whereNotNull('support_tickets.assigned_to')
                    ->join('users as u', 'u.id', '=', 'support_tickets.assigned_to')
                    ->select('u.name', DB::raw('COUNT(*) c'))->groupBy('u.id', 'u.name')->pluck('c', 'name'),
                'avg_resolution_minutes' => (int) round($base()->whereNotNull('support_tickets.resolved_at')
                    ->avg(DB::raw('TIMESTAMPDIFF(MINUTE, support_tickets.created_at, support_tickets.resolved_at)'))),
            ]];
        });
    }

    // ------------------------------------------------------------------ detail

    /** POST /support/tickets/show { id } */
    public function show(Request $request)
    {
        return $this->run($request, function (SupportActor $a) use ($request) {
            $t = $this->ticket($a, $request)->load(['category:id,name', 'subcategory:id,name', 'department:id,name',
                'assignee:id,name,email,mobile', 'store:id,store_name', 'customer:id,name,mobile', 'relationshipManager:id,name,mobile,email']);

            $history = $t->history()->orderBy('id')->get();
            if ($a->isRequester()) {   // requesters get a trimmed, public timeline - no internal assignment / approval chatter
                $public = ['created', 'status_changed', 'message_added', 'info_requested', 'resolution_submitted', 'reopened', 'escalated', 'evidence_uploaded'];
                $history = $history->whereIn('action', $public)->values()
                    ->map(fn ($h) => ['action' => $h->action, 'old_value' => $h->old_value, 'new_value' => $h->action === 'escalated' ? null : $h->new_value, 'created_at' => $h->created_at]);
                if ($t->status === SupportTicket::RESOLUTION_PROPOSED) $t->resolution_details = null;   // not final yet
            }

            return ['Success', [
                'ticket' => $this->present($t, $a, true),
                'messages' => TicketService::messagesFor($a, $t),
                'history' => $history,
                'can' => [
                    'work' => SupportAccess::canWork($a, $t),
                    'message' => $a->isRequester() ? $t->status !== SupportTicket::CLOSED : SupportAccess::canMessage($a, $t),
                    'claim' => $a->isStaff() && !$t->assigned_to,
                    'assign' => $a->isAdmin(),
                    'approve' => $a->isAdmin() && $t->status === SupportTicket::RESOLUTION_PROPOSED,
                    'reopen' => in_array($t->status, [SupportTicket::RESOLVED, SupportTicket::CLOSED], true),
                    'close' => $t->status === SupportTicket::RESOLVED,
                ],
            ]];
        });
    }

    /** What each audience sees. Requesters never get internal routing data. */
    private function present(SupportTicket $t, SupportActor $a, bool $detail = false): array
    {
        $row = $t->toArray();
        $row['sla_status'] = $t->isFinished() ? null : SlaService::status($t);

        if ($a->isRequester()) {
            foreach (['department_id', 'department', 'assigned_to', 'escalated_to', 'relation_manager_id', 'requires_admin_approval',
                      'AgencyID', 'UserSysId', 'resolution_by', 'approved_by', 'first_response_due_at', 'resolution_due_at',
                      'escalation_due_at', 'sla_warned_at', 'sla_breached_at', 'sla_status', 'customer', 'customer_id'] as $k) {
                unset($row[$k]);
            }
            if ($a->type === 'store' && !empty($row['relationship_manager'])) {   // "Contact Relationship Manager"
                $row['relationship_manager'] = ['name' => $t->relationshipManager?->name, 'mobile' => $t->relationshipManager?->mobile];
            } else {
                unset($row['relationship_manager']);
            }
            if (isset($row['assignee'])) $row['assignee'] = ['name' => $t->assignee?->name];
        }
        return $row;
    }

    // ------------------------------------------------------------------ conversation

    /** POST /support/tickets/message  multipart: id, message, is_internal?, attachment? */
    public function message(Request $request)
    {
        return $this->run($request, function (SupportActor $a) use ($request) {
            $d = $this->validate($request, [
                'id' => ['required', 'integer'], 'message' => ['required', 'string', 'max:5000'],
                'is_internal' => ['nullable', 'boolean'], 'attachment' => SupportUploader::rules(),
            ]);
            $t = $this->ticket($a, $request);
            $m = TicketService::addMessage($a, $t, $d['message'], (bool) ($d['is_internal'] ?? false), $request->file('attachment'));
            return ['Message sent.', $m];
        });
    }

    // ------------------------------------------------------------------ actions (rules live in TicketWorkflow)

    private function act(Request $request, array $rules, callable $do, string $message)
    {
        return $this->run($request, function (SupportActor $a) use ($request, $rules, $do, $message) {
            $d = $this->validate($request, ['id' => ['required', 'integer']] + $rules);
            $t = $this->ticket($a, $request);
            $do($a, $t, $d);
            return [$message, $this->present($t->fresh(), $a)];
        });
    }

    public function claim(Request $r)      { return $this->act($r, [], fn ($a, $t) => TicketWorkflow::claim($a, $t), 'Ticket assigned to you.'); }
    public function assign(Request $r)     { return $this->act($r, ['user_id' => ['required', 'integer'], 'remarks' => ['nullable', 'string', 'max:500']], fn ($a, $t, $d) => TicketWorkflow::assign($a, $t, (int) $d['user_id'], $d['remarks'] ?? null), 'Ticket assigned.'); }
    public function status(Request $r)     { return $this->act($r, ['status' => ['required', Rule::in(['in_progress', 'awaiting_customer', 'awaiting_vendor'])], 'remarks' => ['nullable', 'string', 'max:1000']], fn ($a, $t, $d) => TicketWorkflow::setStatus($a, $t, $d['status'], $d['remarks'] ?? null), 'Status updated.'); }
    public function priority(Request $r)   { return $this->act($r, ['priority' => ['required', Rule::in(['low', 'medium', 'high', 'critical'])], 'reason' => ['required', 'string', 'max:500']], fn ($a, $t, $d) => TicketWorkflow::changePriority($a, $t, $d['priority'], $d['reason']), 'Priority updated.'); }
    public function convert(Request $r)    { return $this->act($r, ['reason' => ['required', 'string', 'max:500']], fn ($a, $t, $d) => TicketWorkflow::convertToDispute($a, $t, $d['reason']), 'Converted to a dispute.'); }
    public function resolve(Request $r)    { return $this->act($r, ['resolution' => ['required', 'string', 'max:5000']], fn ($a, $t, $d) => TicketWorkflow::resolve($a, $t, $d['resolution']), 'Resolution submitted.'); }
    public function approve(Request $r)    { return $this->act($r, ['remarks' => ['nullable', 'string', 'max:500']], fn ($a, $t, $d) => TicketWorkflow::approveResolution($a, $t, $d['remarks'] ?? null), 'Resolution approved.'); }
    public function reject(Request $r)     { return $this->act($r, ['remarks' => ['required', 'string', 'max:500']], fn ($a, $t, $d) => TicketWorkflow::rejectResolution($a, $t, $d['remarks']), 'Resolution sent back.'); }
    public function close(Request $r)      { return $this->act($r, ['remarks' => ['nullable', 'string', 'max:500']], fn ($a, $t, $d) => TicketWorkflow::close($a, $t, $d['remarks'] ?? null), 'Ticket closed.'); }
    public function reopen(Request $r)     { return $this->act($r, ['reason' => ['required', 'string', 'max:500']], fn ($a, $t, $d) => TicketWorkflow::reopen($a, $t, $d['reason']), 'Ticket reopened.'); }
    public function escalate(Request $r)   { return $this->act($r, ['reason' => ['required', 'string', 'max:500']], fn ($a, $t, $d) => TicketWorkflow::escalate($a, $t, $d['reason']), 'Escalated to admin.'); }
}