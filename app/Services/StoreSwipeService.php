<?php

namespace App\Services;

use App\Models\LoyaltyReward;
use App\Models\Store;
use App\Models\StorePayment;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class StoreSwipeService
{
    private const TABLE = 'store_swipe_checkouts';

    // process_redemption may COMMIT internally. A MySQL session lock survives that
    // commit until the pending reward is recorded and the hold has been consumed.
    public function synchronized(Store $store, User $customer, callable $work)
    {
        return $this->withCheckoutLock($store->id, $customer->id, $work);
    }

    // Cleanup uses the same lock as checkout, but never waits behind a payment.
    public function withCheckoutLock(int $storeId, int $customerId, callable $work, bool $skipBusy = false)
    {
        $db = DB::connection();
        $level = $db->transactionLevel();
        $name = 'swipe:'.$storeId.':'.$customerId;
        $mysql = in_array($db->getDriverName(), ['mysql', 'mariadb'], true);
        abort_unless($mysql || (app()->runningUnitTests() && $db->getDriverName() === 'sqlite'), 503);
        if ($mysql && (int) $db->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$name, $skipBusy ? 0 : 5], false)->acquired !== 1) {
            if ($skipBusy) {
                return 0;
            }
            $this->conflict('Another checkout is in progress. Please try again.');
        }
        try {
            return $work();
        } finally {
            try {
                if ($db->transactionLevel() > $level) {
                    $db->rollBack($level);
                }
            } finally {
                if ($mysql) {
                    $db->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name], false);
                }
            }
        }
    }

    private function conflict(string $message): void
    {
        throw new HttpResponseException(response()->json([
            'status' => ['success' => false, 'httpStatus' => 409],
            'code' => 'SWIPE_REVIEW_REQUIRED', 'message' => $message,
        ], 409));
    }

    private function scope(Store $store, User $customer): array
    {
        abort_unless((int) $customer->AgencyID === (int) $store->AgencyID, 403);

        return ['agency_id' => $store->AgencyID, 'store_id' => $store->id, 'customer_id' => $customer->id];
    }

    public function eligibility(Store $store, User $customer, ?string $ownRef = null): array
    {
        $scope = $this->scope($store, $customer);
        $limited = config('swipes.enforce_limits', false)
            && (int) $store->swipelimit === 1 && (int) $store->vendortype !== 1;
        $daily = $limited ? (int) $store->monthlyswipe : null;
        $yearly = $limited ? (int) $store->swipeinyear : null;
        $now = now();
        $day = $now->copy()->startOfDay();
        $year = $now->copy()->startOfYear();
        $dailyUsed = $yearUsed = $held = 0;
        $lastOfferDate = null;
        $reset = null;
        $code = $limited ? 'ELIGIBLE' : 'UNLIMITED';
        $message = null;
        if ($limited) {
            abort_if($daily < 1 || $yearly < 1, 422, 'Invalid store reward limits. Please contact support.');
            // Count each completed sale once, including historical sales. A rejection
            // releases the swipe even if a discount was given on that same sale.
            $used = DB::table('redemption as r')->useWritePdo()
                ->where('r.AgencyID', $store->AgencyID)->where('r.user_id', $customer->id)
                ->where('r.stores_id', $store->id)->where('r.status', 'completed')
                ->where('r.redemption_date', '>=', $year)->where('r.redemption_date', '<', $year->copy()->addYear())
                ->whereNotExists(fn ($q) => $q->from('reward_wallet_temp as t')
                    ->whereColumn('t.redemption_id', 'r.redemption_id')->whereColumn('t.AgencyID', 'r.AgencyID')
                    ->where('t.status', 'FAILED'))
                ->where(fn ($q) => $q->where('r.discountCust', '>', 0)
                    ->orWhereExists(fn ($t) => $t->from('reward_wallet_temp as t')
                        ->whereColumn('t.redemption_id', 'r.redemption_id')->whereColumn('t.AgencyID', 'r.AgencyID')
                        ->where('t.points', '>', 0)->whereIn('t.status', ['PENDING', 'SUCCESS'])))
                ->selectRaw('COUNT(*) AS annual, MAX(r.redemption_date) AS last_offer, COUNT(CASE WHEN r.redemption_date >= ? THEN 1 END) AS today', [$day])
                ->first();
            $lastOfferDate = $used->last_offer ? Carbon::parse($used->last_offer)->toDateString() : null;
            $dailyUsed = (int) $used->today;
            $yearUsed = (int) $used->annual;
            $holds = DB::table(self::TABLE)->useWritePdo()->where($scope)
                ->whereNull('redemption_id')->where('reason_code', 'ELIGIBLE')->where('expires_at', '>', $now)
                ->when($ownRef !== null, fn ($q) => $q->where('reference', '<>', $ownRef));
            $reserved = $holds->selectRaw('COUNT(*) AS held, MIN(expires_at) AS earliest')->first();
            $held = (int) $reserved->held;
            if ($yearUsed >= $yearly) {
                $code = 'YEARLY_LIMIT_REACHED';
                $reset = $year->copy()->addYear();
                $message = "You’ve reached the annual limit of {$yearly} at this store ({$yearUsed} used this year). "
                    .'Your last qualifying bill was on '.Carbon::parse($lastOfferDate)->format('j F Y').'. '
                    .'You can still pay without a discount or cashback. Offers reset on '.$reset->format('j F Y').'.';
            } elseif ($dailyUsed >= $daily) {
                $code = 'DAILY_LIMIT_REACHED';
                $reset = $day->copy()->addDay();
                $message = 'You’ve used all your offers at this store today. You can still pay without a discount or cashback. Offers reset tomorrow.';
            } elseif ($dailyUsed + $held >= $daily || $yearUsed + $held >= $yearly) {
                $code = 'SWIPE_RESERVED';
                $reset = Carbon::parse($reserved->earliest);
                $message = 'Another checkout is using your last offer. You can still pay without a discount or cashback.';
            }
        }

        return [
            'payment_allowed' => true, 'reward_eligible' => $reset === null, 'swipe_limit_enabled' => $limited,
            'daily_limit' => $daily, 'daily_used' => $dailyUsed, 'daily_remaining' => $limited ? max(0, $daily - $dailyUsed - $held) : null,
            'yearly_limit' => $yearly, 'yearly_used' => $yearUsed, 'yearly_remaining' => $limited ? max(0, $yearly - $yearUsed - $held) : null,
            'last_offer_date' => $lastOfferDate,
            'reserved' => $held, 'reason_code' => $code, 'next_eligible_at' => $reset?->toIso8601String(), 'message' => $message,
        ];
    }

    public function storeView(array $state): array
    {
        unset($state['last_offer_date']);
        if (! $state['reward_eligible']) {
            $state['message'] = 'No offer is available for this customer. Collect the full bill amount.';
        }

        return $state;
    }

    // Called under the same customer/store lock for both pre-gateway and final checks.
    public function checkout(Store $store, User $customer, array $input, bool $reserve = false): array
    {
        $scope = $this->scope($store, $customer);
        $ref = (string) $input['ref'];
        $amount = (int) $input['order_amount'];
        $rewardId = $input['reward_id'] ?? null;
        $key = ['agency_id' => $store->AgencyID, 'store_id' => $store->id, 'reference' => $ref];
        $existing = DB::table(self::TABLE)->useWritePdo()->where($key)->first();
        if (($existing && ((int) $existing->customer_id !== (int) $customer->id || $existing->redemption_id))
            || DB::table('redemption')->useWritePdo()->where('AgencyID', $store->AgencyID)
                ->where('stores_id', $store->id)->where('referneceNo', $ref)->exists()) {
            $this->conflict('This payment reference has already been used.');
        }
        $bill = StorePayment::where('AgencyID', $store->AgencyID)->where('reference', $ref)->first();
        if ($bill && ((int) $bill->store_id !== (int) $store->id
            || (int) $bill->customer_id !== (int) $customer->id || $bill->status !== 'initiated'
            || bccomp((string) $bill->amount, (string) $amount, 2) !== 0)) {
            $this->conflict('The store bill does not match this payment.');
        }
        $state = $this->eligibility($store, $customer, $ref);
        $active = $existing && $existing->expires_at > now()->toDateTimeString();
        $review = 'Your offer has changed. Refresh the checkout and confirm the updated total.';
        // A late callback must never resolve an existing reference to a different bill.
        $wasEligible = $existing && in_array($existing->reason_code, ['ELIGIBLE', 'UNLIMITED'], true);
        if ($existing) {
            if ((int) $existing->reward_id !== (int) $rewardId || bccomp($existing->bill_amount, (string) $amount, 2) !== 0) {
                $this->conflict($review);
            }
            // Never add a previously declined discount after a rejection frees up a slot.
            if ($active && ! $wasEligible) {
                $state['reward_eligible'] = false;
                $state['reason_code'] = $existing->reason_code;
            }
        }
        $wire = $input['category_payload'] ?? null;
        $category = $allocation = null;
        $saved = $existing->category_quote ?? null;
        $itemized = !empty($bill?->category_lines);
        if ($itemized) {
            abort_unless(config('category.enabled') && $bill->reference === $ref && empty($input['is_cash'])
                && ($saved || !$bill->expires_at?->isPast()), 409, 'This category bill is unavailable.');
            $offers = $saved ? json_decode($saved, true, 512, JSON_THROW_ON_ERROR)['offers']
                : ($state['reward_eligible'] ? CategoryCashback::offers($store, $customer) : []);
            $preview = CategoryCashback::billPreview($bill->category_lines, $offers, $amount);
            if ($wire !== $preview['payload'] || ($rewardId ? (int) $rewardId : null) !== $preview['reward_id']) {
                $this->conflict('The category breakdown changed. Scan the bill again.');
            }
        }
        if (($itemized || $wire) && !empty($input['voucher_code'])) {
            abort_if(!empty($input['is_cash']) || ($bill && !$itemized), 422, 'Invalid voucher payment.');
            try {
                $validated = app(Voucher\VoucherRedeemService::class)->validate(
                    $customer, $input['voucher_code'], $amount, $store->id, null, $amount, $itemized ? $ref : null
                );
                $allocation = Voucher\ServiceBillRule::allocation(
                    $validated['voucher'], $itemized ? $bill->category_lines : CategoryCashback::decode($wire)
                );
            } catch (\App\Exceptions\VoucherException $e) {
                abort(422, $e->getMessage());
            }
        }
        if ($saved && (!$wire || (!$active && empty($input['pg_fee'])))) {
            $this->conflict($review);
        }
        if ($wire !== null) {
            abort_unless(config('category.enabled') && $state['reward_eligible'], 422, 'Category cashback is unavailable.');
            abort_if(($bill && !$itemized) || ($existing && !$saved), 409, 'This bill cannot be itemized.');
            abort_if(($reserve || !empty($input['pg_fee'])) && !config('category.online'), 422, 'Use wallet payment for category cashback.');
            abort_if(!empty($input['pg_fee']) && !$saved, 409, 'Missing category reservation.');
            [$reward, $category] = CategoryCashback::quote($store, $customer, $wire, $amount,
                $rewardId ? (int) $rewardId : null, $saved, $itemized, $bill?->category_lines ?? [], $allocation);
            $cashback = array_sum(array_column($category['lines'], 'cashback_paise'));
            $pricing = [
                'commission' => bcdiv((string) array_sum(array_column($category['lines'], 'commission_paise')), '100', 2),
                'cashback' => bcdiv((string) $cashback, '100', 2),
            ];
            abort_if(isset($input['expected_cashback_paise']) && (int) $input['expected_cashback_paise'] !== $cashback, 409, $review);
        } else {
            $reward = LoyaltyReward::where('AgencyID', $store->AgencyID)
                ->when($rewardId, fn ($q) => $q->where('reward_id', $rewardId), fn ($q) => $q->where('isdefault', 1))->first();
            if ($rewardId) {
                abort_unless($reward && !$reward->category_service_id && !$reward->isMultipleReward && (int) $reward->is_active === 1 && DB::table('stores_mapping')
                    ->where('AgencyID', $store->AgencyID)->where('stores_id', $store->id)
                    ->where('reward_id', $rewardId)->where('isdelete', 0)->exists(), 422, 'Offer unavailable at this store.');
            }
            if ($rewardId && $state['reward_eligible']) {
                abort_if(($reward->stock_quantity !== null && (int) $reward->stock_quantity < 1)
                    || ($reward->start_date && now()->lt(Carbon::parse($reward->start_date)))
                    || ($reward->end_date && now()->gt(Carbon::parse($reward->end_date)->endOfDay()))
                    || bccomp((string) $amount, (string) ($reward->ordervalue ?? 0), 2) < 0,
                    422, 'This offer is not available for the bill.');
            }
            $pricing = $rewardId ? calculateRewardDiscount($amount, $reward->toArray()) : [];
        }
        if (! $state['reward_eligible']) {
            // Commission is a settlement term, not a customer benefit.
            $pricing['customer_discount'] = $pricing['store_discount'] = $pricing['goerone_discount'] = 0;
        }
        $discount = number_format($pricing['customer_discount'] ?? 0, 2, '.', '');
        if (($existing && (bccomp($existing->discount, $discount, 2) !== 0
                || $wasEligible !== $state['reward_eligible']))
            || (! $state['reward_eligible'] && ! $existing && ! isset($input['expected_reward_eligible']))
            || (isset($input['expected_reward_eligible']) && (bool) $input['expected_reward_eligible'] !== $state['reward_eligible'])
            || (isset($input['expected_discount']) && bccomp((string) $input['expected_discount'], $discount, 2) !== 0)) {
            $this->conflict($review);
        }
        $earnsCashback = $reward && $state['reward_eligible']
            && bccomp((string) ($reward->rewardvalue ?? 0), '0', 4) > 0
            && bccomp((string) ($reward->max_reward_value ?? 0), '0', 2) > 0
            && bccomp((string) $amount, (string) ($reward->ordervalue ?? 0), 2) >= 0;
        if ($category) {
            $earnsCashback = $cashback > 0;
        }
        $needsHold = ! $state['reward_eligible'] || $earnsCashback || bccomp($discount, '0', 2) > 0;
        $holdsSlot = $state['swipe_limit_enabled'] && $needsHold;
        $expires = $holdsSlot ? min(now()->addMinutes(15), now()->startOfDay()->addDay()) : now();
        if (($reserve || ($category && !$existing)) && ! $active) {
            // All online bills need a lookup, even when no swipe slot is held.
            $values = [
                'bill_amount' => $amount, 'reward_id' => $rewardId, 'discount' => $discount,
                'reason_code' => $state['reason_code'], 'expires_at' => $expires, 'updated_at' => now(),
            ];
            if ($category) {
                $values['category_quote'] = json_encode($category, JSON_THROW_ON_ERROR);
            }
            if ($existing) {
                DB::table(self::TABLE)->where('id', $existing->id)->whereNull('redemption_id')->update($values);
            } else {
                DB::table(self::TABLE)->insert($scope + $key + $values + ['created_at' => now()]);
            }
        }
        $expires = $holdsSlot ? ($active ? $existing->expires_at : $expires->toDateTimeString()) : null;

        return compact('allocation', 'category', 'state', 'pricing', 'reward', 'discount', 'expires');
    }

    public function record(Store $store, User $customer, string $ref, int $amount, ?int $rewardId, array $quote, int $id, bool $applied): void
    {
        $key = $this->scope($store, $customer) + ['reference' => $ref];
        $values = [
            'redemption_id' => $id, 'bill_amount' => $amount, 'reward_id' => $rewardId,
            'discount' => $quote['discount'], 'reason_code' => $quote['state']['reason_code'],
            'reward_applied' => $applied, 'updated_at' => now(),
        ];
        $updated = DB::table(self::TABLE)->where($key)->whereNull('redemption_id')->update($values);
        if (! $updated && $quote['state']['swipe_limit_enabled']) {
            DB::table(self::TABLE)->insert($key + $values + ['expires_at' => now(), 'created_at' => now()]);
        }
    }

    public function result(User $customer, int $storeId, string $reference, int $redemptionId): ?array
    {
        $row = DB::table(self::TABLE)->where([
            'agency_id' => $customer->AgencyID, 'customer_id' => $customer->id, 'store_id' => $storeId,
            'reference' => $reference, 'redemption_id' => $redemptionId,
        ])->first(['reason_code', 'reward_applied', 'discount']);

        return $row ? [
            'reason_code' => $row->reason_code,
            'reward_applied' => (bool) $row->reward_applied,
            'offer_discount' => number_format($row->discount, 2, '.', ''),
        ] : null;
    }
}
