<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class StoreStaff extends Model
{
    protected $table = 'store_staff';

    protected $fillable = [
        'AgencyID', 'store_id', 'name', 'mobile', 'email', 'password',
        'permissions', 'is_active', 'last_login_at', 'created_by',
    ];

    protected $hidden = ['password'];

    protected $casts = [
        'permissions' => 'array',
        'is_active' => 'boolean',
        'last_login_at' => 'datetime',
    ];

    /**
     * Permissions the store admin may hand out. The three admin-only menus
     * (reward rules, vouchers, settlements) plus profile and staff management
     * are deliberately NOT here, so they can never be granted - not even by a crafted request.
     */
    public const GRANTABLE = [
        'dashboard' => 'Dashboard (payments received)',
        'notifications' => 'Notification bell',
        'my_qr' => 'My QR',
        'manage_catalog' => 'Manage products and services',
        'create_bill' => 'Create Bill & Request Payment',
        'cash_accept' => 'Accept Cash',
        'pending_rewards' => 'Pending Rewards',
        'support' => 'Help & Support',
    ];

    /** Given to every new staff member; the admin can untick any of them. */
    public const DEFAULT_PERMISSIONS = ['dashboard', 'notifications', 'my_qr', 'create_bill', 'cash_accept'];

    public function store()
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    public function hasPermission(string $key): bool
    {
        return in_array($key, $this->permissions ?? [], true);
    }

    /** Keep only keys that really are grantable, in catalog order, no duplicates. */
    public static function cleanPermissions($keys): array
    {
        $keys = is_array($keys) ? $keys : [];

        return array_values(array_intersect(array_keys(self::GRANTABLE), $keys));
    }

    /**
     * Staff tokens are ordinary Sanctum tokens on the Store model (so every existing store endpoint
     * keeps working unchanged), tagged with the ability "staff:{id}". Owner tokens have ['*'].
     */
    public static function idFromRequest(Request $request): ?int
    {
        $user = $request->user();
        if (! $user || ! method_exists($user, 'currentAccessToken')) {
            return null;
        }
        $token = $user->currentAccessToken();
        foreach ((array) ($token->abilities ?? []) as $ability) {
            if (is_string($ability) && str_starts_with($ability, 'staff:')) {
                return (int) substr($ability, 6);
            }
        }

        return null;
    }

    /** Issue a staff session token: abilities carry the staff id, name lets us revoke per staff member. */
    public function issueToken(): string
    {
        return $this->store->createToken('store-staff-'.$this->id, ['staff:'.$this->id])->plainTextToken;
    }

    public function revokeTokens(): void
    {
        $this->store?->tokens()->where('name', 'store-staff-'.$this->id)->delete();
    }
}
