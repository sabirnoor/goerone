<?php

namespace App\Http\Controllers;

use App\Services\ReferralService;
use App\Services\ReferralActivity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ReferralCampaignController extends Controller
{
    private function agency(Request $request): int
    {
        return ReferralService::adminAgency($request->user());
    }

    private function customers(int $agency)
    {
        return DB::table('users')->where('AgencyID', $agency)->where('GoerOne', 1)
            ->whereIn('UserType', [0, 2])->where('active', 1);
    }

    public function listing(Request $request)
    {
        $agency = $this->agency($request);
        $request->validate(['view' => 'required|in:campaigns,influencers,events,payments,customers,programs',
            'search' => 'nullable|string|max:80', 'campaign' => 'nullable|integer', 'page' => 'integer|min:1',
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'influencer' => 'nullable|integer']);
        $search = '%'.trim($request->search ?? '').'%';
        $events = DB::table('referral_events as e')->where('e.agency', $agency);
        $payments = DB::table('referral_payments')->where('agency', $agency);
        $query = match ($request->view) {
            'customers' => $this->customers($agency)->where(fn ($q) => $q->where('name', 'like', $search)
                ->orWhere('mobile', 'like', $search)->orWhere('fname', 'like', $search))
                ->select('id', 'name', 'fname', 'lname')->orderByDesc('id'),
            'programs' => DB::table('loyalty_program')->where('is_active', 1)->select('program_id as id', 'program_name as name')->orderBy('program_id'),
            'payments' => $payments->when($request->influencer, fn ($q, $id) => $q->where('influencer_id', $id))->orderByDesc('id'),
            'influencers' => DB::table('referral_influencers as i')->where('i.agency', $agency)->where('i.name', 'like', $search)
                ->select('i.id', 'i.name')
                ->selectSub($events->join('referral_campaigns as c', 'c.id', '=', 'e.campaign_id')
                    ->where('c.agency', $agency)->whereColumn('c.influencer_id', 'i.id')->where('e.state', 'rewarded')
                    ->selectRaw('COALESCE(SUM(e.commission_paise),0)'), 'earned')
                ->selectSub($payments->whereColumn('influencer_id', 'i.id')->selectRaw('COALESCE(SUM(amount_paise),0)'), 'paid')
                ->orderByDesc('i.id'),
            'events' => $events->leftJoinSub(ReferralActivity::members($agency), 'activity', 'activity.user_id', '=', 'e.buyer')
                ->join('users as u', 'u.id', '=', 'e.buyer')->where('u.AgencyID', $agency)
                ->leftJoin('referral_campaigns as c', 'c.id', '=', 'e.campaign_id')
                ->when($request->campaign, fn ($q, $id) => $q->where('c.agency', $agency)->where('c.id', $id))
                ->when($request->from, fn ($q, $date) => $q->whereDate('u.created_at', '>=', $date))
                ->when($request->to, fn ($q, $date) => $q->whereDate('u.created_at', '<=', $date))
                ->where(fn ($q) => $q->where('u.name', 'like', $search)->orWhere('u.fname', 'like', $search)->orWhere('c.code', 'like', $search))
                ->select('e.*', 'c.code', 'u.name', 'u.fname', 'u.created_at as registered')
                ->selectRaw('COALESCE(activity.first_transaction_at, e.qualified_at) AS first_transaction_at')->orderByDesc('e.id'),
            'campaigns' => DB::table('referral_campaigns as c')->where('c.agency', $agency)
                ->leftJoinSub(ReferralActivity::campaigns($agency), 'stats', 'stats.campaign_id', '=', 'c.id')
                ->leftJoin('users as u', fn ($j) => $j->on('u.id', '=', 'c.inviter')->where('u.AgencyID', $agency))
                ->leftJoin('referral_influencers as i', fn ($j) => $j->on('i.id', '=', 'c.influencer_id')->where('i.agency', $agency))
                ->where(fn ($q) => $q->where('c.name', 'like', $search)->orWhere('c.code', 'like', $search)
                    ->orWhere('i.name', 'like', $search)->orWhere('u.name', 'like', $search))
                ->select('c.*', 'i.name as influencer_name', 'u.name as customer_name', 'u.fname')
                ->selectRaw('COALESCE(stats.registered,0) AS registered, COALESCE(stats.members,0) AS members, COALESCE(stats.converted,0) AS converted')
                ->orderByDesc('c.id'),
        };

        return $query->paginate(25);
    }

    public function influencer(Request $request)
    {
        $agency = $this->agency($request);
        $data = $request->validate(['name' => 'required|string|max:100', 'mobile' => ['required', 'digits_between:9,12',
            Rule::unique('referral_influencers')->where('agency', $agency)]]);
        DB::table('referral_influencers')->insert($data + compact('agency') + ['created_by' => $agency, 'created_at' => now()]);

        return response()->noContent();
    }

    public function create(Request $request)
    {
        $agency = $this->agency($request);
        $request->validate(['code' => 'nullable|string|max:32']);
        $code = strtoupper(trim((string) $request->input('code')));
        if ($code === '') {
            do {
                $code = Str::upper(Str::random(10));
            } while (DB::table('referral_codes')->where('code', $code)->exists());
        }
        $request->merge(compact('code'));
        $data = $request->validate([
            'code' => ['required', 'regex:/^[A-Z0-9]{4,32}$/D', 'unique:referral_codes,code'],
            'name' => 'required|string|max:100', 'type' => 'required|in:customer,external', 'owner' => 'required|integer|min:1',
            'recipient' => 'required|in:referrer,referee,both',
            'reward' => 'nullable|numeric|min:0.01|max:1000000|decimal:0,2',
            'friend_points' => 'nullable|integer|min:1|max:1000000',
            'max_rewards' => 'nullable|integer|min:1|max:10000000', 'starts' => 'required|date_format:Y-m-d',
            'ends' => 'nullable|date_format:Y-m-d|after_or_equal:starts',
            'programs' => 'nullable|array|max:100', 'programs.*' => ['integer', 'distinct', Rule::exists('loyalty_program', 'program_id')->where('is_active', 1)],
        ]);
        $external = $data['type'] === 'external';
        $owner = $external ? DB::table('referral_influencers')->where('agency', $agency) : $this->customers($agency);
        abort_unless($owner->where('id', $data['owner'])->exists(), 422, 'Select an eligible referrer.');
        $reward = $data['recipient'] === 'referee' ? 0 : ReferralService::paise((string) ($data['reward'] ?? 0));
        $friend = $data['recipient'] === 'referrer' ? 0 : (int) ($data['friend_points'] ?? 0);
        abort_if((! $external && $reward % 100) || (! $reward && $data['recipient'] !== 'referee') ||
            (! $friend && $data['recipient'] !== 'referrer'), 422, 'Enter positive rewards for each selected recipient. GoerCoins must be whole numbers.');
        DB::transaction(function () use ($agency, $code, $data, $external, $reward, $friend) {
            abort_unless(DB::table('referral_codes')->insertOrIgnore(compact('agency', 'code')), 422, 'Code unavailable.');
            DB::table('referral_campaigns')->insert(compact('agency', 'code') + [
                'name' => $data['name'], 'inviter' => $external ? null : $data['owner'], 'influencer_id' => $external ? $data['owner'] : null,
                'friend_points' => $friend, 'inviter_points' => $external ? 0 : intdiv($reward, 100), 'commission_paise' => $external ? $reward : 0,
                'starts' => $data['starts'], 'ends' => $data['ends'] ?? null, 'max_rewards' => $data['max_rewards'] ?? null,
                'programs' => json_encode(array_map('intval', $data['programs'] ?? [])),
                'created_by' => $agency, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->noContent();
    }

    public function toggle(Request $request, int $id)
    {
        $agency = $this->agency($request);
        $data = $request->validate([
            'active' => 'sometimes|boolean',
            'max_rewards' => 'sometimes|nullable|integer|min:1|max:10000000',
        ]);
        abort_if(empty($data), 422, 'Choose an update.');
        DB::transaction(function () use ($agency, $id, $data) {
            $query = DB::table('referral_campaigns')->where(compact('agency', 'id'));
            $row = (clone $query)->lockForUpdate()->firstOrFail();
            if (array_key_exists('max_rewards', $data)) {
                abort_unless($row->max_rewards && ($data['max_rewards'] === null || $data['max_rewards'] > $row->max_rewards),
                    422, 'Choose a higher limit or unlimited.');
            }
            DB::table('referral_campaign_changes')->insert([
                'campaign_id' => $id, 'actor' => $agency, 'created_at' => now(),
                'before_values' => json_encode(array_intersect_key((array) $row, $data)),
                'after_values' => json_encode($data),
            ]);
            $query->update($data + ['updated_at' => now()]);
        });

        return response()->noContent();
    }

    public function pay(Request $request)
    {
        $agency = $this->agency($request);
        $data = $request->validate(['influencer_id' => 'required|integer', 'amount' => 'required|numeric|decimal:0,2|min:0.01|max:999999999',
            'reference' => 'required|string|max:80', 'method' => 'required|in:UPI,Bank,Cash', 'paid_on' => 'required|date_format:Y-m-d|before_or_equal:today']);
        $amount = ReferralService::paise((string) $data['amount']);
        DB::transaction(function () use ($data, $amount, $agency) {
            $id = $data['influencer_id'];
            DB::table('referral_influencers')->where('agency', $agency)->where('id', $id)->lockForUpdate()->firstOrFail();
            $earned = DB::table('referral_events as e')->join('referral_campaigns as c', 'c.id', '=', 'e.campaign_id')
                ->where('e.agency', $agency)->where('c.agency', $agency)->where('c.influencer_id', $id)
                ->where('e.state', 'rewarded')->sum('e.commission_paise');
            $paid = DB::table('referral_payments')->where('agency', $agency)->where('influencer_id', $id)->sum('amount_paise');
            abort_if($amount > $earned - $paid, 422, 'Payment exceeds the outstanding balance.');
            unset($data['amount']);
            $data['reference'] = strtoupper(trim($data['reference']));
            abort_unless(DB::table('referral_payments')->insertOrIgnore($data + compact('agency') + [
                'amount_paise' => $amount, 'created_by' => $agency, 'created_at' => now(),
            ]), 422, 'Payment reference already recorded.');
        });

        return response()->noContent();
    }
}
