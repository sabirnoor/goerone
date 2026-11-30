<?php

namespace App\Services\Support;

use App\Models\Store;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Who is calling. Resolved from the Sanctum token model, never from request input.
 *   Store model            -> store
 *   User UserType 1        -> admin  (level 2)
 *   User UserType 4        -> staff  (level 1)
 *   any other User         -> customer
 */
class SupportActor
{
    public function __construct(
        public string $type,      // admin | staff | store | customer
        public int $id,
        public int $agencyId,
        public $model,
    ) {}

    public static function from(Request $request): self
    {
        $u = $request->user();
        if (!$u) {
            throw new SupportException('Unauthenticated', 401);
        }
        if ($u instanceof Store) {
            return new self('store', (int) $u->id, (int) $u->AgencyID, $u);
        }
        if ($u instanceof User) {
            if ((int) $u->UserType === 1) return new self('admin', (int) $u->id, (int) $u->id, $u);
            if ((int) $u->UserType === 4) return new self('staff', (int) $u->id, (int) $u->AgencyID, $u);
            return new self('customer', (int) $u->id, (int) ($u->AgencyID ?: $u->UserSysId), $u);
        }
        throw new SupportException('Unsupported account.', 403);
    }

    public function isAdmin(): bool { return $this->type === 'admin'; }
    public function isStaff(): bool { return $this->type === 'staff'; }
    public function isInternal(): bool { return in_array($this->type, ['admin', 'staff'], true); }
    public function isRequester(): bool { return in_array($this->type, ['store', 'customer'], true); }

    public function requireAdmin(): void
    {
        if (!$this->isAdmin()) throw new SupportException('Only an admin can do this.', 403);
    }

    public function requireInternal(): void
    {
        if (!$this->isInternal()) throw new SupportException('Not allowed.', 403);
    }
}