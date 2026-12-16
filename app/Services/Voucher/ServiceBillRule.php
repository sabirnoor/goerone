<?php

namespace App\Services\Voucher;

use App\Exceptions\VoucherException;
use App\Models\CustomerVoucher;
use App\Models\StorePayment;

final class ServiceBillRule
{
    public static function check(CustomerVoucher $voucher, int $customer, int $store, ?string $ref,
        ?float $amount = null, bool $consume = false): void
    {
        // Use the purchase terms, including an explicitly unrestricted purchase.
        $service = $voucher->requiredServiceId();
        if (! $service) {
            return;
        }

        if (! $ref || (int) $voucher->customer_id !== $customer) {
            throw new VoucherException('Scan a matching service bill from the store to use this voucher.');
        }

        $query = StorePayment::where('AgencyID', $voucher->AgencyID)
            ->where('reference', $ref)->where('store_id', $store)
            ->where('service_id', $service)->where('customer_id', $customer)
            ->where('status', 'initiated');
        $bill = ($consume ? $query->lockForUpdate() : $query)->first();

        if (! $bill || ! $bill->expires_at || $bill->expires_at->isPast()) {
            throw new VoucherException('A valid bill for this store and service is required.');
        }

        $total = (float) $bill->amount;
        if (floor($total) !== $total || ($amount !== null && $amount !== $total)) {
            throw new VoucherException('The amount does not match the service bill.');
        }
    }
}
