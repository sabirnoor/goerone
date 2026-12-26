<?php

namespace App\Services;

use App\Models\LoyaltyReward;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class CategoryCashback
{
    public static function decode(string $wire): array
    {
        abort_if(strlen($wire) > 250 || !preg_match('/\A[01](?:;(?:0|[1-9]\d{0,9}),(?:0|[1-9]\d{0,9}),[1-9]\d{0,11})+\z/', $wire),
            422, 'Invalid category breakdown.');
        $parts = explode(';', $wire);
        $multi = array_shift($parts);
        $lines = $ids = [];
        foreach ($parts as $part) {
            [$service, $id, $amount] = array_map('intval', explode(',', $part));
            abort_if(isset($lines[$service]), 422, 'Combine duplicate categories.');
            $lines[$service] = ['service_id' => $service, 'reward_id' => $id, 'amount_paise' => $amount];
            if ($id) {
                $ids[$id] = true;
            }
        }
        abort_if((int) $multi !== (int) (count($ids) > 1), 422, 'Invalid reward count.');
        return array_values($lines);
    }

    public static function offers(Store $store, User $customer): array
    {
        $program = DB::table('user_card as u')->join('loyalty_card as c', 'u.card_id', '=', 'c.card_id')
            ->where('c.AgencyID', $store->AgencyID)->where('u.AgencyID', $store->AgencyID)->where('u.user_id', $customer->id)
            ->where('u.status', 'active')->whereDate('u.deactivation_date', '>=', today())->value('c.program_id');
        if (!$program || $store->vendortype == 1) {
            return [];
        }
        return self::available($store)->where('r.program_id', $program)
            ->orderBy('r.reward_id')->get(['s.id as service_id', 's.service_name', 'r.reward_id', 'r.program_id',
                'r.rewardtype', 'r.rewardvalue', 'r.max_reward_value', 'r.ordervalue', 'r.dealtype', 'r.dealvalue'])
            ->map(fn ($row) => (array) $row)->all();
    }

    public static function available(Store $store)
    {
        return DB::table('reward as r')->join('service_masters as s', 's.id', '=', 'r.category_service_id')
            ->where('s.AgencyID', $store->AgencyID)->where('s.status', 1)
            ->whereIn('s.id', DB::table('store_service_mapping')->where('AgencyID', $store->AgencyID)
                ->where('store_id', $store->id)->select('service_id'))
            ->where('r.AgencyID', $store->AgencyID)
            ->where('r.is_active', 1)->where('r.approval_status', 1)->where('r.isdefault', 0)
            ->where('r.isMultipleReward', 0)->whereNull('r.discount_enabled')->whereNull('r.stock_quantity')
            ->where('r.rewardvalue', '>', 0)->where('r.max_reward_value', '>', 0)
            ->where(fn ($q) => $q->whereNull('r.start_date')->orWhere('r.start_date', '<=', now()))
            ->where(fn ($q) => $q->whereNull('r.end_date')->orWhereDate('r.end_date', '>=', today()))
            ->whereIn('r.reward_id', DB::table('stores_mapping')->where('AgencyID', $store->AgencyID)
                ->where('stores_id', $store->id)->where('isdelete', 0)->select('reward_id'));
    }

    public static function billLines(Store $store, array $rows, int $amount): array
    {
        abort_unless(config('category.enabled') && $store->vendortype != 1, 422, 'Category billing is unavailable.');
        $names = self::available($store)->pluck('s.service_name', 's.id');
        $lines = [];
        $length = 1;
        foreach ($rows as $row) {
            $id = (int) $row['service_id'];
            $paise = (int) $row['amount_paise'];
            abort_if(isset($lines[$id]) || ($id && !$names->has($id)), 422, 'Choose each available category once.');
            $lines[$id] = ['service_id' => $id, 'service_name' => $id ? $names[$id] : 'Other purchases', 'amount_paise' => $paise];
            // Allow the largest supported reward ID, before the membership is known.
            $length += strlen(";$id,9999999999,$paise");
        }
        abort_if($length > 250 || !array_filter(array_keys($lines)) || array_sum(array_column($lines, 'amount_paise')) !== $amount * 100,
            422, 'Check the category total and payment size.');
        return array_values($lines);
    }

    public static function billPreview(array $lines, array $offers, int $amount): array
    {
        $priced = self::calculate($lines, $offers, $amount * 100, false, true);
        $ids = array_unique(array_filter(array_column($priced, 'reward_id')));
        $wire = count($ids) > 1 ? '1' : '0';
        foreach ($priced as $line) {
            $wire .= ';'.$line['service_id'].','.$line['reward_id'].','.$line['amount_paise'];
        }
        return ['lines' => $lines, 'reward_id' => count($ids) === 1 ? reset($ids) : null,
            'payload' => $ids ? $wire : null, 'cashback_paise' => array_sum(array_column($priced, 'cashback_paise'))];
    }

    public static function publicOffers(array $offers): array
    {
        return array_map(fn ($r) => array_diff_key($r, ['dealtype' => true, 'dealvalue' => true]), $offers);
    }

    private static function benefit(int $amount, $type, $value): int
    {
        $raw = (int) $type === 0 ? bcdiv(bcmul((string) $amount, (string) $value, 8), '100', 8)
            : bcmul((string) $value, '100', 8);
        return (int) bcadd($raw, '0.5', 0);
    }

    // One service per offer and one row per service. Fixed benefits and caps apply once.
    public static function calculate(array $lines, array $offers, int $total, bool $checkIds = true, bool $storeBill = false, array $shares = []): array
    {
        abort_if(array_sum(array_column($lines, 'amount_paise')) !== $total, 422, 'Category amounts must match the bill.');
        $result = [];
        foreach ($lines as $line) {
            $amount = $line['amount_paise'];
            $service = $line['service_id'];
            abort_if(isset($result[$service]) || $amount <= 0, 422, 'Check category amounts and duplicates.');
            $best = $commission = $id = 0;
            $known = $storeBill || $service === 0; // Uncovered remainder of a mixed bill.
            foreach ($offers as $r) {
                if ((int) $r['service_id'] !== $service) {
                    continue;
                }
                $known = true;
                if ($amount < bcmul((string) ($r['ordervalue'] ?? 0), '100', 2)) {
                    continue;
                }
                $value = min(self::benefit($amount, $r['rewardtype'], $r['rewardvalue']),
                    (int) bcmul((string) $r['max_reward_value'], '100'));
                if ($value > $best) {
                    $best = $value;
                    $selected = $r;
                    $commission = self::benefit($amount, $r['dealtype'], $r['dealvalue'] ?? 0);
                    $id = (int) $r['reward_id'];
                }
            }
            abort_if(!$known || $best > $amount || $commission < 0 || $commission > $amount, 422, 'Invalid category or offer.');
            abort_if($checkIds && $id !== $line['reward_id'], 409, 'Offers changed. Review the bill.');
            // Preserve the original commission and offer. Cashback uses net spend.
            $net = $amount - ($shares[count($result)] ?? 0);
            if ($id && $net !== $amount) {
                $best = $net < bcmul((string) ($selected['ordervalue'] ?? 0), '100', 2) ? 0
                    : min($net, $best, self::benefit($net, $selected['rewardtype'], $selected['rewardvalue']));
            }
            $result[$service] = ['service_id' => $service, 'reward_id' => $id, 'amount_paise' => $amount,
                'cashback_paise' => $best, 'commission_paise' => $commission];
        }
        return array_values($result);
    }

    public static function quote(Store $store, User $user, string $wire, int $amount, ?int $parent, ?string $saved, bool $storeBill = false, array $billLines = [], ?array $voucher = null): array
    {
        $snapshot = $saved ? json_decode($saved, true, 512, JSON_THROW_ON_ERROR) : null;
        $offers = $snapshot['offers'] ?? self::offers($store, $user);
        if ($snapshot && $snapshot['wire'] !== $wire) {
            abort(409, 'Category reservation changed.');
        }
        abort_unless($offers, 422, 'Category offers unavailable.');
        $lines = self::calculate(self::decode($wire), $offers, $amount * 100, true, $storeBill, $voucher['shares'] ?? []);
        abort_unless(array_filter(array_column($lines, 'service_id')), 422, 'Choose a purchase category.');
        $ids = array_unique(array_filter(array_column($lines, 'reward_id')));
        $single = count($ids) === 1 ? reset($ids) : null;
        abort_if($single !== $parent, 409, 'Reward does not match the bill.');
        $base = LoyaltyReward::where('AgencyID', $store->AgencyID)->where('is_active', 1);
        $default = (clone $base)->where('isdefault', 1)->sole();
        $reward = $single ? $base->where('reward_id', $single)->sole()
            : ($ids ? $base->where('isMultipleReward', 1)->sole() : $default);
        foreach ($lines as &$line) {
            $line['reward_id'] = $line['reward_id'] ?: $default->reward_id;
        }
        unset($line);
        $data = compact('wire', 'offers', 'lines');
        if ($voucher) {
            $data['voucher'] = $voucher;
        }
        if ($storeBill) {
            $data['store_bill'] = true;
            $data['bill_names'] = array_column($billLines, 'service_name', 'service_id');
        }
        $data['default'] = (int) $default->reward_id;
        $data['parent'] = $reward->reward_id;
        abort_if($snapshot && $snapshot != $data, 409, 'Category reservation changed.');
        return [$reward, $data];
    }
}
