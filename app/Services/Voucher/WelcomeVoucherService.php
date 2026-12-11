<?php

namespace App\Services\Voucher;

use App\Models\CustomerVoucher;
use App\Models\User;
use App\Models\Vouchers;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Welcome vouchers: free, universal (any store), issued on every membership purchase / renewal / upgrade
 * and valid until that membership ends.
 */
class WelcomeVoucherService
{
    /**
     * @param  string  $ref  membership payment reference; the same reference never issues twice
     * @return int number of vouchers issued
     */
    public function issue(User $user, int $agencyId, int $programId, string $ref, $membershipEnds): int
    {
        return DB::transaction(function () use ($user, $agencyId, $programId, $ref, $membershipEnds) {
            // unused welcome vouchers of the previous membership do not stack
            CustomerVoucher::where('customer_id', $user->id)
                ->where('AgencyID', $agencyId)
                ->whereNotNull('funded_by') // welcome vouchers only; purchased ones are never touched
                ->where('status', 'active')
                ->where('issue_ref', '!=', $ref)
                ->update(['status' => 'cancelled']);

            // the voucher's own valid_from / valid_to is the window in which it is given out
            $vouchers = Vouchers::where('AgencyID', $agencyId)
                ->where('is_welcome', 1)
                ->where('is_active', 1)
                ->where('approval_status', 1)
                ->where(fn ($q) => $q->whereNull('valid_from')->orWhereDate('valid_from', '<=', today()))
                ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', today()))
                ->whereExists(fn ($q) => $q->select(DB::raw(1))
                    ->from('voucher_memberships')
                    ->whereColumn('voucher_memberships.voucher_id', 'vouchers.id')
                    ->where('voucher_memberships.program_id', $programId))
                ->get();

            $issued = 0;
            foreach ($vouchers as $voucher) {
                $row = CustomerVoucher::firstOrCreate(
                    ['customer_id' => $user->id, 'voucher_id' => $voucher->id, 'issue_ref' => $ref],
                    [
                        'voucher_code' => $this->code(),
                        'AgencyID' => $agencyId,
                        'face_value' => $voucher->voucher_price,
                        'funded_by' => (int) $voucher->discount_source, // 0 = GoerOne, 1 = store
                        'valid_from' => today()->toDateString(),
                        'valid_to' => Carbon::parse($membershipEnds)->toDateString(),
                        'status' => 'active',
                    ]
                );
                $issued += $row->wasRecentlyCreated ? 1 : 0;
            }

            return $issued;
        });
    }

    private function code(): string
    {
        do {
            $code = 'GW'.strtoupper(Str::random(10));
        } while (CustomerVoucher::where('voucher_code', $code)->exists());

        return $code;
    }
}
