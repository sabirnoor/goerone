<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ReferralActivity
{
    public static function campaigns(int $agency): Builder
    {
        return DB::table('referral_events as e')->where('e.agency', $agency)->whereNotNull('e.campaign_id')
            ->leftJoinSub(self::members($agency), 'activity', 'activity.user_id', '=', 'e.buyer')
            ->groupBy('e.campaign_id')->select('e.campaign_id')
            ->selectRaw('COUNT(*) AS registered, COUNT(e.activated_at) AS members,
                COUNT(COALESCE(e.qualified_at, activity.first_transaction_at)) AS converted');
    }

    // Historical credits could precede the first transaction. Read the activity itself.
    public static function members(int $agency): Builder
    {
        $members = DB::table('user_card')->where('AgencyID', $agency)
            ->whereIn('user_id', DB::table('users')->where('AgencyID', $agency)->select('id'))
            ->groupBy('user_id')->selectRaw('user_id, MIN(activation_date) as purchased_at');

        $dates = DB::query()->fromSub($members, 'm')
            ->leftJoin('referral_events as re', fn ($join) => $join->on('re.buyer', '=', 'm.user_id')
                ->where('re.agency', $agency))
            ->select('m.user_id', 'm.purchased_at', 're.qualified_at')
            ->selectSub(DB::table('redemption as r')->where('r.AgencyID', $agency)
                ->whereColumn('r.user_id', 'm.user_id')->where('r.status', 'completed')
                ->where('r.order_amount', '>', 0)
                ->whereRaw('r.redemption_date >= COALESCE(re.activated_at, m.purchased_at)')
                ->selectRaw('MIN(r.redemption_date)'), 'bill_at')
            ->selectSub(DB::table('voucher_orders as v')->whereColumn('v.customer_id', 'm.user_id')
                ->where('v.status', 'paid')->where('v.total_amount', '>', 0)
                ->whereRaw('v.paid_at >= COALESCE(re.activated_at, m.purchased_at)')
                ->selectRaw('MIN(v.paid_at)'), 'voucher_at');

        return DB::query()->fromSub($dates, 'activity')
            ->select('user_id', 'purchased_at')
            ->selectRaw('CASE
                WHEN qualified_at IS NOT NULL AND (bill_at IS NULL OR qualified_at <= bill_at)
                    AND (voucher_at IS NULL OR qualified_at <= voucher_at) THEN qualified_at
                WHEN bill_at IS NULL OR voucher_at < bill_at THEN voucher_at
                ELSE bill_at END AS first_transaction_at');
    }
}
