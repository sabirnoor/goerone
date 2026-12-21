<?php

namespace App\Console\Commands;

use App\Services\StoreSwipeService;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PruneSwipeCheckouts extends Command
{
    protected $signature = 'swipes:prune {--dry-run : Count eligible checkouts without deleting them}';

    protected $description = 'Remove unpaid swipe reservations expired for at least seven days';

    public function handle(StoreSwipeService $swipes): int
    {
        $cutoff = now()->subDays(7);
        $dryRun = $this->option('dry-run');
        $count = 0;

        $this->eligible($cutoff)->select('id', 'store_id', 'customer_id')
            ->chunkById(200, function ($rows) use ($cutoff, $swipes, $dryRun, &$count) {
                if ($dryRun) {
                    $count += $rows->count();

                    return;
                }
                foreach ($rows->groupBy(fn ($row) => $row->store_id.':'.$row->customer_id) as $group) {
                    $first = $group->first();
                    // Recheck expiry, redemption and payment evidence inside the DELETE.
                    $count += $swipes->withCheckoutLock(
                        $first->store_id, $first->customer_id,
                        fn () => $this->eligible($cutoff)->whereIn('id', $group->pluck('id'))->delete(),
                        skipBusy: true
                    );
                }
            });

        $this->info(sprintf('%s | Swipe checkouts %s: %d', now()->toDateTimeString(), $dryRun ? 'eligible' : 'deleted', $count));

        return self::SUCCESS;
    }

    private function eligible(Carbon $cutoff): Builder
    {
        // Legacy reference columns mix utf8mb4_general_ci and utf8mb4_unicode_ci.
        // Give the outer reference an explicit collation for every evidence check.
        $checkoutRef = DB::raw(match (DB::connection()->getDriverName()) {
            'mysql', 'mariadb' => 'CONVERT(store_swipe_checkouts.reference USING utf8mb4) COLLATE utf8mb4_unicode_ci',
            'sqlite' => 'store_swipe_checkouts.reference COLLATE NOCASE',
            default => 'store_swipe_checkouts.reference',
        });

        $query = DB::table('store_swipe_checkouts')->useWritePdo()
            ->whereNull('redemption_id')->whereNull('reward_applied')
            ->where('expires_at', '<=', $cutoff)
            ->where('updated_at', '<=', $cutoff)
            ->whereNotNull('created_at');

        // Preserve partial writes too, including redemptions committed by the stored procedure.
        foreach ([
            'redemption' => 'referneceNo',
            'wallet' => 'RefrenceNo',
            'reward_wallet' => 'ReferenceNo',
            'reward_wallet_temp' => 'ReferenceNo',
            'store_payment_transactions' => 'txn_ref',
            'customer_vouchers' => 'used_ref',
        ] as $table => $reference) {
            $query->whereNotExists(fn ($q) => $q->from($table.' as evidence')
                ->whereColumn('evidence.AgencyID', 'store_swipe_checkouts.agency_id')
                ->whereColumn('evidence.'.$reference, '=', $checkoutRef));
        }

        return $query->whereNotExists(fn ($q) => $q->from('store_payments as bill')
            ->whereColumn('bill.AgencyID', 'store_swipe_checkouts.agency_id')
            ->whereColumn('bill.reference', '=', $checkoutRef)
            ->where(fn ($b) => $b->whereNull('bill.status')->orWhereNotIn('bill.status', ['failed', 'expired'])
                ->orWhereNotNull('bill.paid_at')->orWhereNotNull('bill.gateway_txn_id')))
            // The gateway txnid can differ from the bill ref. Keep ambiguous payments
            // for this customer rather than discarding a potentially paid checkout.
            ->whereNotExists(fn ($q) => $q->from('payment_transactions as txn')
                ->whereColumn('txn.agency_id', 'store_swipe_checkouts.agency_id')
                ->where(fn ($t) => $t->whereNull('txn.status')->orWhereNotIn('txn.status', ['failed', 'failure', 'cancelled']))
                ->where(fn ($t) => $t->whereColumn('txn.txnid', '=', $checkoutRef)
                    ->orWhere(fn ($c) => $c->whereColumn('txn.customer_id', 'store_swipe_checkouts.customer_id')
                        ->where(fn ($time) => $time->whereNull('txn.created_at')
                            ->orWhereColumn('txn.created_at', '>=', 'store_swipe_checkouts.created_at')))));
    }
}
