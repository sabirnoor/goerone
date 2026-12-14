<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class StoreStaffActivityLog extends Model
{
    protected $table = 'store_staff_activity_logs';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['meta' => 'array', 'created_at' => 'datetime'];

    /**
     * $actor: 'staff' = the staff member did it, 'owner' = the store admin did it (about that staff member).
     */
    public static function record(
        StoreStaff|int $staff,
        string $action,
        ?string $description = null,
        array $meta = [],
        ?Request $request = null,
        string $actor = 'staff'
    ): void {
        try {
            $s = $staff instanceof StoreStaff ? $staff : StoreStaff::find($staff);
            if (! $s) {
                return;
            }
            static::create([
                'AgencyID' => $s->AgencyID,
                'store_id' => $s->store_id,
                'staff_id' => $s->id,
                'actor' => $actor,
                'action' => $action,
                'description' => $description,
                'meta' => $meta ?: null,
                'ip' => $request?->ip(),
                'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e); // an audit-log failure must never break the real action
        }
    }

    public function staff()
    {
        return $this->belongsTo(StoreStaff::class, 'staff_id');
    }
}
