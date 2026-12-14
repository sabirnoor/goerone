<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\LoyaltyRedemption;
use App\Models\Store;
use App\Models\StoreStaff;
use App\Models\StoreStaffActivityLog;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Store admin manages their own staff. Every action is scoped to the logged-in store.
 * Staff tokens are blocked from all of these (except me / payments) by StoreStaffAccess.
 */
class StoreStaffController extends Controller
{
    /* ───────────── helpers ───────────── */

    private function respond(bool $ok, string $message, array $extra = [], int $http = 200): JsonResponse
    {
        return response()->json(array_merge([
            'status' => ['success' => $ok, 'httpStatus' => $http],
            'message' => $message,
        ], $extra), $http);
    }

    /** The store admin (never a staff token, never a customer / agency user). */
    private function owner(Request $request): Store|JsonResponse
    {
        $store = $request->user();
        if (! $store instanceof Store || StoreStaff::idFromRequest($request)) {
            return $this->respond(false, 'Only the store admin can manage staff.', [], 403);
        }

        return $store;
    }

    private function present(StoreStaff $s): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'mobile' => $s->mobile,
            'email' => $s->email,
            'permissions' => $s->permissions ?? [],
            'is_active' => (bool) $s->is_active,
            'has_password' => ! empty($s->password),
            'last_login_at' => $s->last_login_at?->toIso8601String(),
            'created_at' => $s->created_at?->toIso8601String(),
        ];
    }

    private function catalog(): array
    {
        $out = [];
        foreach (StoreStaff::GRANTABLE as $key => $label) {
            $out[] = ['key' => $key, 'label' => $label];
        }

        return $out;
    }

    /* ───────────── admin: manage staff ───────────── */

    /** POST /store-staff   body: { search?, status? (active|inactive) } */
    public function index(Request $request)
    {
        $store = $this->owner($request);
        if ($store instanceof JsonResponse) {
            return $store;
        }

        $q = StoreStaff::where('store_id', $store->id)->orderByDesc('id');

        if ($s = trim((string) $request->input('search'))) {
            $q->where(fn ($w) => $w->where('name', 'like', "%$s%")->orWhere('mobile', 'like', "%$s%")->orWhere('email', 'like', "%$s%"));
        }
        if (in_array($request->input('status'), ['active', 'inactive'], true)) {
            $q->where('is_active', $request->input('status') === 'active');
        }

        return $this->respond(true, 'Success', [
            'data' => $q->get()->map(fn ($s) => $this->present($s))->values(),
            'permission_catalog' => $this->catalog(),
            'default_permissions' => StoreStaff::DEFAULT_PERMISSIONS,
        ]);
    }

    /** POST /store-staff/save   body: { id?, name, mobile, email?, password?, permissions? } */
    public function save(Request $request)
    {
        $store = $this->owner($request);
        if ($store instanceof JsonResponse) {
            return $store;
        }

        $staff = null;
        if ($request->filled('id')) {
            $staff = StoreStaff::where('store_id', $store->id)->find($request->input('id'));
            if (! $staff) {
                return $this->respond(false, 'Staff member not found.', [], 404);
            }
        }

        $unique = fn ($col) => Rule::unique('store_staff', $col)->where('AgencyID', $store->AgencyID)->ignore($staff?->id);

        $v = Validator::make($request->all(), [
            'name' => 'required|string|max:120',
            'mobile' => ['required', 'digits_between:9,12', $unique('mobile')],
            'email' => ['nullable', 'email', 'max:255', $unique('email')],
            'password' => 'nullable|string|min:8|max:72',
            'permissions' => 'nullable|array',
            'permissions.*' => ['string', Rule::in(array_keys(StoreStaff::GRANTABLE))],
        ], [
            'mobile.unique' => 'A staff member with this mobile number already exists.',
            'email.unique' => 'A staff member with this email already exists.',
        ]);
        if ($v->fails()) {
            return $this->respond(false, $v->errors()->first(), ['errors' => $v->errors()], 422);
        }

        $mobile = $request->input('mobile');
        $email = $request->filled('email') ? strtolower(trim($request->input('email'))) : null;

        // A staff login must never shadow (or be shadowed by) a store owner's own login.
        if (Store::where('AgencyID', $store->AgencyID)->where('phone', $mobile)->exists()) {
            return $this->respond(false, 'This mobile number is already registered to a store.', [], 422);
        }
        if ($email && Store::where('email', $email)->exists()) {
            return $this->respond(false, 'This email is already registered to a store.', [], 422);
        }

        // New staff with neither a password nor (later) OTP is still fine: OTP is always available.
        $data = [
            'name' => trim($request->input('name')),
            'mobile' => $mobile,
            'email' => $email,
        ];

        if ($staff) {
            $before = $staff->permissions ?? [];
            $detailsDiff = array_diff_assoc(array_intersect_key($staff->only(['name', 'mobile', 'email']), $data), $data);

            if ($request->has('permissions')) {
                $data['permissions'] = StoreStaff::cleanPermissions($request->input('permissions'));
            }
            if ($request->filled('password')) {
                $data['password'] = Hash::make($request->input('password'));
            }
            $staff->update($data);

            if ($request->has('permissions')) {
                $added = array_values(array_diff($staff->permissions, $before));
                $removed = array_values(array_diff($before, $staff->permissions));
                if ($added || $removed) {
                    StoreStaffActivityLog::record($staff, 'permissions_changed', 'Permissions updated by store admin',
                        ['added' => $added, 'removed' => $removed], $request, 'owner');
                }
            }
            if ($detailsDiff) {
                StoreStaffActivityLog::record($staff, 'details_updated', 'Staff details updated by store admin', [], $request, 'owner');
            }
            if ($request->filled('password')) {
                $staff->revokeTokens(); // old sessions end when the password is reset
                StoreStaffActivityLog::record($staff, 'password_changed', 'Password set by store admin', [], $request, 'owner');
            }

            return $this->respond(true, 'Staff updated.', ['data' => $this->present($staff->fresh())]);
        }

        $data += [
            'AgencyID' => $store->AgencyID,
            'store_id' => $store->id,
            'password' => $request->filled('password') ? Hash::make($request->input('password')) : null,
            'permissions' => $request->has('permissions')
                ? StoreStaff::cleanPermissions($request->input('permissions'))
                : StoreStaff::DEFAULT_PERMISSIONS,
            'is_active' => true,
            'created_by' => $store->id,
        ];
        $staff = StoreStaff::create($data);

        StoreStaffActivityLog::record($staff, 'staff_created', 'Staff added by store admin',
            ['permissions' => $staff->permissions], $request, 'owner');

        return $this->respond(true, 'Staff added.', ['data' => $this->present($staff)]);
    }

    /** POST /store-staff/status   body: { id, is_active } */
    public function setStatus(Request $request)
    {
        $store = $this->owner($request);
        if ($store instanceof JsonResponse) {
            return $store;
        }

        $request->validate(['id' => 'required|integer', 'is_active' => 'required|boolean']);

        $staff = StoreStaff::where('store_id', $store->id)->find($request->input('id'));
        if (! $staff) {
            return $this->respond(false, 'Staff member not found.', [], 404);
        }

        $active = $request->boolean('is_active');
        $staff->update(['is_active' => $active]);

        if (! $active) {
            $staff->revokeTokens(); // signed out everywhere, right now
        }
        StoreStaffActivityLog::record($staff, $active ? 'staff_activated' : 'staff_deactivated',
            $active ? 'Access restored by store admin' : 'Access removed by store admin', [], $request, 'owner');

        return $this->respond(true, $active ? 'Staff activated.' : 'Staff deactivated.', ['data' => $this->present($staff)]);
    }

    /** POST /store-staff/logs?per_page=&page=   body: { staff_id?, action?, from?, to? } */
    public function logs(Request $request)
    {
        $store = $this->owner($request);
        if ($store instanceof JsonResponse) {
            return $store;
        }

        $perPage = min(max((int) $request->query('per_page', 25), 1), 100);

        $q = StoreStaffActivityLog::with('staff:id,name')
            ->where('store_id', $store->id)
            ->orderByDesc('id');

        if ($request->filled('staff_id')) {
            $q->where('staff_id', (int) $request->input('staff_id'));
        }
        if ($request->filled('action')) {
            $q->where('action', $request->input('action'));
        }
        if ($request->filled('from')) {
            $q->whereDate('created_at', '>=', Carbon::parse($request->input('from'))->toDateString());
        }
        if ($request->filled('to')) {
            $q->whereDate('created_at', '<=', Carbon::parse($request->input('to'))->toDateString());
        }

        $page = $q->paginate($perPage);

        return $this->respond(true, 'Success', [
            'data' => [
                'rows' => collect($page->items())->map(fn ($l) => [
                    'id' => $l->id,
                    'staff_id' => $l->staff_id,
                    'staff_name' => $l->staff?->name,
                    'actor' => $l->actor,
                    'action' => $l->action,
                    'description' => $l->description,
                    'meta' => $l->meta,
                    'ip' => $l->ip,
                    'created_at' => $l->created_at?->toIso8601String(),
                ])->values(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
        ]);
    }

    /* ───────────── staff + admin ───────────── */

    /** POST /store-staff/me  - fresh permissions, so the admin's changes show up without a re-login */
    public function me(Request $request)
    {
        $staff = $request->attributes->get('store_staff');

        if (! $staff) {
            return $this->respond(true, 'Success', ['is_staff' => false, 'permissions' => null]);
        }

        return $this->respond(true, 'Success', [
            'is_staff' => true,
            'staff' => ['id' => $staff->id, 'name' => $staff->name, 'mobile' => $staff->mobile, 'email' => $staff->email],
            'permissions' => $staff->permissions ?? [],
        ]);
    }

    /**
     * POST /store-staff/payments?per_page=&page=   body: { FromDate?, ToDate?, referneceNo? }
     * The staff dashboard feed: ONLY date, reference, amount and status. No commission, discounts,
     * totals or customer details are returned, so nothing sensitive can be read from the network tab.
     */
    public function payments(Request $request)
    {
        $store = $request->user();
        if (! $store instanceof Store) {
            return $this->respond(false, 'Unauthorized.', [], 403);
        }

        $perPage = min(max((int) $request->query('per_page', 25), 1), 100);

        $result = LoyaltyRedemption::StoreRedeemLedger($store, $perPage, [
            'FromDate' => $request->input('FromDate'),
            'ToDate' => $request->input('ToDate'),
            'referneceNo' => $request->input('referneceNo'),
            // customer_id is intentionally not forwarded
        ]);

        $page = $result['redemptions'];

        return $this->respond(true, 'Success', [
            'data' => [
                'rows' => collect($page->items())->map(fn ($r) => [
                    'id' => $r->redemption_id,
                    'date' => $r->redemption_date,
                    'reference' => $r->referneceNo,
                    'amount' => (float) $r->order_amount,
                    'status' => strtolower((string) $r->status),
                ])->values(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
        ]);
    }
}
