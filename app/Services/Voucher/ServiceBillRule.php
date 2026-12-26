<?php

namespace App\Services\Voucher;

use App\Exceptions\VoucherException;
use App\Models\CustomerVoucher;
use App\Models\StorePayment;

final class ServiceBillRule
{
    public static function check(CustomerVoucher $voucher, int $customer, int $store, ?string $ref,
        ?float $amount = null, bool $consume = false): ?StorePayment
    {
        // Use the purchase terms, including an explicitly unrestricted purchase.
        $service = $voucher->requiredServiceId();
        if (! $service && !$ref) {
            return null;
        }

        if (! $ref || (int) $voucher->customer_id !== $customer) {
            throw new VoucherException('Scan a matching service bill from the store to use this voucher.');
        }

        $query = StorePayment::where('AgencyID', $voucher->AgencyID)
            ->where('reference', $ref)->where('store_id', $store)
            ->where('customer_id', $customer)
            ->where('status', 'initiated');
        $bill = ($consume ? $query->lockForUpdate() : $query)->first();

        if (!$service && !$bill?->category_lines) {
            return null;
        }
        if (! $bill || ! $bill->expires_at || $bill->expires_at->isPast()) {
            throw new VoucherException('A valid bill for this store and service is required.');
        }

        $total = (float) $bill->amount;
        if (floor($total) !== $total || ($amount !== null && $amount !== $total)) {
            throw new VoucherException('The amount does not match the service bill.');
        }
        if ($bill->category_lines) {
            self::allocation($voucher, $bill->category_lines);
        } elseif ((int) $bill->service_id !== $service) {
            throw new VoucherException('A matching service bill is required.');
        }
        return $bill;
    }

    // Keep the original amounts for settlement. Allocate whole paise in bill order.
    public static function allocation(CustomerVoucher $voucher, array $lines): array
    {
        if ((int) $voucher->voucher?->redemption_type === 2) {
            throw new VoucherException('This voucher is available offline only.');
        }
        $service = $voucher->requiredServiceId();
        $weights = array_map(fn ($line) => !$service || (int) $line['service_id'] === $service
            ? (int) $line['amount_paise'] : 0, array_values($lines));
        $eligible = array_sum($weights);
        $value = (int) bcmul((string) $voucher->faceValue(), '100', 0);
        $minimum = bcmul((string) ($voucher->voucher?->min_purchase_value ?? 0), '100', 0);
        if (!$eligible || $value <= 0 || $eligible < $value || $eligible < $minimum) {
            throw new VoucherException('Matching purchases must cover the voucher value and minimum purchase.');
        }
        $shares = [];
        $subtotal = $allocated = 0;
        foreach ($weights as $weight) {
            $subtotal += $weight;
            $target = (int) bcdiv(bcmul((string) $subtotal, (string) $value, 0), (string) $eligible, 0);
            $shares[] = $target - $allocated;
            $allocated = $target;
        }
        return ['id' => (int) $voucher->id, 'shares' => $shares];
    }
}
