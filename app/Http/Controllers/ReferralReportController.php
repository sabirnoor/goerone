<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\MemberReportSupport;
use App\Models\User;
use App\Models\RewardWallet;
use App\Services\RewardService;
use App\Services\ReferralActivity;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReferralReportController extends Controller
{
    use MemberReportSupport;

    protected function adminUserTypes(): array
    {
        return [1];
    }

    private function referrals(int $agency): Builder
    {
        // One row per referred customer, even after renewals and plan changes.
        $members = ReferralActivity::members($agency);

        return DB::table('incorporation_details as d')
            ->join('users as friend', 'friend.id', '=', 'd.UserSysId')
            ->join('users as inviter', 'inviter.id', '=', 'd.referral_user_id')
            ->leftJoinSub($members, 'member', 'member.user_id', '=', 'friend.id')
            ->where('d.AgencyID', $agency)->where('friend.AgencyID', $agency)
            ->where('inviter.AgencyID', $agency)->whereColumn('friend.id', '<>', 'inviter.id')
            ->where('inviter.GoerOne', 1)->where('friend.GoerOne', 1)
            ->whereIn('friend.UserType', [0, 2]);
    }

    private function totals(Builder $query): array
    {
        $counts = (clone $query)->selectRaw('COUNT(*) AS total, COUNT(member.user_id) AS purchased, COUNT(member.first_transaction_at) AS transacted')->first();
        $total = (int) $counts->total;
        $purchased = (int) $counts->purchased;

        return compact('total', 'purchased') + ['pending' => $total - $purchased,
            'transacted' => (int) $counts->transacted, 'awaiting_transaction' => $purchased - (int) $counts->transacted];
    }

    public function summary(Request $request)
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array((int) $user->UserType, [0, 2], true), 403);
        abort_unless((int) $user->GoerOne === 1, 403, 'GoerOne login required for referrals.');
        $agency = $this->agencyId($user);
        $query = $this->referrals($agency)->where('inviter.id', $user->id);

        $totals = $this->totals($query);
        if (!$request->boolean('include_friends')) {
            unset($totals['transacted'], $totals['awaiting_transaction']);
        }
        $profile = DB::table('incorporation_details')->where('AgencyID', $agency)
            ->where('UserSysId', $user->id);
        $code = $profile->value('referral_code');
        if (blank($code)) {
            // Older sessions may predate code assignment. Never replace an existing code.
            \App\Services\ReferralService::ensureCode($agency,$user->id);
            $code = $profile->value('referral_code');
        }
        $totals['referral_code'] = $code;
        if ($request->boolean('include_friends')) {
            $totals['campaigns'] = DB::table('referral_campaigns as c')
                ->leftJoinSub(ReferralActivity::campaigns($agency), 'stats', 'stats.campaign_id', '=', 'c.id')
                ->where('c.agency', $agency)->where('c.inviter', $user->id)->where('c.active', 1)
                ->where('c.starts', '<=', today('Asia/Kolkata')->toDateString())
                ->where(fn ($q) => $q->whereNull('c.ends')->orWhere('c.ends', '>=', today('Asia/Kolkata')->toDateString()))
                ->select('c.code', 'c.name', 'c.inviter_points', 'c.friend_points', 'c.rewarded', 'c.max_rewards')
                ->selectRaw('COALESCE(stats.members,0) AS members, COALESCE(stats.converted,0) AS transacted')
                ->orderByDesc('c.id')->limit(50)->get();
            $totals += $this->tracker($query, $agency, $user->id);
        }

        return $this->ok($totals);
    }

    private function tracker(Builder $query, int $agency, int $inviter): array
    {
        $plans = DB::table('loyalty_program')->get([
            'program_id', 'program_name', 'referral_coin', 'max_referral_account', 'is_active',
        ])->keyBy('program_id');
        $credits = DB::table('reward_wallet')->where('AgencyID', $agency)
            ->where('payee_id', $inviter)->where('PlanType', 11)
            ->where('type', RewardWallet::TYPE_CREDIT)->where('status', RewardWallet::STATUS_SUCCESS)
            ->where('ReferenceNo', 'like', 'REF-%')->orderBy('created_at')
            ->get(['ReferenceNo', 'points', 'created_at']);
        $released = $used = [];
        foreach ($credits as $credit) {
            // FRI credits belong to the buyer. Older random references cannot identify a friend.
            if (preg_match('/^REF-(\d+)-(\d+)$/', $credit->ReferenceNo, $match)) {
                [, $program, $buyer] = $match;
                $used[$program] = ($used[$program] ?? 0) + 1;
                $released[$buyer] ??= ['program' => $program, 'coins' => (float) $credit->points,
                    'credited_at' => $credit->created_at];
            }
        }

        $options = [];
        foreach ($plans as $id => $plan) {
            if ($plan->is_active && $plan->referral_coin > 0) {
                $options[] = [
                    'name' => $plan->program_name,
                    'coins' => (int) $plan->referral_coin,
                    'remaining' => $plan->max_referral_account > 0
                        ? max(0, $plan->max_referral_account - ($used[$id] ?? 0)) : null,
                ];
            }
        }

        $firstCards = DB::table('user_card as uc')
            ->leftJoin('loyalty_card as card', 'card.card_id', '=', 'uc.card_id')
            ->where('uc.AgencyID', $agency)
            ->whereIn('uc.user_id', (clone $query)->select('friend.id'))
            ->orderBy('uc.activation_date')->orderBy('uc.card_id')
            ->get(['uc.user_id', 'uc.activation_date', 'card.program_id'])
            ->unique('user_id')->keyBy('user_id');
        $events = DB::table('referral_events')->where('agency',$agency)->whereNull('campaign_id')->where('inviter',$inviter)->get()->keyBy('buyer');
        $friends = $query->orderByDesc('friend.created_at')->orderByDesc('friend.id')
            ->get(['member.purchased_at','member.first_transaction_at','friend.id', 'friend.name', 'friend.fname', 'friend.lname', 'friend.created_at'])
            ->map(function ($friend) use ($firstCards, $released, $plans, $events) {
                $event=$events->get($friend->id);
                $card = $firstCards->get($friend->id);
                $credit = $released[$friend->id] ?? null;
                $plan = $plans->get($credit['program'] ?? $card?->program_id);

                return [
                    'name' => $this->customerName($friend) ?: 'Friend',
                    'registered_at' => $friend->created_at,
                    'membership' => $plan?->program_name,
                    'purchased_at' => $friend->purchased_at,
                    'first_transaction_at' => $friend->first_transaction_at,
                    'status' => $credit ? 'released' : ($event?->state ?? ($card ? 'unlinked' : 'pending')),
                    'qualified_at'=>$event?->qualified_at, 'expected'=>$event?->inviter_points,
                    'coins' => $credit['coins'] ?? null,
                    'credited_at' => $credit['credited_at'] ?? null,
                ];
            });

        return compact('friends', 'options') + [
            'balance' => app(RewardService::class)->getCustomerNetBalance($inviter, $agency),
        ];
    }

    public function report(Request $request)
    {
        abort_unless($request->user() instanceof User, 403);
        if ($denied = $this->guard($request)) {
            return $denied;
        }
        \App\Services\ReferralService::adminAgency($request->user());
        $request->validate([
            'period' => 'required|in:all,yesterday,today,this_week,this_month,last_month,last_3_months,this_year,custom',
            'from' => 'exclude_unless:period,custom|required|date_format:Y-m-d',
            'to' => 'exclude_unless:period,custom|required|date_format:Y-m-d|after_or_equal:from',
            'status' => 'sometimes|in:all,purchased,pending,transacted,awaiting_transaction',
            'search' => 'nullable|string|max:100',
            'page' => 'sometimes|integer|min:1',
        ]);
        $today = today()->toImmutable();
        $month = $today->startOfMonth();
        [$start, $end] = match ($request->period) {
            'today' => [$today, $today->addDay()],
            'yesterday' => [$today->subDay(), $today],
            'this_week' => [$today->startOfWeek(Carbon::MONDAY), $today->addDay()],
            'this_month' => [$month, $today->addDay()],
            'last_month' => [$month->subMonth(), $month],
            'last_3_months' => [$today->subMonthsNoOverflow(3), $today->addDay()],
            'this_year' => [$today->startOfYear(), $today->addDay()],
            'custom' => [Carbon::parse($request->from), Carbon::parse($request->to)->addDay()],
            default => [null, null],
        };
        $query = $this->referrals($this->agencyId($request->user()));
        if ($start) {
            $query->where('friend.created_at', '>=', $start)->where('friend.created_at', '<', $end);
        }
        $term = trim((string) $request->search);
        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                foreach (['friend', 'inviter'] as $person) {
                    foreach (['name', 'fname', 'lname', 'mobile'] as $field) {
                        $q->orWhere("$person.$field", 'like', "%$term%");
                    }
                }
            });
        }
        $totals = $this->totals($query);
        if ($request->status === 'pending') {
            $query->whereNull('member.user_id');
        } elseif ($request->status === 'transacted') {
            $query->whereNotNull('member.first_transaction_at');
        } elseif ($request->status === 'awaiting_transaction') {
            $query->whereNotNull('member.user_id')->whereNull('member.first_transaction_at');
        } elseif ($request->status === 'purchased') {
            $query->whereNotNull('member.user_id');
        }
        $scope = clone $query;
        $rows = $query->select('friend.id', 'friend.created_at', 'member.user_id as member_id', 'member.first_transaction_at', 'member.purchased_at',
            'inviter.id as inviter_id')
            ->orderByDesc('friend.created_at')->orderByDesc('friend.id');
        foreach (['friend', 'inviter'] as $person) {
            foreach (['name', 'fname', 'lname', 'mobile'] as $field) {
                $rows->addSelect("$person.$field as {$person}_{$field}");
            }
        }

        $page = $rows->paginate(25);
        $events = DB::table('referral_events')->where('agency',$this->agencyId($request->user()))->whereNull('campaign_id')
            ->whereIn('buyer',array_column($page->items(),'id'))->get(['buyer','state','kind','reference','qualified_at','amount'])->keyBy('buyer');
        foreach ($page->items() as $row) $row->event=$events->get($row->id);
        $coins = $this->rewardDetails($scope, $page->items(), $this->agencyId($request->user()));

        return $this->ok(['totals' => $totals + $coins, 'rows' => $page]);
    }

    private function rewardDetails(Builder $scope, array $rows, int $agency): array
    {
        $plans = DB::table('loyalty_program')->get(['program_id', 'program_name', 'is_active',
            'referral_coin', 'referral_earn_type', 'max_referral_account'])->keyBy('program_id');
        $cards = DB::table('user_card as uc')->leftJoin('loyalty_card as c', 'c.card_id', '=', 'uc.card_id')
            ->where('uc.AgencyID', $agency)->whereIn('uc.user_id', array_column($rows, 'id'))
            ->orderBy('uc.activation_date')->orderBy('uc.card_id')
            ->get(['uc.user_id', 'uc.activation_date', 'c.program_id'])->unique('user_id')->keyBy('user_id');
        $page = collect($rows)->keyBy('id');
        foreach ($rows as $row) {
            $card = $cards->get($row->id);
            $row->membership = $plans->get($card?->program_id)?->program_name;
            $row->inviter_coins = $row->friend_coins = 0;
            $row->inviter_credited_at = $row->friend_credited_at = null;
            $row->pending_options = [];
        }

        $totals = ['inviter_coins' => 0, 'friend_coins' => 0, 'pending_coins' => 0];
        $buyers = (clone $scope)->pluck('d.referral_user_id', 'friend.id');
        if ($buyers->isEmpty()) {
            return $totals;
        }
        $pending = (clone $scope)->whereNull('member.user_id')->groupBy('d.referral_user_id')
            ->selectRaw('d.referral_user_id, COUNT(*) AS friends')->pluck('friends', 'referral_user_id');
        // Limits include earlier credits outside the selected registration period.
        $used = [];
        $credits = DB::table('reward_wallet')->where('AgencyID', $agency)->where('PlanType', 11)
            ->where('type', RewardWallet::TYPE_CREDIT)->where('status', RewardWallet::STATUS_SUCCESS)
            ->select('ReferenceNo', 'payee_id', 'points', 'created_at')->cursor();
        foreach ($credits as $credit) {
            if (!preg_match('/^(REF|FRI)-(\d+)-(\d+)$/', (string) $credit->ReferenceNo, $match)) {
                continue;
            }
            [, $kind, $program, $buyer] = $match;
            $payee = (int) $credit->payee_id;
            if ($kind === 'REF' && $pending->has($payee)) {
                $used[$payee][$program] = ($used[$payee][$program] ?? 0) + 1;
            }
            if (!$buyers->has($buyer) || $payee !== (int) ($kind === 'REF' ? $buyers[$buyer] : $buyer)) {
                continue;
            }
            $role = $kind === 'REF' ? 'inviter' : 'friend';
            $totals[$role.'_coins'] += (float) $credit->points;
            if ($row = $page->get($buyer)) {
                $row->{$role.'_coins'} += (float) $credit->points;
                $row->{$role.'_credited_at'} = $credit->created_at;
                $row->membership = $plans->get($program)?->program_name ?? $row->membership;
            }
        }

        // Pending purchasers already have a fixed plan. Estimate only slots still available.
        $waiting = DB::table('referral_events')->where('agency',$agency)->whereNull('campaign_id')
            ->where('state','transaction')->whereIn('buyer',(clone $scope)->select('friend.id'))
            ->orderByRaw('inviter_points + friend_points desc')->get();
        foreach ($waiting as $event) {
            $count=$used[$event->inviter][$event->program] ?? 0;
            if ($event->max_rewards && $count >= $event->max_rewards) continue;
            $totals['pending_coins'] += $event->inviter_points+$event->friend_points;
            $used[$event->inviter][$event->program]=$count+1;
        }

        // Maximize combined awards, consuming a capped slot only once per inviter.
        $offers = $plans->filter(fn ($p) => $p->is_active && $p->referral_coin > 0)
            ->sortByDesc(fn ($p) => $p->referral_coin * ((int) $p->referral_earn_type === 2 ? 2 : 1));
        $pageInviters = array_flip(array_column($rows, 'inviter_id'));
        $options = [];
        foreach ($pending as $inviter => $count) {
            foreach ($offers as $id => $plan) {
                $available = $plan->max_referral_account > 0
                    ? max(0, $plan->max_referral_account - ($used[$inviter][$id] ?? 0)) : null;
                if ($available === 0) {
                    continue;
                }
                $each = (int) $plan->referral_coin;
                $friend = (int) $plan->referral_earn_type === 2 ? $each : 0;
                $slots = min($count, $available ?? $count);
                $totals['pending_coins'] += $slots * ($each + $friend);
                $count -= $slots;
                if (isset($pageInviters[$inviter])) {
                    $options[$inviter][] = ['plan' => $plan->program_name, 'inviter' => $each,
                        'friend' => $friend, 'remaining' => $available];
                }
            }
        }
        foreach ($rows as $row) {
            if (!$row->member_id) {
                $row->pending_options = $options[$row->inviter_id] ?? [];
            }
        }
        return $totals;
    }
}
