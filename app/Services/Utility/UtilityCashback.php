<?php

namespace App\Services\Utility;

use App\Models\RewardWallet;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class UtilityCashback
{
    public static function active(int $agency, int $program, string $service = 'mobile_prepaid'): ?array
    {
        $date = today()->toDateString();
        $row = DB::table('membership_utility_benefits as m')->join('utility_benefits as b', 'b.id', '=', 'm.benefit_id')
            ->where(['m.AgencyID' => $agency, 'b.AgencyID' => $agency, 'm.program_id' => $program, 'm.service' => $service, 'm.reserved' => 1, 'm.enabled' => 1])
            ->whereNull('b.superseded_at')
            ->where(fn ($q) => $q->whereNull('b.starts_on')->orWhere('b.starts_on', '<=', $date))
            ->where(fn ($q) => $q->whereNull('b.ends_on')->orWhere('b.ends_on', '>=', $date))
            ->first(['m.id', 'm.service', 'm.period', 'm.kind', 'm.threshold', 'm.value', 'm.cap',
                'b.name', 'b.eligibility', 'b.occurrences', 'b.reset_period', 'b.period_limit', 'b.starts_on', 'b.ends_on']);

        return $row ? (array) $row : null;
    }

    public static function forMember(User $user, int $program, string $service = 'mobile_prepaid'): ?array
    {
        $rule = self::active($user->AgencyID, $program, $service);
        if (($rule['reset_period'] ?? null) === 'membership') {
            $start = DB::table('user_card as uc')->join('loyalty_card as c', 'uc.card_id', '=', 'c.card_id')
                ->where(['uc.AgencyID' => $user->AgencyID, 'c.AgencyID' => $user->AgencyID, 'uc.user_id' => $user->id, 'c.program_id' => $program, 'uc.status' => 'active'])
                ->where('uc.activation_date', '<=', now())->whereDate('uc.deactivation_date', '>=', today())->max('uc.activation_date');
            abort_unless($start, 403);
            $rule['membership_start'] = $start;
        }

        return $rule;
    }

    public static function preview(int $agency, int $customer, int $program, ?array $rule): ?array
    {
        if (! $rule) {
            return null;
        }
        $now = now();
        $txn = $rule['period'] === 'transaction';
        $key = match ($rule['period']) {
            'monthly' => $now->format('Y-m'),'yearly' => $now->format('Y'),'transaction' => 'transaction',
        };
        $rows = DB::table('utility_cashbacks as c')->where(['c.AgencyID' => $agency, 'c.customer_id' => $customer, 'c.program_id' => $program,
            'c.service' => $rule['service'] ?? 'mobile_prepaid', 'c.period_key' => $key]);
        $count = 0;
        $remaining = null;
        $spent = 0;
        $claimed = false;
        if ($txn) {
            $start = match ($rule['reset_period'] ?? 'monthly') {
                'monthly' => $now->copy()->startOfMonth(),'yearly' => $now->copy()->startOfYear(),'membership' => $rule['membership_start'],
            };
            // Older ledger entries include below-minimum recharges. Check the original rule.
            $totals = $rows->join('membership_utility_benefits as m', 'm.id', '=', 'c.benefit_id')
                ->where('m.AgencyID', $agency)->where('c.created_at', '>=', $start)
                ->whereColumn('c.spend_paise', '>=', 'm.threshold')
                ->selectRaw('COUNT(*) as transactions, SUM(c.cashback_paise) as earned')->first();
            $count = (int) $totals->transactions;
            if (isset($rule['period_limit'])) {
                $remaining = max(0, $rule['period_limit'] - (int) $totals->earned);
            }
        } else {
            $totals = $rows->selectRaw('SUM(spend_paise) as spent, COUNT(claim_key) as claims')->first();
            $spent = (int) $totals->spent;
            $claimed = $totals->claims > 0;
        }
        unset($rule['membership_start']);

        return $rule + ['spent' => $spent, 'claimed' => $claimed, 'period_key' => $key, 'transaction_count' => $count, 'remaining_limit' => $remaining];
    }

    public static function estimate(?array $offer, int $amount): int
    {
        if (! $offer || $offer['claimed'] || $offer['threshold'] > $offer['spent'] + $amount) {
            return 0;
        }
        $txn = $offer['period'] === 'transaction';
        if ($txn) {
            $n = max(1, (int) ($offer['occurrences'] ?? 1));
            $next = ($offer['transaction_count'] ?? 0) + 1;
            $eligible = match ($offer['eligibility'] ?? 'every') {
                'every' => true,'first' => $next <= $n,'nth' => $next === $n,'every_nth' => $next % $n === 0,default => false,
            };
            if (! $eligible) {
                return 0;
            }
        }
        $base = $txn ? $amount : (int) $offer['threshold'];
        $reward = $offer['kind'] === 'fixed' ? (int) $offer['value'] : intdiv($base * $offer['value'] + 5000, 10000);

        return min($reward, (int) $offer['cap'], $base, $offer['remaining_limit'] ?? PHP_INT_MAX);
    }

    // The caller holds both the customer and order locks throughout settlement.
    public static function settle(object $order): int
    {
        $rule = json_decode($order->benefit ?? 'null', true);
        if (empty($rule['id']) || (!$order->payment_transaction_id && empty($order->funded_at))) {
            return 0;
        }
        $txn = $rule['period'] === 'transaction';
        if ($txn && $order->amount_paise < $rule['threshold']) {
            return 0;
        }
        $offer = self::preview($order->AgencyID, $order->customer_id, $order->program_id, $rule);
        $amount = self::estimate($offer, (int) $order->amount_paise);
        $key = $offer['period_key'];
        $claim = $txn ? $order->client_id : $key;
        $id = DB::table('utility_cashbacks')->insertGetId([
            'AgencyID' => $order->AgencyID, 'customer_id' => $order->customer_id, 'program_id' => $order->program_id, 'service' => $order->service,
            'benefit_id' => $rule['id'], 'utility_transaction_id' => $order->id, 'period_key' => $key, 'claim_key' => $amount ? $claim : null,
            'transaction_sequence' => $txn ? $offer['transaction_count'] + 1 : null,
            'spend_paise' => $order->amount_paise, 'cashback_paise' => $amount, 'created_at' => now()]);
        if (! $amount) {
            return 0;
        }
        $balance = UtilityFunding::coins($order->AgencyID, $order->customer_id);
        $wallet = RewardWallet::create([
            'AgencyID' => $order->AgencyID, 'UserSysId' => $order->AgencyID, 'customer_id' => $order->customer_id,
            'payer_id' => $order->AgencyID, 'payee_id' => $order->customer_id, 'ReferenceNo' => $order->client_id,
            'type' => RewardWallet::TYPE_CREDIT, 'points' => self::decimal($amount), 'balance_points' => self::decimal($balance + $amount),
            'description' => 'Mobile recharge cashback', 'status' => RewardWallet::STATUS_SUCCESS, 'RewardMode' => 'Earn', 'PlanType' => 13]);
        DB::table('utility_cashbacks')->where('id', $id)->update(['reward_wallet_id' => $wallet->getKey()]);

        return $amount;
    }

    private static function decimal(int $paise): string
    {
        return ($paise < 0 ? '-' : '').intdiv(abs($paise), 100).'.'.str_pad((string) (abs($paise) % 100), 2, '0', STR_PAD_LEFT);
    }
}
