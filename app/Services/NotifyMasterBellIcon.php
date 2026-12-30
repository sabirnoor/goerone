<?php

namespace App\Services;

use App\Models\NotificationMaster;
use App\Models\StoreStaff;
use App\Models\User;
use App\Services\Push\PushNotifier;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * In-app bell notifications for every audience (store, admin, staff, customer).
 * Not the same as GoerOneNotifier (WhatsApp / email); a notifier can call this for the bell.
 *
 * send() and sendToRole() never throw, so they are safe to call inside payment flows.
 */
class NotifyMasterBellIcon
{
    public const STORE = 'store';

    public const ADMIN = 'admin';

    public const STAFF = 'staff';

    public const CUSTOMER = 'customer';

    private const HIDDEN_FROM_STORES = ['cashback_released', 'cashback_rejected'];

    private function pendingStoreTemplate(array $data): string
    {
        if (! isset($data['customer'], $data['ref'])) {
            return 'Cashback is pending approval.';
        }

        // Never substitute an amount to satisfy a stale store template.
        $template = config('notification_master.types.cashback_pending.message');
        if (! is_string($template) || str_contains(str_replace(['{customer}', '{ref}'], '', $template), '{')) {
            return 'Cashback for {customer} (Ref {ref}) is pending approval.';
        }

        return $template;
    }

    private function pendingStoreData(array $data): array
    {
        return array_intersect_key($data, array_flip(['customer', 'ref', 'redemption_id', 'by_store']));
    }

    // Older notifications contain the amount in both the rendered message and the payload.
    public function redactStoreCashback(NotificationMaster $row): void
    {
        if ($row->recipient_type === self::STORE && $row->type === 'cashback_pending') {
            $row->data = $this->pendingStoreData($row->data ?? []);
            $row->message = $this->render($this->pendingStoreTemplate($row->data), $row->data);
        }
    }

    /**
     * Resolve who the authenticated account is. Follows the existing convention:
     * a Store model has no UserType; users.UserType 1 = admin, 4 = staff, anything else = customer.
     *
     * @return array [recipient_type, recipient_id, AgencyID]
     */
    public static function recipientFor($user): array
    {
        if (! isset($user->UserType)) {
            return [self::STORE, (int) $user->id, (int) $user->AgencyID];
        }

        $userType = (int) $user->UserType;

        if ($userType === 1) {
            return [self::ADMIN, (int) $user->id, (int) $user->id];
        }
        if ($userType === 4) {
            return [self::STAFF, (int) $user->id, (int) $user->AgencyID];
        }

        return [self::CUSTOMER, (int) $user->id, (int) $user->AgencyID];
    }

