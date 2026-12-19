<?php

namespace App\Services;

use App\Models\incorporation_details;
use App\Models\LoyaltyProgram;
use App\Models\RewardWallet;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReferralService
{
    public static function adminAgency($actor): int
    {
        abort_unless($actor instanceof User && (int) $actor->UserType === 1
            && (int) $actor->active === 1 && $actor->currentAccessToken()?->name === 'agency-admin',
            403, 'Please sign in with an agency administrator account.');

        return (int) $actor->id;
    }

    public static function paise(string $amount): int
    {
        abort_unless(preg_match('/^([0-9]{1,12})(?:[.]([0-9]{1,2})0*)?$/D', $amount, $parts), 422, 'Invalid amount.');

        return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    public static function ensureCode(int $agency, int $owner): void
    {
        DB::transaction(function () use ($agency, $owner) {
            $q = DB::table('incorporation_details')->where('AgencyID', $agency)->where('UserSysId', $owner);
            $profile = (clone $q)->lockForUpdate()->first();
            if ($profile && blank($profile->referral_code)) {
                $q->update(['referral_code' => self::personal($agency, $owner)]);
            }
        });
    }

    public static function personal(int $agency, int $owner): string
    {
        $registry = DB::connection()->getSchemaBuilder()->hasTable('referral_codes');
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = Str::upper(Str::random(8));
            // Before rollout the migration will backfill these legacy personal codes.
            if (! $registry) {
                if (! DB::table('incorporation_details')->whereRaw('UPPER(TRIM(referral_code)) = ?', [$code])->exists()) {
                    return $code;
                }
                continue;
            }
            if (DB::table('referral_codes')->insertOrIgnore(compact('agency', 'owner', 'code'))) {
                return $code;
            }
        }
        throw new \RuntimeException('Unable to allocate referral code.');
    }

    public static function resolve(int $agency, string $input, string $mobile, bool $lock = false): array
    {
        $code = strtoupper(trim($input));
        if (! preg_match('/^[A-Z0-9]{1,32}$/D', $code)) {
            return [null, null];
        }
        $registry = DB::connection()->getSchemaBuilder()->hasTable('referral_codes');
        $personal = DB::table('incorporation_details')->where(incorporation_details::goerOneReferralScope($agency))
            ->when($registry, fn ($query) => $query->where('UserSysId', DB::table('referral_codes')->where(['agency' => $agency, 'code' => $code])->select('owner')))
            ->whereRaw('UPPER(TRIM(referral_code)) = ?', [$code])->value('UserSysId');
        if ($personal) {
            return [$personal, null];
        }

        if (! $registry || ! DB::connection()->getSchemaBuilder()->hasTable('referral_campaigns') || ! DB::connection()->getSchemaBuilder()->hasTable('referral_events')) {
            return [null, null];
        }

        $day = now('Asia/Kolkata')->toDateString();
        $campaign = DB::table('referral_campaigns')->where(compact('agency', 'code'))->where('active', 1)
            ->where('starts', '<=', $day)->where(fn ($q) => $q->whereNull('ends')->orWhere('ends', '>=', $day))
            ->where(fn ($q) => $q->whereNull('max_rewards')->orWhereColumn('rewarded', '<', 'max_rewards'))
            ->when($lock, fn ($q) => $q->lockForUpdate())->first();
        if ($campaign) {
            $owner = $campaign->influencer_id
                ? DB::table('referral_influencers')->where('agency', $agency)->find($campaign->influencer_id)
                : DB::table('users')->where('AgencyID', $agency)->where('GoerOne', 1)->find($campaign->inviter);
            if ($owner && substr($mobile, -10) !== substr((string) $owner->mobile, -10)) {
                return [null, $campaign];
            }
        }
        // An unavailable code has the same attribution as an omitted code.
        return [null, null];
    }

    public static function register(int $agency, int $buyer, ?object $campaign): void
    {
        if (! $campaign) {
            return;
        }
        DB::table('referral_events')->insert(compact('agency', 'buyer') + [
            'campaign_id' => $campaign->id, 'inviter' => $campaign->inviter,
            'inviter_points' => $campaign->inviter_points, 'friend_points' => $campaign->friend_points,
            'commission_paise' => $campaign->commission_paise, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function activate(int $agency, int $buyer, LoyaltyProgram $plan): void
    {
        $profiles = DB::table('incorporation_details')->where(incorporation_details::goerOneReferralScope($agency));
        $profile = (clone $profiles)->where('UserSysId', $buyer)->lockForUpdate()->first();
        if (! $profile || DB::table('user_card')->where('AgencyID', $agency)->where('user_id', $buyer)
            ->lockForUpdate()->first()) {
            return;
        }

        $query = DB::table('referral_events')->where(compact('agency', 'buyer'));
        $event = (clone $query)->lockForUpdate()->first();
        $program = (int) $plan->program_id;
        $values = compact('program') + ['state' => 'transaction', 'activated_at' => now()->format('Y-m-d H:i:s.u'), 'updated_at' => now()];
        if ($event) {
            if ($event->state !== 'membership') {
                return;
            }
            $campaign = DB::table('referral_campaigns')->where('agency', $agency)->find($event->campaign_id);
            $allowed = json_decode($campaign->programs ?? '[]', true);
            if (! $campaign || ($allowed && ! in_array($program, $allowed, true))) {
                $values['state'] = 'ineligible';
            }
            $query->update($values);

            return;
        }
        $inviter = (int) $profile->referral_user_id;
        $coins = (int) $plan->referral_coin;
        if (! $inviter || $inviter === $buyer || $coins <= 0 || ! $profiles->where('UserSysId', $inviter)->exists()) {
            return;
        }
        DB::table('referral_events')->insert(compact('agency', 'buyer', 'inviter') + $values + [
            'inviter_points' => $coins, 'friend_points' => (int) $plan->referral_earn_type === 2 ? $coins : 0,
            'max_rewards' => $plan->max_referral_account ?: null, 'created_at' => now(),
        ]);
    }

    // Only pass debit IDs returned by this checkout. A QR reference must pass the separate bill checks.
    public static function directStorePaid(object $sale, string $ref, ?int $walletId, ?int $coinId): bool
    {
        if ((!$walletId && !$coinId) || trim($ref) === '' || $sale->referneceNo !== $ref
            || $sale->status !== 'completed' || DB::table('store_payments')->where('reference', $ref)->exists()) {
            return false;
        }

        $due = self::paise((string) $sale->order_amount) - self::paise((string) ($sale->discountCust ?? 0));
        $scope = ['AgencyID' => $sale->AgencyID, 'customer_id' => $sale->user_id, 'PlanType' => 10];
        $paid = 0;
        if ($walletId) {
            $amount = DB::table('wallet')->where($scope)->where([
                'id' => $walletId, 'RefrenceNo' => $ref, 'PType' => 'DR', 'approved' => 1,
            ])->value('amount');
            if ($amount === null) {
                return false;
            }
            $paid += self::paise((string) $amount);
        }
        if ($coinId) {
            $points = DB::table('reward_wallet')->where($scope)->where([
                'id' => $coinId, 'ReferenceNo' => $ref, 'payer_id' => $sale->user_id,
                'payee_id' => $sale->AgencyID, 'type' => RewardWallet::TYPE_DEBIT,
                'status' => RewardWallet::STATUS_SUCCESS,
            ])->value('points');
            if ($points === null) {
                return false;
            }
            $paid += self::paise((string) $points);
        }

        return $due > 0 && $paid === $due;
    }

    public function qualify(int $agency, int $buyer, int $operator, string $kind, string $reference, string $amount): void
    {
        if (! in_array($kind, ['voucher_purchase', 'voucher_redemption', 'store_bill'], true)
            || trim($reference) === '' || self::paise($amount) === 0) {
            return;
        }
        $time = now()->format('Y-m-d H:i:s.u');
        DB::transaction(function () use ($agency, $buyer, $operator, $kind, $reference, $amount, $time) {
            $query = DB::table('referral_events')->where(compact('agency', 'buyer'))->where('state', 'transaction')
                ->where('activated_at', '<=', $time);
            $event = (clone $query)->lockForUpdate()->first();
            if (! $event) {
                return;
            }
            $inviter = (int) $event->inviter;
            $ids = array_filter([$buyer, $inviter]);
            if ($buyer === $inviter || DB::table('users')->where('AgencyID', $agency)->where('GoerOne', 1)
                ->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->count() !== count($ids)) {
                return;
            }

            $prefix = "REF-{$event->program}-";
            if ($event->campaign_id) {
                $campaign = DB::table('referral_campaigns')->where('agency', $agency)->where('id', $event->campaign_id);
                $c = (clone $campaign)->lockForUpdate()->firstOrFail();
                $full = $c->max_rewards && $c->rewarded >= $c->max_rewards;
                if (! $full) {
                    $campaign->increment('rewarded');
                }
            } else {
                $credits = DB::table('reward_wallet')->where('AgencyID', $agency)->where('PlanType', 11)
                    ->where('status', RewardWallet::STATUS_SUCCESS)->where('payee_id', $inviter);
                if ((clone $credits)->where('ReferenceNo', $prefix.$buyer)->lockForUpdate()->first()) {
                    return;
                }
                $full = $event->max_rewards && $credits->where('ReferenceNo', 'like', $prefix.'%')
                    ->lockForUpdate()->offset($event->max_rewards - 1)->first();
            }
            if (! $full) {
                foreach ([[$inviter, $event->inviter_points, 'REF'], [$buyer, $event->friend_points, 'FRI']] as [$recipient,$points,$role]) {
                    if (! $recipient || ! $points) {
                        continue;
                    }
                    app(RewardService::class)->addPoints([
                        'ReferenceNo' => $event->campaign_id ? "CAM-{$event->id}-$role" : "$role-{$event->program}-$buyer",
                        'AgencyID' => $agency, 'UserSysId' => $operator, 'payer_id' => $agency, 'payee_id' => $recipient,
                        'points' => $points, 'RewardMode' => 'Earn', 'PlanType' => 11, 'description' => 'Referral Earning',
                    ]);
                }
            }
            $query->update(compact('operator', 'kind', 'reference', 'amount') + [
                'state' => $full ? 'limit' : 'rewarded', 'qualified_at' => $time, 'updated_at' => now(),
            ]);
        });
    }
}
