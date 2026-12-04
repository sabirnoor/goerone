<?php

namespace App\Console\Commands;

use App\Models\RewardScratchCard;
use App\Services\NotifyMasterBellIcon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * php artisan scratch-cards:expire
 *
 * 1) Expires pending cards whose expires_at has passed (never credits them) and tells the customer.
 * 2) Sends one "expiring soon" reminder for pending cards inside the reminder window.
 *
 * The scratch endpoint checks expiry on its own, so a card can't be scratched between runs.
 */
class ExpireScratchCards extends Command
{
    protected $signature = 'scratch-cards:expire';
    protected $description = 'Expire unscratched scratch cards past their expiry and send expiry reminders';

    public function handle(NotifyMasterBellIcon $notifier): int
    {
        $expired = 0;
        $reminded = 0;

        // 1) expire
        RewardScratchCard::dueForExpiry()->orderBy('id')->chunkById(200, function ($cards) use (&$expired, $notifier) {
            foreach ($cards as $c) {
                DB::transaction(function () use ($c, &$expired, $notifier) {
                    $card = RewardScratchCard::where('id', $c->id)->lockForUpdate()->first();

                    // re-check under the lock: the customer may have scratched it a moment ago
                    if (!$card || $card->status !== RewardScratchCard::STATUS_PENDING || $card->expires_at->gt(now())) {
                        return;
                    }

                    $card->update(['status' => RewardScratchCard::STATUS_EXPIRED]);
                    $expired++;

                    DB::afterCommit(function () use ($card, $notifier) {
                        $notifier->send('scratch_card_expired', 'customer', (int) $card->customer_id, (int) $card->AgencyID, [
                            'ref'           => $card->ReferenceNo,
                            'card_id'       => $card->id,
                            'redemption_id' => $card->redemption_id,
                        ], 'scratch_card_expired:' . $card->id);
                    });
                });
            }
        });

        // 2) reminders
        $days = (int) config('scratch_card.reminder_days', 2);
        if ($days > 0) {
            RewardScratchCard::pending()
                ->whereNull('reminder_sent_at')
                ->where('expires_at', '>', now())
                ->where('expires_at', '<=', now()->addDays($days))
                ->orderBy('id')
                ->chunkById(200, function ($cards) use (&$reminded, $notifier) {
                    foreach ($cards as $card) {
                        $notifier->send('scratch_card_expiring', 'customer', (int) $card->customer_id, (int) $card->AgencyID, [
                            'ref'           => $card->ReferenceNo,
                            'card_id'       => $card->id,
                            'redemption_id' => $card->redemption_id,
                            'expires_on'    => $card->expires_at->format('d M Y'),
                        ], 'scratch_card_expiring:' . $card->id);

                        $card->update(['reminder_sent_at' => now()]);
                        $reminded++;
                    }
                });
        }

        $this->info("Expired: {$expired}, reminded: {$reminded}");
        return self::SUCCESS;
    }
}