    /**
     * Create one notification. Returns null when skipped (unknown type, duplicate, or failure).
     */
    public function send(
        string $type,
        string $recipientType,
        int $recipientId,
        int $agencyId,
        array $payload = [],
        ?string $dedupeKey = null,
        bool $push = true
    ): ?NotificationMaster {
        if ($recipientType === self::STORE && in_array($type, self::HIDDEN_FROM_STORES, true)) {
            return null;
        }

        try {
            $definition = config("notification_master.types.$type");
            if (! $definition) {
                Log::warning("NotifyMasterBellIcon: unknown notification type [$type]");

                return null;
            }

            if ($recipientType === self::STORE && $type === 'cashback_pending') {
                $payload = $this->pendingStoreData($payload);
                $definition['message'] = $this->pendingStoreTemplate($payload);
            }

            $actionUrl = $payload['action_url']
                ?? (isset($definition['action_url']) ? $this->render($definition['action_url'], $payload) : null);

            $row = NotificationMaster::create([
                'AgencyID' => $agencyId,
                'recipient_type' => $recipientType,
                'recipient_id' => $recipientId,
                'type' => $type,
                'title' => $this->render($definition['title'], $payload),
                'message' => $this->render($definition['message'], $payload),
                'data' => $payload,
                'action_url' => $actionUrl,
                'dedupe_key' => $dedupeKey,
            ]);

            // Same notification on the phone (customer / store apps). Never throws.
            if ($push) {
                PushNotifier::afterBell($row);
            }

            return $row;
        } catch (QueryException $e) {
            // 23000 = duplicate dedupe_key: the notification already exists, which is fine
            if ((string) $e->getCode() !== '23000') {
                Log::error('NotifyMasterBellIcon: insert failed - '.$e->getMessage());
            }

            return null;
        } catch (\Throwable $e) {
            Log::error('NotifyMasterBellIcon: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Fan out one row per person so read state stays individual.
     * $role: 'admin' (the agency owner) or 'staff' (UserType 4 under the agency).
     *
     * @return int number of notifications created
     */
    public function sendToRole(
        string $role,
        int $agencyId,
        string $type,
        array $payload = [],
        ?string $dedupeKey = null
    ): int {
        try {
            $query = User::without('details', 'agency', 'symbal')->where('active', 1);

            if ($role === self::ADMIN) {
                $query->where('id', $agencyId)->where('UserType', 1);
            } elseif ($role === self::STAFF) {
                $query->where('AgencyID', $agencyId)->where('UserType', 4);
            } else {
                return 0;
            }

            $count = 0;
            foreach ($query->pluck('id') as $id) {
                if ($this->send($type, $role, (int) $id, $agencyId, $payload, $dedupeKey)) {
                    $count++;
                }
            }

            return $count;
        } catch (\Throwable $e) {
            Log::error('NotifyMasterBellIcon::sendToRole - '.$e->getMessage());

            return 0;
        }
    }

    // ---------------------------------------------------------------- bell feed (scoped to the caller)
    //
    // $staff is the store staff member behind a store token (or null for the store admin / everyone else).
    // Staff see the store's notifications but keep their OWN read state in store_staff_notification_reads.

    public function list($user, int $perPage = 20, bool $unreadOnly = false, ?StoreStaff $staff = null)
    {
        $query = $this->feed($user, $staff)->orderByDesc('id');
        if ($unreadOnly) {
            $this->onlyUnread($query, $user, $staff);
        }
        $page = $query->paginate($perPage);
        foreach ($page as $row) {
            $this->redactStoreCashback($row);
        }

        if ($staff) {
            $reads = DB::table('store_staff_notification_reads')
                ->where('staff_id', $staff->id)
                ->whereIn('notification_id', $page->getCollection()->pluck('id'))
                ->pluck('read_at', 'notification_id');

            $page->getCollection()->transform(function ($n) use ($reads) {
                $n->setAttribute('read_at', $reads[$n->id] ?? null); // the admin's read_at must not leak to staff

                return $n;
            });
        }

        return $page;
    }

    public function unreadCount($user, ?StoreStaff $staff = null): int
    {
        return $this->onlyUnread($this->feed($user, $staff), $user, $staff)->count();
    }

    public function markRead($user, int $id, ?StoreStaff $staff = null): int
    {
        if ($staff) {
            // must be a notification this staff member can actually see
            if (! $this->feed($user, $staff)->where('id', $id)->exists()) {
                return 0;
            }

            return DB::table('store_staff_notification_reads')->insertOrIgnore([
                'staff_id' => $staff->id, 'notification_id' => $id, 'read_at' => now(),
            ]);
        }

        return $this->feed($user)->where('id', $id)->whereNull('read_at')->update(['read_at' => now()]);
    }

    public function markAllRead($user, ?StoreStaff $staff = null): int
    {
        if ($staff) {
            $ids = $this->onlyUnread($this->feed($user, $staff), $user, $staff)->pluck('id');
            $rows = $ids->map(fn ($id) => ['staff_id' => $staff->id, 'notification_id' => $id, 'read_at' => now()])->all();
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('store_staff_notification_reads')->insertOrIgnore($chunk);
            }

            return count($rows);
        }

        return $this->feed($user)->whereNull('read_at')->update(['read_at' => now()]);
    }

    /** Schedule daily: deletes read notifications older than retention_days. */
    public static function prune(): int
    {
        $days = (int) config('notification_master.retention_days', 90);

        $deleted = NotificationMaster::whereNotNull('read_at')
            ->where('read_at', '<', now()->subDays($days))
            ->delete();

        // drop staff read-marks whose notification no longer exists
        DB::table('store_staff_notification_reads')
            ->whereNotIn('notification_id', NotificationMaster::select('id'))
            ->delete();

        return $deleted;
    }

    // ---------------------------------------------------------------- internals

    private function feed($user, ?StoreStaff $staff = null)
    {
        [$type, $id, $agency] = self::recipientFor($user);

        $query = NotificationMaster::where('recipient_type', $type)->where('recipient_id', $id);
        if ($type === self::CUSTOMER) {
            $query->where('AgencyID', $agency);
        }

        if ($type === self::STORE) {
            $query->whereNotIn('type', self::HIDDEN_FROM_STORES);
        }

        if ($staff) {
            // only what happened since this person joined, and no support tickets without the support permission
            $query->where('created_at', '>=', $staff->created_at);
            if (! $staff->hasPermission('support')) {
                $query->where('type', 'not like', 'support\\_%');
            }
        }

        return $query;
    }

    private function onlyUnread($query, $user, ?StoreStaff $staff)
    {
        if (! $staff) {
            return $query->whereNull('read_at');
        }

        $table = (new NotificationMaster)->getTable();

        return $query->whereNotExists(function ($q) use ($staff, $table) {
            $q->select(DB::raw(1))
                ->from('store_staff_notification_reads as r')
                ->whereColumn('r.notification_id', $table.'.id')
                ->where('r.staff_id', $staff->id);
        });
    }

    private function render(string $template, array $payload): string
    {
        $moneyKeys = config('notification_master.money_keys', []);
        $pairs = [];

        foreach ($payload as $key => $value) {
            if (is_array($value) || is_object($value)) {
                continue;
            }
            $pairs['{'.$key.'}'] = (in_array($key, $moneyKeys, true) && is_numeric($value))
                ? number_format((float) $value, 2)
                : (string) $value;
        }

        return strtr($template, $pairs);
    }
}
