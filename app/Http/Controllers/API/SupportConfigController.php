<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\SupportCategory;
use App\Models\SupportDepartment;
use App\Models\SupportDepartmentStaff;
use App\Models\SupportSlaRule;
use App\Models\User;
use App\Services\Support\SupportActor;
use App\Services\Support\SupportException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Admin-only configuration: departments, staff mapping, categories / sub-issues (routing + approval flag), SLA.
 * Same response shape as StaffController: { status:{success,httpStatus}, message, data }.
 */
class SupportConfigController extends Controller
{
    private function run(Request $request, callable $fn)
    {
        try {
            $a = SupportActor::from($request);
            $a->requireAdmin();
            [$message, $data] = $fn($a);
            return response()->json(['status' => ['success' => true, 'httpStatus' => 200], 'message' => $message, 'data' => $data]);
        } catch (SupportException $e) {
            return response()->json(['status' => ['success' => false, 'httpStatus' => $e->http], 'message' => $e->getMessage()], in_array($e->http, [401, 403, 404]) ? $e->http : 200);
        } catch (\Throwable $th) {
            return response()->json(['status' => ['success' => false, 'httpStatus' => 500], 'message' => $th->getMessage()], 500);
        }
    }

    private function validate(array $data, array $rules): array
    {
        $v = Validator::make($data, $rules);
        if ($v->fails()) throw new SupportException(implode(', ', $v->errors()->all()));
        return $v->validated();
    }

    // ------------------------------------------------------------------ departments

    /** POST /support/config/departments */
    public function departments(Request $request)
    {
        return $this->run($request, function (SupportActor $a) {
            $rows = SupportDepartment::where('AgencyID', $a->agencyId)->withCount([
                'staff as staff_count' => fn ($q) => $q->where('is_active', 1),
            ])->orderBy('name')->get();
            return ['Success', $rows];
        });
    }

    /** POST /support/config/departments/save  { id?, name, description?, assignment_strategy, is_active } */
    public function saveDepartment(Request $request)
    {
        return $this->run($request, function (SupportActor $a) use ($request) {
            $id = $request->filled('id') ? (int) $request->id : null;
            $d = $this->validate($request->all(), [
                'name' => ['required', 'string', 'max:150', Rule::unique('support_departments', 'name')->where('AgencyID', $a->agencyId)->ignore($id)],
                'description' => ['nullable', 'string', 'max:1000'],
                'assignment_strategy' => ['required', Rule::in(['round_robin', 'least_workload', 'queue'])],
                'is_active' => ['required', 'boolean'],
            ]);
            if ($id) {
                $dept = SupportDepartment::where('AgencyID', $a->agencyId)->find($id) ?? throw new SupportException('Department not found.', 404);
                $dept->update($d);
            } else {
                $dept = SupportDepartment::create($d + ['AgencyID' => $a->agencyId, 'UserSysId' => $a->id]);
            }
            return [$id ? 'Department updated.' : 'Department added.', $dept];
        });
    }

    // ------------------------------------------------------------------ department staff (level 1)

    /** POST /support/config/department-staff  { department_id } */
    public function departmentStaff(Request $request)
    {
        return $this->run($request, function (SupportActor $a) use ($request) {
            $deptId = (int) $request->department_id;
            SupportDepartment::where('AgencyID', $a->agencyId)->findOr($deptId, fn () => throw new SupportException('Department not found.', 404));
            $rows = SupportDepartmentStaff::where('support_department_staff.AgencyID', $a->agencyId)
                ->where('department_id', $deptId)
                ->join('users', 'users.id', '=', 'support_department_staff.user_id')
                ->select('support_department_staff.*', 'users.name', 'users.email', 'users.mobile', 'users.active as account_active')
                ->orderBy('users.name')->get();
            return ['Success', $rows];
        });
    }

    /** POST /support/config/department-staff/save  { department_id, user_id, is_available, max_open_tickets, is_active } */
    public function saveDepartmentStaff(Request $request)
    {
        return $this->run($request, function (SupportActor $a) use ($request) {
            $d = $this->validate($request->all(), [
                'department_id' => ['required', 'integer'],
                'user_id' => ['required', 'integer'],
                'is_available' => ['required', 'boolean'],
                'max_open_tickets' => ['required', 'integer', 'min:0', 'max:1000'],
                'is_active' => ['required', 'boolean'],
            ]);
            SupportDepartment::where('AgencyID', $a->agencyId)->findOr($d['department_id'], fn () => throw new SupportException('Department not found.', 404));
            // must be one of THIS agency's GoerOne staff (UserType 4) - reuses the staff master
            $ok = User::where('id', $d['user_id'])->where('UserType', 4)->where('GoerOne', 1)->where('AgencyID', $a->agencyId)->exists();
            if (!$ok) throw new SupportException('Staff member not found.', 404);

            $row = SupportDepartmentStaff::updateOrCreate(
                ['department_id' => $d['department_id'], 'user_id' => $d['user_id']],
                ['AgencyID' => $a->agencyId, 'UserSysId' => $a->id,
                 'is_available' => $d['is_available'], 'max_open_tickets' => $d['max_open_tickets'], 'is_active' => $d['is_active']]
            );
            return ['Staff mapping saved.', $row];
        });
    }

