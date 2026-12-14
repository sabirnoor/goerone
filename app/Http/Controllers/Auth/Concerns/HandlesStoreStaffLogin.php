<?php

namespace App\Http\Controllers\Auth\Concerns;

use App\Models\Store;
use App\Models\StoreStaff;
use App\Models\StoreStaffActivityLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Store staff sign-in, shared by StoreAuthController's three entry points
 * (OTP request, OTP verify, email + password). Owners are always checked first.
 */
trait HandlesStoreStaffLogin
{
    protected function findStaffByMobile(int $agencyId, string $mobile): ?StoreStaff
    {
        return StoreStaff::with('store')->where('AgencyID', $agencyId)->where('mobile', $mobile)->first();
    }

    /** Returns a 403 response when this staff member cannot sign in right now, otherwise null. */
    protected function staffBlockedResponse(StoreStaff $staff): ?JsonResponse
    {
        $store = $staff->store;

        if (! $staff->is_active) {
            return $this->staffError('Your staff access is disabled. Please contact the store admin.', 403);
        }
        if (! $store || ! $store->isApproved() || ! $store->is_active) {
            return $this->staffError('This store is not active right now. Please contact the store admin.', 403);
        }

        return null;
    }

    /** Email + password. Returns null when the email is not a staff email (the normal store flow then continues). */
    protected function staffEmailLogin(Request $request, int $agencyId): ?JsonResponse
    {
        $email = strtolower(trim((string) $request->email));

        // A store owner's email always takes precedence.
        if (Store::where('email', $email)->exists()) {
            return null;
        }

        $staff = StoreStaff::with('store')->where('AgencyID', $agencyId)->where('email', $email)->first();
        if (! $staff) {
            return null;
        }

        $key = 'staff-login:'.$staff->id.'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return $this->staffError('Too many attempts. Please try again in a minute.', 429);
        }

        if (! $staff->password || ! Hash::check((string) $request->password, $staff->password)) {
            RateLimiter::hit($key, 60);

            return $this->staffError('Authorization unsuccessful. Either email id or password is invalid', 401);
        }
        RateLimiter::clear($key);

        return $this->staffBlockedResponse($staff) ?? $this->staffLoginResponse($staff, 'Logged In Successfully', $request);
    }

    protected function staffLoginResponse(StoreStaff $staff, string $message, ?Request $request = null): JsonResponse
    {
        if ($blocked = $this->staffBlockedResponse($staff)) {
            return $blocked;
        }

        $store = $staff->store;
        $store->store_relation_manager = $store->relation_manager
            ? User::select('id', 'name', 'mobile', 'email', 'countrycode')->find($store->relation_manager)
            : null;

        $staff->forceFill(['last_login_at' => now()])->save();
        StoreStaffActivityLog::record($staff, 'login', 'Signed in', [], $request ?? request());

        return response()->json([
            'status' => ['success' => true, 'httpStatus' => 200],
            'access_token' => $staff->issueToken(),
            'token_type' => 'Bearer',
            'store' => $store,
            // staff extras - the panel routes and builds its menu from these
            'is_staff' => true,
            'staff' => ['id' => $staff->id, 'name' => $staff->name, 'mobile' => $staff->mobile, 'email' => $staff->email],
            'permissions' => $staff->permissions ?? [],
            // same fields the owner login returns, so the existing frontend flow is untouched
            'verified' => true,
            'loggedin' => true,
            'store_exists' => true,
            'registration_status' => $store->registration_status,
            'onboarding_step' => (int) $store->onboarding_step,
            'rejection_reason' => null,
            'message' => $message,
        ]);
    }

    private function staffError(string $message, int $http): JsonResponse
    {
        return response()->json([
            'status' => ['success' => false, 'httpStatus' => $http],
            'message' => $message,
        ], $http);
    }
}
