<?php

namespace App\Http\Middleware;

use App\Models\StoreStaff;
use App\Models\StoreStaffActivityLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Gate for STAFF tokens. Owner / admin / customer tokens pass straight through.
 *
 * It is DEFAULT-DENY: a staff token may only reach the paths listed below, and only when the
 * staff member holds the matching permission (checked live from the DB, so the admin's changes
 * apply on the very next request and a deactivated staff member is cut off immediately).
 *
 * Register on the same group as EnsureStoreApproved:
 *   Route::middleware(['auth:sanctum', EnsureStoreApproved::class, StoreStaffAccess::class])->group(...)
 */
class StoreStaffAccess
{
    /** Paths (relative to /api) every signed-in staff member may call. */
    private const ALWAYS = ['logout', 'store/logout', 'store-staff/me', 'push/unregister'];

    /** permission key => path patterns (Str::is wildcards). Anything not listed here is admin-only. */
    private const MAP = [
        'dashboard' => ['store-staff/payments'],
        'notifications' => ['notifications', 'notifications/*', 'push/register', 'push/test'],
        'cash_accept' => ['loyalty/verify-cash-customer', 'loyalty/swipe-eligibility', 'loyalty/validate-customer', 'loyalty/redeem', 'sms/sendotp', 'sms/verifyotp'],
        'manage_catalog' => ['service-master/list', 'service-master/save', 'service-master/status'],
        'create_bill' => ['store-pay/create', 'store-pay/status/*', 'service-master/active', 'voucher/voucher-validate', 'voucher/voucher-redemption'],
        'support' => ['support/options', 'support/rm', 'support/dashboard', 'support/tickets', 'support/tickets/*'],
        // 'my_qr' and 'pending_rewards': add their endpoints here once confirmed (see notes).
    ];

    public function handle(Request $request, Closure $next)
    {
        $staffId = StoreStaff::idFromRequest($request);
        if (! $staffId) {
            return $next($request);
        }

        $staff = StoreStaff::with('store')->find($staffId);
        $store = $request->user();

        if (
            ! $staff || ! $staff->is_active || ! $staff->store
            || (int) $staff->store_id !== (int) $store->id
            || ! $staff->store->is_active
        ) {
            $store->currentAccessToken()?->delete();

            return $this->deny('Your staff access has been disabled. Please contact the store admin.', 401, ['staff_disabled' => true]);
        }

        $path = preg_replace('#^api/#', '', $request->path());

        if (! Str::is(self::ALWAYS, $path)) {
            $needed = $this->permissionFor($path);

            if ($needed === null) {
                return $this->deny('This action is only available to the store admin.', 403);
            }
            if (! $staff->hasPermission($needed)) {
                return $this->deny('You do not have permission to do this.', 403, ['permission' => $needed]);
            }
        }

        $request->attributes->set('store_staff', $staff);

        $response = $next($request);
        $this->audit($request, $response, $staff, $path);

        return $response;
    }

    private function permissionFor(string $path): ?string
    {
        foreach (self::MAP as $permission => $patterns) {
            if (Str::is($patterns, $path)) {
                return $permission;
            }
        }

        return null;
    }

    /** Successful money-moving actions are written to the staff activity log. */
    private function audit(Request $request, $response, StoreStaff $staff, string $path): void
    {
        if (! $request->isMethod('post') || $path !== 'loyalty/redeem' || ! $this->succeeded($response)) {
            return;
        }

        $cash = (int) $request->input('is_cash', 0) === 1;
        StoreStaffActivityLog::record(
            $staff,
            $cash ? 'cash_accepted' : 'payment_redeemed',
            $cash ? 'Accepted a cash payment' : 'Processed a redemption',
            [
                'reference' => $request->input('ref'),
                'order_amount' => $request->input('order_amount'),
                'customer_id' => $request->input('user_id'),
            ],
            $request
        );
    }

    private function succeeded($response): bool
    {
        if (! method_exists($response, 'getData')) {
            return false;
        }
        $status = ((array) $response->getData(true))['status'] ?? null;

        return is_array($status) ? ($status['success'] ?? false) === true : $status === true;
    }

    private function deny(string $message, int $http, array $extra = [])
    {
        return response()->json(array_merge([
            'status' => ['success' => false, 'httpStatus' => $http],
            'message' => $message,
        ], $extra), $http);
    }
}
