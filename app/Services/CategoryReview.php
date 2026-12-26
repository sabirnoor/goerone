<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CategoryReview
{
    // Called inside the existing approval transaction with the sale and pending ledger locked.
    public static function prepare($sale, $ledger, $request, $storeId, bool $reject): array
    {
        $scope = ['agency_id' => $ledger->AgencyID, 'redemption_id' => $sale->redemption_id];
        $rows = DB::table('redemption_categories')->where($scope)->lockForUpdate()->get()->keyBy('service_id');
        if ($rows->isEmpty()) {
            return [];
        }
        $fail = static function ($message) {
            throw ValidationException::withMessages(['category_review' => $message]);
        };
        $raw = DB::table('store_swipe_checkouts')->where($scope)->where('store_id', $sale->id)
            ->where('customer_id', $ledger->payee_id)->where('reference', $sale->sale_ref)->value('category_quote');
        $quote = json_decode($raw ?? 'null', true, 512, JSON_THROW_ON_ERROR);
        if (!$quote || $rows->count() !== count($quote['lines']) || $rows->sum('cashback_paise') !== (int) bcmul((string) $ledger->points, '100')) {
            $fail('Category records need reconciliation.');
        }
        $changes = $request->input('category_review', []);
        if (!$reject && count($changes) !== $rows->count()) {
            $fail('Review every category before approval.');
        }
        $lines = $decisions = [];
        foreach ($quote['lines'] as $original) {
            $key = $original['service_id'];
            $row = $rows->get($key);
            $change = $changes[$key] ?? null;
            if (!$row || $row->review !== null || (!$reject && !$change)) {
                $fail('Missing or already processed category.');
            }
            foreach (['reward_id', 'amount_paise', 'cashback_paise', 'commission_paise'] as $field) {
                if (!isset($original[$field], $row->$field) || (int) $original[$field] !== (int) $row->$field) {
                    $fail('The original checkout and sale details disagree. Reconcile the sale before approval.');
                }
            }
            $lines[] = $reject ? $original : ['service_id' => (int) $change['service_id'], 'amount_paise' => (int) $original['amount_paise']];
        }
        $storeBill = !empty($quote['store_bill']);
        if ($storeBill) {
            $allowed = array_merge([0], array_column($quote['offers'], 'service_id'), array_column($quote['lines'], 'service_id'));
            if (array_diff(array_column($lines, 'service_id'), $allowed)) {
                $fail('Select a category from the original bill or eligible offers.');
            }
        }
        $verified = CategoryCashback::calculate($lines, $quote['offers'], (int) bcmul((string) $sale->order_amount, '100'), false, $storeBill, $quote['voucher']['shares'] ?? []);
        $points = 0;
        foreach ($quote['lines'] as $i => $original) {
            $key = $original['service_id'];
            $decision = $verified[$i];
            // Review changes pending cashback only. Keep the purchase commission on its original line.
            $posted = (int) $original['commission_paise'];
            if ($decision['commission_paise'] !== $posted) {
                if ($decision['service_id'] === $key) {
                    $fail('The original offer commission does not match the sale.');
                }
                $decision['corrected_offer_commission_paise'] = $decision['commission_paise'];
                $decision['commission_paise'] = $posted;
            }
            $decision['reward_id'] = $decision['reward_id'] ?: $quote['default'];
            $changed = $decision['service_id'] !== $key;
            $decision['status'] = $reject ? 'rejected' : ($changed ? 'corrected' : 'approved');
            if ($reject) {
                $decision['cashback_paise'] = 0;
            }
            if ($changed || $reject) {
                $decision['reason'] = trim((string) $request->remarks);
                if ($decision['reason'] === '') {
                    $fail('A correction or rejection requires a reason.');
                }
            }
            $points += $decision['cashback_paise'];
            $decisions[$key] = $decision;
        }
        if (!$reject && !$points) {
            $fail('Reject the claim if no cashback is payable.');
        }
        return compact('scope', 'decisions', 'points');
    }

    public static function record(array $review, int $actor, ?int $storeId): void
    {
        foreach ($review['decisions'] as $key => $decision) {
            $updated = DB::table('redemption_categories')->where($review['scope'])->where('service_id', $key)
                ->whereNull('review')->update(['review' => json_encode($decision, JSON_THROW_ON_ERROR),
                    'reviewed_at' => now(), 'reviewed_by' => $actor, 'reviewer_store' => $storeId]);
            abort_unless($updated === 1, 409);
        }
    }
}