    // ------------------------------------------------------------------ categories / sub-issues

    /** POST /support/config/categories -> tree: categories with their sub-issues (inactive included for admin) */
    public function categories(Request $request)
    {
        return $this->run($request, function (SupportActor $a) {
            $rows = SupportCategory::where('AgencyID', $a->agencyId)->whereNull('parent_id')
                ->with(['children', 'department:id,name'])->orderBy('sort_order')->orderBy('name')->get();
            return ['Success', $rows];
        });
    }

    /**
     * POST /support/config/categories/save
     * { id?, parent_id? (set = sub-issue), name, description, ticket_type, applies_to, department_id,
     *   default_priority, requires_admin_approval, sort_order, is_active }
     */
    public function saveCategory(Request $request)
    {
        return $this->run($request, function (SupportActor $a) use ($request) {
            $id = $request->filled('id') ? (int) $request->id : null;
            $d = $this->validate($request->all(), [
                'parent_id' => ['nullable', 'integer'],
                'name' => ['required', 'string', 'max:150'],
                'description' => ['nullable', 'string', 'max:1000'],
                'ticket_type' => ['required', Rule::in(['complaint', 'dispute', 'both'])],
                'applies_to' => ['required', Rule::in(['customer', 'store', 'both'])],
                'department_id' => ['nullable', 'integer'],
                'default_priority' => ['required', Rule::in(SupportSlaRule::PRIORITIES)],
                'requires_admin_approval' => ['required', 'boolean'],
                'sort_order' => ['nullable', 'integer', 'min:0'],
                'is_active' => ['required', 'boolean'],
            ]);
            if (!empty($d['parent_id'])) {
                $parent = SupportCategory::where('AgencyID', $a->agencyId)->whereNull('parent_id')->find($d['parent_id']);
                if (!$parent) throw new SupportException('Parent category not found.', 404);   // only 2 levels
            }
            if (!empty($d['department_id'])) {
                SupportDepartment::where('AgencyID', $a->agencyId)->findOr($d['department_id'], fn () => throw new SupportException('Department not found.', 404));
            }
            $d['sort_order'] = $d['sort_order'] ?? 0;

            if ($id) {
                $c = SupportCategory::where('AgencyID', $a->agencyId)->find($id) ?? throw new SupportException('Category not found.', 404);
                unset($d['parent_id']);   // cannot move between levels
                $c->update($d);
            } else {
                $c = SupportCategory::create($d + ['AgencyID' => $a->agencyId, 'UserSysId' => $a->id]);
            }
            return [$id ? 'Saved.' : 'Added.', $c];
        });
    }

    // ------------------------------------------------------------------ SLA (one rule per priority)

    /** POST /support/config/sla */
    public function sla(Request $request)
    {
        return $this->run($request, fn (SupportActor $a) => [
            'Success',
            SupportSlaRule::where('AgencyID', $a->agencyId)->get()->sortBy(fn ($r) => array_search($r->priority, SupportSlaRule::PRIORITIES))->values(),
        ]);
    }

    /** POST /support/config/sla/save { priority, first_response_minutes, resolution_minutes, escalation_minutes, auto_close_days, reopen_days, escalate_after_reopens, is_active } */
    public function saveSla(Request $request)
    {
        return $this->run($request, function (SupportActor $a) use ($request) {
            $d = $this->validate($request->all(), [
                'priority' => ['required', Rule::in(SupportSlaRule::PRIORITIES)],
                'first_response_minutes' => ['required', 'integer', 'min:1'],
                'resolution_minutes' => ['required', 'integer', 'min:1'],
                'escalation_minutes' => ['required', 'integer', 'min:1'],
                'auto_close_days' => ['required', 'integer', 'min:0', 'max:60'],
                'reopen_days' => ['required', 'integer', 'min:0', 'max:365'],
                'escalate_after_reopens' => ['required', 'integer', 'min:0', 'max:10'],
                'is_active' => ['required', 'boolean'],
            ]);
            $rule = SupportSlaRule::updateOrCreate(
                ['AgencyID' => $a->agencyId, 'priority' => $d['priority']],
                $d + ['UserSysId' => $a->id]
            );
            return ['SLA rule saved. It applies to new tickets and reopened ones.', $rule];
        });
    }
}