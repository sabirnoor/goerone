<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SettlementCategoryBreakdown
{
    // Enrich only already-authorized response rows, after settlement calculations.
    public static function attach(Collection $items, ?int $agency, ?int $store): void
    {
        $redemptions = $items->filter(fn ($item) => ($item->item_type ?? 'redemption') === 'redemption')
            ->keyBy(fn ($item) => $item->source_id ?? $item->redemption_id);
        if (!$agency || $redemptions->isEmpty() || !Schema::hasTable('redemption_categories')) {
            return;
        }

        $lines = DB::table('redemption_categories as c')
            ->join('redemption as r', function ($join) {
                $join->on('r.redemption_id', '=', 'c.redemption_id')->on('r.AgencyID', '=', 'c.agency_id');
            })
            ->where('c.agency_id', $agency)
            ->when($store !== null, fn ($query) => $query->where('r.stores_id', $store))
            ->whereIn('c.redemption_id', $redemptions->keys())
            ->orderBy('c.service_id')
            ->get(['c.redemption_id', 'r.stores_id', 'c.service_id', 'c.amount_paise', 'c.cashback_paise', 'c.review']);
        if ($lines->isEmpty()) {
            return;
        }

        $ids = [];
        foreach ($lines as $line) {
            $line->review = json_decode($line->review ?? 'null', true);
            $ids[] = $line->service_id;
            $ids[] = $line->review['service_id'] ?? 0;
        }
        $names = DB::table('service_masters')->where('AgencyID', $agency)
            ->whereIn('id', array_unique($ids))->pluck('service_name', 'id');
        $name = fn ($id) => $id ? ($names[$id] ?? 'Unavailable category') : 'Other purchases';

        foreach ($lines->groupBy('redemption_id') as $id => $group) {
            $item = $redemptions[$id];
            if ((int) ($store ?? $item->stores_id) !== (int) $group->first()->stores_id) {
                continue;
            }
            $item->category_breakdown = $group->map(function ($line) use ($name) {
                $review = $line->review;
                return [
                    'category' => $name($line->service_id),
                    'corrected_category' => isset($review['service_id']) && (int) $review['service_id'] !== (int) $line->service_id
                        ? $name($review['service_id']) : null,
                    'amount_paise' => (int) $line->amount_paise,
                    'cashback_paise' => (int) ($review['cashback_paise'] ?? $line->cashback_paise),
                    'status' => $review['status'] ?? 'pending',
                ];
            })->all();
        }
    }
}
