<?php

namespace App\Support;

class RewardOffer
{
    public static function parseSlabs($raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        return is_array($raw) ? array_values($raw) : [];
    }

    /** Discount components this reward really has (switched on, has value, has slabs) */
    private static function activeParts($r): array
    {
        $v = $r->discount_enabled;
        $n = ($v === null || $v === '') ? null : (int) $v; // 0 GoerOne, 1 Store, 2 Both
        $parts = [];

        $g = self::parseSlabs($r->maxdiscount_slabs);
        if (in_array($n, [0, 2], true) && (float) $r->custvalue > 0 && $g) {
            $parts[] = ['source' => 'goerone', 'slabs' => $g];
        }
        $s = self::parseSlabs($r->store_maxdiscount_slabs);
        if (in_array($n, [1, 2], true) && (float) $r->store_disc_value > 0 && $s) {
            $parts[] = ['source' => 'store', 'slabs' => $s];
        }
        return $parts;
    }

    private static function partRate($r, string $source, float $slabMax): array
    {
        $cap = round($slabMax, 2);

        if ($source === 'store') {
            $fixed = (int) $r->store_disc_type === 1;
            $val = (float) $r->store_disc_value;
            return ['fixed' => $fixed, 'pct' => $fixed ? 0 : $val, 'amount' => $fixed ? $val : 0, 'cap' => $cap];
        }

        $share = (float) $r->custvalue;
        if ((int) $r->goerone_discount_type === 1) {
            return ['fixed' => true, 'pct' => 0, 'amount' => $share, 'cap' => $cap];
        }
        // paid from order amount: custvalue is already a % of the bill
        if ((int) $r->goerone_discount_source === 1) {
            return ['fixed' => false, 'pct' => $share, 'amount' => 0, 'cap' => $cap];
        }
        // paid from commission: % of the merchant commission
        $own = round(((float) $r->dealvalue * $share) / 100, 2);
        $fixed = (int) $r->dealtype === 1;
        return ['fixed' => $fixed, 'pct' => $fixed ? 0 : $own, 'amount' => $fixed ? $own : 0, 'cap' => $cap];
    }

    public static function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }

    /** null when the reward gives neither a discount nor a cashback */
    public static function headline($r): ?array
    {
        $parts = [];
        foreach (self::activeParts($r) as $p) {
            $max = 0;
            $maxes = [];
            foreach ($p['slabs'] as $sl) {
                $m = (float) ($sl['max_discount'] ?? 0);
                $maxes[] = $m;
                $max = max($max, $m);
            }
            $rate = self::partRate($r, $p['source'], $max);
            $amount = $rate['fixed']
                ? ($rate['cap'] > 0 ? min($rate['amount'], $rate['cap']) : $rate['amount'])
                : 0;
            $parts[] = $rate + ['amount_final' => $amount, 'vary' => count(array_unique($maxes)) > 1];
        }

        $pctParts = array_filter($parts, fn ($p) => !$p['fixed']);
        $isFixed = $parts && !$pctParts;
        $pct = round(array_sum(array_column($pctParts, 'pct')), 2);
        $amount = round(array_sum(array_column($parts, 'amount_final')), 2);
        $allCapped = $pctParts && !array_filter($pctParts, fn ($p) => $p['cap'] <= 0);
        $cap = $allCapped ? round(array_sum(array_column($pctParts, 'cap')), 2) : 0;
        $vary = (bool) array_filter($parts, fn ($p) => $p['vary']);

        $text = null;
        if ($parts) {
            if ($isFixed) {
                $text = ($vary ? 'Up to ' : '') . '₹' . self::fmt($amount) . ' off';
            } elseif ($amount <= 0) {
                $text = self::fmt($pct) . '% off';
            } elseif ($cap > 0) {
                $text = 'Up to ₹' . self::fmt($amount + $cap) . ' off';
            } else {
                $text = self::fmt($pct) . '% + ₹' . self::fmt($amount) . ' off';
            }
        }

        // ⚠️ guessed from getListDiscountSummary: rewardtype 0 = %, 1 = fixed; max_reward_value = cap
        $cashbackText = null;
        if ((float) $r->rewardvalue > 0) {
            $cv = (float) $r->rewardvalue;
            $cmax = (float) $r->max_reward_value;
            $cashbackText = (int) $r->rewardtype === 1
                ? '₹' . self::fmt($cmax > 0 ? min($cv, $cmax) : $cv) . ' cashback'
                : self::fmt($cv) . '% cashback';
        }

        if ($text === null && $cashbackText === null) {
            return null;
        }

        // internal ranking only (never JSON-encode: uncapped % = INF)
        $potential = $isFixed ? $amount : ($cap > 0 ? $amount + $cap : ($pctParts ? INF : 0));

        return [
            'discountText' => $text,
            'cashbackText' => $cashbackText,
            'label'        => implode(' + ', array_filter([$text, $cashbackText])),
            'potential'    => $potential,
            'pct'          => $pct,
        ];
    }
}