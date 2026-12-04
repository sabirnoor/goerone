<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\RewardScratchCard;
use App\Models\RewardWalletTemp;
use App\Services\NotifyMasterBellIcon;
use App\Services\RewardService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Customer-side scratch card APIs. Customers only: admin / staff / store tokens get 403.
 * Response shape follows the rest of the API: HTTP 200 with { status:{success,httpStatus}, message, data }.
 * `code` is added on failures so the app can react (expired, not_found, ...).
 */
class ScratchCardController extends Controller
{
    private $rewardService;

    public function __construct(RewardService $rewardService)
    {
        $this->rewardService = $rewardService;
    }

    /* ---------------------------------------------------------------- helpers */

    private function reply(bool $ok, int $http, string $message, $data = null, array $extra = [])
    {
        return response()->json(array_merge([
            'status'  => ['success' => $ok, 'httpStatus' => $http],
            'message' => $message,
            'data'    => $data,
        ], $extra));
    }

    private function customerOrNull(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return null;
        }
        [$type] = NotifyMasterBellIcon::recipientFor($user);
        return $type === NotifyMasterBellIcon::CUSTOMER ? $user : null;
    }

    private function availableCount(int $customerId): int
    {
        return RewardScratchCard::where('customer_id', $customerId)
            ->where('status', RewardScratchCard::STATUS_PENDING)
            ->where('expires_at', '>', now())
            ->count();
    }

    private function cardQuery(int $customerId)
    {
        return RewardScratchCard::select('reward_scratch_cards.*', 'stores.store_name')
            ->leftJoin('redemption', 'redemption.redemption_id', '=', 'reward_scratch_cards.redemption_id')
            ->leftJoin('stores', 'stores.id', '=', 'redemption.stores_id')
            ->where('reward_scratch_cards.customer_id', $customerId);
    }

    private function present(RewardScratchCard $card): array
    {
        $row = $card->toCustomerArray();
        $row['store_name'] = $card->store_name ?? null;
        return $row;
    }

    /* ---------------------------------------------------------------- list */

    // POST /reward/scratch-cards   body: { status: pending|scratched|expired|all, per_page, page }
    public function index(Request $request)
    {
        $user = $this->customerOrNull($request);
        if (!$user) {
            return $this->reply(false, 403, 'Only customers can view scratch cards', null, ['code' => 'forbidden']);
        }

        try {
            $status  = $request->input('status', 'pending');
            $perPage = max(1, min(50, (int) $request->input('per_page', 12)));

            $query = $this->cardQuery($user->id);

            if ($status === 'pending') {
                $query->where('reward_scratch_cards.status', RewardScratchCard::STATUS_PENDING)
                    ->where('reward_scratch_cards.expires_at', '>', now())
                    ->orderBy('reward_scratch_cards.expires_at');
            } elseif ($status === 'scratched') {
                $query->where('reward_scratch_cards.status', RewardScratchCard::STATUS_SCRATCHED)
                    ->orderByDesc('reward_scratch_cards.scratched_at');
            } elseif ($status === 'expired') {
                $query->where(function ($w) {
                    $w->where('reward_scratch_cards.status', RewardScratchCard::STATUS_EXPIRED)
                        ->orWhere(function ($p) {
                            $p->where('reward_scratch_cards.status', RewardScratchCard::STATUS_PENDING)
                                ->where('reward_scratch_cards.expires_at', '<=', now());
                        });
                })->orderByDesc('reward_scratch_cards.expires_at');
            } else {
                $query->where('reward_scratch_cards.status', '!=', RewardScratchCard::STATUS_CANCELLED)
                    ->orderByDesc('reward_scratch_cards.id');
            }

            $paginator = $query->paginate($perPage);
            $paginator->through(fn ($card) => $this->present($card));

            return $this->reply(true, 200, 'Success', $paginator, [
                'available_count' => $this->availableCount($user->id),
            ]);
        } catch (\Throwable $th) {
            Log::error('ScratchCard index: ' . $th->getMessage());
            return $this->reply(false, 500, 'Unable to load scratch cards');
        }
    }

    /* ---------------------------------------------------------------- count (header badge) */

    // POST /reward/scratch-cards/count
    public function count(Request $request)
    {
        $user = $this->customerOrNull($request);
        if (!$user) {
            return $this->reply(true, 200, 'Success', ['available_count' => 0], ['available_count' => 0]);
        }

        $count = $this->availableCount($user->id);
        return $this->reply(true, 200, 'Success', ['available_count' => $count], ['available_count' => $count]);
    }

    /* ---------------------------------------------------------------- details */

    // POST /reward/scratch-cards/{id}
    public function show(Request $request, $id)
    {
        $user = $this->customerOrNull($request);
        if (!$user) {
            return $this->reply(false, 403, 'Only customers can view scratch cards', null, ['code' => 'forbidden']);
        }

        $card = $this->cardQuery($user->id)->where('reward_scratch_cards.id', $id)->first();
        if (!$card) {
            // same answer whether it doesn't exist or belongs to someone else
            return $this->reply(false, 404, 'Scratch card not found', null, ['code' => 'not_found']);
        }

        return $this->reply(true, 200, 'Success', $this->present($card));
    }

    /* ---------------------------------------------------------------- scratch */

    // POST /reward/scratch-cards/{id}/scratch
    public function scratch(Request $request, $id)
    {
        $user = $this->customerOrNull($request);
        if (!$user) {
            return $this->reply(false, 403, 'Only customers can scratch cards', null, ['code' => 'forbidden']);
        }

        try {
            return DB::transaction(function () use ($request, $id, $user) {
                // Row lock: a second request for the same card waits here, then sees the first one's result.
                $card = RewardScratchCard::where('id', $id)
                    ->where('customer_id', $user->id)
                    ->lockForUpdate()
                    ->first();

                if (!$card) {
                    return $this->reply(false, 404, 'Scratch card not found', null, ['code' => 'not_found']);
                }

                // Retry after a dropped connection: the credit already happened once - show the same
                // result again and do NOT credit again.
                if ($card->status === RewardScratchCard::STATUS_SCRATCHED) {
                    return $this->reply(true, 200, 'Already scratched', $this->present($card), [
                        'already_scratched' => true,
                        'available_count'   => $this->availableCount($user->id),
                    ]);
                }

                if ($card->status === RewardScratchCard::STATUS_CANCELLED) {
                    return $this->reply(false, 409, 'This scratch card is no longer available', null, ['code' => 'cancelled']);
                }

                // Checked here as well as by the scheduler, so a card can't be scratched between runs.
                if ($card->status === RewardScratchCard::STATUS_EXPIRED || $card->isExpired()) {
                    return $this->reply(false, 410, 'This scratch card has expired', null, ['code' => 'expired']);
                }

                $temp = RewardWalletTemp::where('id', $card->reward_wallet_temp_id)->lockForUpdate()->first();
                if (!$temp || $temp->status !== RewardWalletTemp::STATUS_SUCCESS) {
                    return $this->reply(false, 409, 'This cashback is not approved', null, ['code' => 'not_approved']);
                }

                // The amount is the one stored on the card at approval, never anything from the request.
                $wallet = $this->rewardService->addPoints([
                    'AgencyID'      => $temp->AgencyID,
                    'UserSysId'     => $temp->UserSysId,
                    'payer_id'      => $temp->payer_id,
                    'payee_id'      => $temp->payee_id,
                    'points'        => $card->getRawOriginal('amount'),
                    'RewardMode'    => 'Earn',
                    'PlanType'      => 10,
                    'redemption_id' => $temp->redemption_id,
                    'ReferenceNo'   => $temp->ReferenceNo,
                    'description'   => $temp->description,
                    'uploaded_bill' => $temp->uploaded_bill,
                ]);

                $now = now();
                $card->update([
                    'status'           => RewardScratchCard::STATUS_SCRATCHED,
                    'scratched_at'     => $now,
                    'credited_at'      => $now,
                    'reward_ledger_id' => $wallet->id, // unique key: one wallet credit per card
                ]);

                DB::afterCommit(function () use ($card, $temp) {
                    app(NotifyMasterBellIcon::class)->send(
                        'scratch_card_credited',
                        'customer',
                        (int) $temp->payee_id,
                        (int) $temp->AgencyID,
                        [
                            'ref'           => $temp->ReferenceNo,
                            'card_id'       => $card->id,
                            'redemption_id' => $temp->redemption_id,
                            'amount'        => (float) $card->getRawOriginal('amount'),
                        ],
                        'scratch_card_credited:' . $card->id
                    );
                });

                return $this->reply(true, 200, 'Cashback credited', $this->present($card->fresh()), [
                    'already_scratched' => false,
                    'available_count'   => $this->availableCount($user->id),
                ]);
            });
        } catch (\Throwable $th) {
            Log::error('ScratchCard scratch #' . $id . ': ' . $th->getMessage());
            return $this->reply(false, 500, 'Could not complete scratching. Please try again.', null, ['code' => 'server_error']);
        }
    }
}