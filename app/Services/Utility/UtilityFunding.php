<?php

namespace App\Services\Utility;

use App\Models\RewardWallet;
use App\Models\WalletModel;
use Illuminate\Support\Facades\DB;

final class UtilityFunding
{
    public static function decimal(int $p): string
    {
        return ($p < 0 ? '-' : '').sprintf('%d.%02d', intdiv(abs($p), 100), abs($p) % 100);
    }

    public static function online(object $o): int
    {
        return $o->amount_paise - $o->wallet_paise - $o->reward_paise;
    }

    public static function coins(int $agency, int $customer): int
    {
        return (int) DB::table('reward_wallet')->where(['AgencyID' => $agency, 'status' => RewardWallet::STATUS_SUCCESS])
            ->where(function ($q) use ($customer) {
                $q->where(['payee_id' => $customer, 'type' => 'CR'])
                    ->orWhere(fn ($debits) => $debits->where('payer_id', $customer)->where('type', 'DR'));
            })->selectRaw("COALESCE(SUM(CASE WHEN type='CR' THEN ROUND(points*100) ELSE -ROUND(points*100) END),0) AS paise")->first()->paise;
    }

    public static function balances(int $agency, int $customer, int $program): array
    {
        $percent = DB::table('loyalty_program')->where('program_id', $program)->value('max_coin_usage_percent');

        return [
            'wallet_paise' => ScrizaPay::paise(WalletModel::getCurrentBalance($agency, $customer)) ?? 0,
            'reward_paise' => max(0, self::coins($agency, $customer)),
            'max_coin_percent' => max(0, min(100, (int) $percent)),
        ];
    }

    // Callers hold the customer lock and, for coin transfers, the agency lock.
    public static function canFund(object $o): bool
    {
        if ($o->customer_id == $o->AgencyID || min($o->wallet_paise, $o->reward_paise, self::online($o)) < 0) {
            return false;
        }
        if (!$o->wallet_paise && !$o->reward_paise) {
            return true;
        }
        $b = self::balances($o->AgencyID, $o->customer_id, $o->program_id);

        return $o->wallet_paise <= $b['wallet_paise']
            && $o->reward_paise <= min($b['reward_paise'], intdiv($o->amount_paise * $b['max_coin_percent'], 100));
    }

    private static function wallet(object $o, int $change, string $ref, string $remark): int
    {
        $balance = ScrizaPay::paise(WalletModel::getCurrentBalance($o->AgencyID, $o->customer_id));
        if ($balance === null || $balance + $change < 0 || !$change) {
            throw new \LogicException('Invalid recharge wallet balance.');
        }
        $after = self::decimal($balance + $change);
        $entry = WalletModel::create([
            'AgencyID' => $o->AgencyID, 'UserSysId' => $o->customer_id, 'customer_id' => $o->customer_id,
            'PType' => $change > 0 ? 'CR' : 'DR', 'amount' => self::decimal(abs($change)), 'BalanceAmount' => $after,
            'RefrenceNo' => $ref, 'PaymentMode' => UtilityGateway::PRODUCT,
            'Remark' => $remark, 'PlanType' => 13, 'approved' => 1, 'PaymentDate' => now(),
            'is_profit' => 0, 'credit_refund' => 0, 'IsCreditPayment' => 0,
        ]);
        DB::table('users')->where(['AgencyID' => $o->AgencyID, 'id' => $o->customer_id])->update(['WalletBalance' => $after]);

        return $entry->getKey();
    }

    private static function transfer(object $o, bool $refund): int
    {
        [$from, $to] = $refund ? [$o->AgencyID, $o->customer_id] : [$o->customer_id, $o->AgencyID];
        $amount = (int) $o->reward_paise;
        $before = self::coins($o->AgencyID, $from);
        if ($before < $amount || $amount <= 0) {
            throw new \LogicException('Invalid recharge reward balance.');
        }
        $entries = [[$from, 'DR', $before - $amount], [$to, 'CR', self::coins($o->AgencyID, $to) + $amount]];
        foreach ($entries as [$account, $type, $balance]) {
            $entry = RewardWallet::create([
                'AgencyID' => $o->AgencyID, 'UserSysId' => $from, 'customer_id' => $account,
                'payer_id' => $from, 'payee_id' => $to, 'ReferenceNo' => $refund ? 'RF'.$o->client_id : $o->client_id,
                'type' => $type, 'points' => self::decimal($amount), 'balance_points' => self::decimal($balance),
                'description' => $refund ? 'Mobile recharge refund' : UtilityGateway::PRODUCT,
                'status' => RewardWallet::STATUS_SUCCESS, 'RewardMode' => 'Pay', 'PlanType' => 13,
            ]);
            if ($type === 'DR') {
                $debit = $entry->getKey();
            }
        }

        return $debit;
    }

    // Only the verified gateway transition may post this credit.
    public static function topUp(object $o): int
    {
        $online = self::online($o);
        if ($online <= 0 || $o->wallet_topup_id || !$o->gateway_txnid) {
            throw new \LogicException('Invalid recharge top-up.');
        }

        return self::wallet($o, $online, $o->gateway_txnid, 'Recharge payment '.$o->client_id);
    }

    public static function debit(object $o): array
    {
        $cash = $o->amount_paise - $o->reward_paise;

        return [
            'wallet_debit_id' => $cash ? self::wallet($o, -$cash, $o->client_id, UtilityGateway::PRODUCT) : null,
            'reward_debit_id' => $o->reward_paise ? self::transfer($o, false) : null,
        ];
    }

    // Never infer a refund from the plan price alone. Pre-upgrade orders have no linked debits.
    public static function reverse(object $o): bool
    {
        $cash = $o->amount_paise - $o->reward_paise;
        if (!$o->funded_at || $o->refunded_at || min($cash, $o->reward_paise, self::online($o)) < 0
            || (self::online($o) && (!$o->wallet_topup_id || !$o->payment_transaction_id))) {
            return false;
        }
        $scope = ['AgencyID' => $o->AgencyID, 'customer_id' => $o->customer_id, 'PlanType' => 13];
        if ($cash) {
            $debit = DB::table('wallet')->where($scope + ['id' => $o->wallet_debit_id, 'RefrenceNo' => $o->client_id,
                'PType' => 'DR', 'approved' => 1])->lockForUpdate()->first();
            if (!$debit || ScrizaPay::paise($debit->amount) !== $cash) {
                return false;
            }
        }
        if ($o->reward_paise) {
            $debit = DB::table('reward_wallet')->where($scope + ['id' => $o->reward_debit_id, 'ReferenceNo' => $o->client_id,
                'payer_id' => $o->customer_id, 'payee_id' => $o->AgencyID, 'type' => 'DR', 'status' => RewardWallet::STATUS_SUCCESS])
                ->lockForUpdate()->first();
            if (!$debit || ScrizaPay::paise($debit->points) !== (int) $o->reward_paise
                || self::coins($o->AgencyID, $o->AgencyID) < $o->reward_paise) {
                return false;
            }
        }
        if ($cash) {
            self::wallet($o, $cash, 'RF'.$o->client_id, 'Mobile recharge refund');
        }
        if ($o->reward_paise) {
            self::transfer($o, true);
        }

        return true;
    }
}
