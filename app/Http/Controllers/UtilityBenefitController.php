<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Utility\ScrizaPay;
use App\Services\Utility\UtilityEnvironment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class UtilityBenefitController extends Controller
{
    private const SERVICES = [
        'mobile_prepaid' => 'Mobile Recharge', 'dth' => 'DTH', 'mobile_postpaid' => 'Postpaid',
        'electricity' => 'Electricity',
        // 'broadband' => 'Broadband', 'fastag' => 'FASTag',
        // 'gas' => 'Gas', 'water' => 'Water',
    ];

    private function agency(Request $request): int
    {
        $user = $request->user();
        abort_unless($user instanceof User && (string) $user->UserType === '1', 403);

        return $user->id;
    }

    private function canViewBalance(int $agency): bool
    {
        $allowed = array_map('trim', explode(',', (string) config('utility.balance_agency_ids')));

        return $agency > 0 && in_array((string) $agency, $allowed, true);
    }

    public function balance(Request $request, ScrizaPay $provider)
    {
        $agency = $this->agency($request);
        abort_unless($this->canViewBalance($agency), 403);
        abort_unless(UtilityEnvironment::allows($agency), 503, 'Balance unavailable.');

        return response()->json([
            'balance_paise' => $provider->balancePaise(),
            'checked_at' => now()->toIso8601String(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request)
    {
        $agency = $this->agency($request);
        $filter = $request->validate([
            'search' => 'nullable|string|max:120', 'program' => 'nullable|integer|min:1',
            'service' => ['nullable', Rule::in(array_keys(self::SERVICES))],
            'status' => 'nullable|in:active,scheduled,expired,disabled', 'page' => 'nullable|integer|min:1',
        ]);
        $today = today()->toDateString();
        $query = DB::table('utility_benefits as b')->where('b.AgencyID', $agency)->whereNull('b.superseded_at')
            ->when($filter['search'] ?? null, fn ($q, $s) => $q->where('b.name', 'like', "%$s%"))
            ->whereExists(function ($q) use ($agency, $filter) {
                $q->selectRaw('1')->from('membership_utility_benefits as m')->whereColumn('m.benefit_id', 'b.id')
                    ->where('m.AgencyID', $agency)
                    ->when($filter['program'] ?? null, fn ($q, $id) => $q->where('m.program_id', $id))
                    ->when($filter['service'] ?? null, fn ($q, $s) => $q->where('m.service', $s))
                    ->when($filter['status'] ?? null, fn ($q, $s) => $q->where('m.enabled', $s !== 'disabled'));
            });
        switch ($filter['status'] ?? '') {
            case 'active':
                $query->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $today))
                    ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today));
                break;
            case 'expired': $query->where('ends_on', '<', $today);
                break;
            case 'scheduled': $query->where('starts_on', '>', $today);
                break;
        }
        $page = $query->orderByDesc('id')->paginate(15, ['id', 'name', 'eligibility', 'occurrences', 'reset_period', 'period_limit', 'starts_on', 'ends_on']);
        $mappings = DB::table('membership_utility_benefits as m')
            ->leftJoin('loyalty_program as p', 'p.program_id', '=', 'm.program_id')
            ->where('m.AgencyID', $agency)->whereIn('m.benefit_id', $page->pluck('id'))
            ->get(['m.*', 'p.program_name'])->groupBy('benefit_id');
        $items = [];
        foreach ($page as $row) {
            $pairs = $mappings->get($row->id);
            if (! $pairs) {
                continue;
            }
            $first = $pairs->first();
            $row->programs = $pairs->unique('program_id')->map(fn ($m) => ['id' => $m->program_id, 'name' => $m->program_name ?? '#'.$m->program_id])->values();
            $row->services = $pairs->pluck('service')->unique()->values();
            $row->status = ! $first->enabled ? 'disabled' : ($row->ends_on && $row->ends_on < $today ? 'expired' : ($row->starts_on && $row->starts_on > $today ? 'scheduled' : 'active'));
            $items[] = (array) $row + array_intersect_key((array) $first, array_flip(['period', 'kind', 'threshold', 'cap', 'value', 'enabled']));
        }

        return ['items' => $items, 'pages' => $page->lastPage(), 'total' => $page->total(), 'services' => self::SERVICES,
            'can_view_balance' => $this->canViewBalance($agency)];
    }

    public function programs(Request $request)
    {
        $this->agency($request);
        $request->validate(['search' => 'nullable|string|max:120', 'page' => 'nullable|integer|min:1']);

        return DB::table('loyalty_program')->when($request->filled('search'), fn ($q) => $q->where('program_name', 'like', '%'.$request->input('search').'%'))
            ->orderBy('program_name')->orderBy('program_id')->paginate(50, ['program_id as id', 'program_name as name']);
    }

    public function store(Request $request, ?int $id = null)
    {
        $agency = $this->agency($request);
        $data = $request->validate([
            'name' => 'required|string|max:120', 'enabled' => 'required|boolean',
            'programs' => 'required|array|min:1|max:100', 'programs.*' => 'required|integer|min:1|distinct',
            'services' => 'required|array|min:1|max:8', 'services.*' => ['required', 'string', 'distinct', Rule::in(array_keys(self::SERVICES))],
            'period' => 'required|in:transaction,monthly,yearly', 'kind' => 'required|in:fixed,percent',
            'threshold' => 'required|numeric|decimal:0,2|min:0|max:10000000',
            'value' => 'required|numeric|decimal:0,2|min:0.01|max:10000000',
            'cap' => 'required|numeric|decimal:0,2|min:0.01|max:10000000',
            'eligibility' => 'required_if:period,transaction|in:every,first,nth,every_nth',
            'occurrences' => 'required_if:eligibility,first,nth,every_nth|nullable|integer|between:1,10000',
            'reset_period' => 'required_if:period,transaction|in:monthly,yearly,membership',
            'period_limit' => 'nullable|numeric|decimal:0,2|min:0.01|max:10000000',
            'starts_on' => 'required|date_format:Y-m-d', 'ends_on' => 'nullable|date_format:Y-m-d|after_or_equal:starts_on',
        ]);
        foreach (['threshold', 'value', 'cap', 'period_limit'] as $field) {
            if (! isset($data[$field])) {
                continue;
            }
            $data[$field] = ScrizaPay::paise($data[$field]);
            if ($data[$field] === null) {
                throw ValidationException::withMessages([$field => 'Use up to two decimal places.']);
            }
        }
        $txn = $data['period'] === 'transaction';
        if ($data['kind'] === 'percent' && $data['value'] > 10000) {
            throw ValidationException::withMessages(['value' => 'Cashback cannot exceed 100%.']);
        }
        if (! $txn && ! $data['threshold']) {
            throw ValidationException::withMessages(['threshold' => 'Enter a spending target greater than zero.']);
        }
        if ($data['kind'] === 'fixed' && $data['value'] > $data['cap']) {
            throw ValidationException::withMessages(['cap' => 'Maximum cashback must cover the fixed reward.']);
        }
        if ($data['kind'] === 'fixed' && $data['value'] > $data['threshold']) {
            throw ValidationException::withMessages(['threshold' => 'Minimum spend must cover the fixed reward.']);
        }
        if (! $txn && $data['kind'] === 'percent' && $data['threshold'] * $data['value'] < 5000) {
            throw ValidationException::withMessages(['value' => 'Increase the target or rate to earn at least one paisa.']);
        }
        $eligibility = $txn ? $data['eligibility'] : 'every';
        $header = [
            'name' => trim($data['name']), 'eligibility' => $eligibility, 'occurrences' => $eligibility === 'every' ? 1 : $data['occurrences'],
            'reset_period' => $txn ? $data['reset_period'] : $data['period'], 'period_limit' => $txn ? ($data['period_limit'] ?? null) : null,
            'starts_on' => $data['starts_on'], 'ends_on' => $data['ends_on'] ?? null,
        ];
        $rule = array_intersect_key($data, array_flip(['period', 'kind', 'threshold', 'value', 'cap', 'enabled']));
        $new = $this->write($agency, $id, $header, $rule, $data['programs'], $data['services']);

        return ['id' => $new];
    }

    public function toggle(Request $request, int $id)
    {
        $agency = $this->agency($request);
        $enabled = $request->validate(['enabled' => 'required|boolean'])['enabled'];
        $old = DB::table('utility_benefits')->where(['AgencyID' => $agency, 'id' => $id])->firstOrFail();
        $pairs = DB::table('membership_utility_benefits')->where(['AgencyID' => $agency, 'benefit_id' => $id])->get();
        $header = array_intersect_key((array) $old, array_flip(['name', 'eligibility', 'occurrences', 'reset_period', 'period_limit', 'starts_on', 'ends_on']));
        if ($enabled && $old->ends_on && $old->ends_on < today()->toDateString()) {
            throw ValidationException::withMessages(['ends_on' => 'Edit the expired end date before enabling this benefit.']);
        }
        $rule = ['enabled' => $enabled] + array_intersect_key((array) $pairs->first(), array_flip(['period', 'kind', 'threshold', 'value', 'cap']));

        return ['id' => $this->write($agency, $id, $header, $rule, $pairs->pluck('program_id')->unique()->all(), $pairs->pluck('service')->unique()->all())];
    }

    private function write(int $agency, ?int $id, array $header, array $rule, array $programs, array $services): int
    {
        return DB::transaction(function () use ($agency, $id, $header, $rule, $programs, $services) {
            DB::table('users')->where('id', $agency)->lockForUpdate()->firstOrFail();
            $now = now();
            if ($id) {
                $old = DB::table('utility_benefits')->where(['AgencyID' => $agency, 'id' => $id])->lockForUpdate()->firstOrFail();
                abort_if($old->superseded_at, 409, 'Another administrator changed this benefit. Refresh the list.');
                DB::table('utility_benefits')->where(['AgencyID' => $agency, 'id' => $id])->update(['superseded_at' => $now]);
                DB::table('membership_utility_benefits')->where(['AgencyID' => $agency, 'benefit_id' => $id])->update(['reserved' => null]);
            }
            $names = DB::table('loyalty_program')->whereIn('program_id', $programs)->pluck('program_name', 'program_id');
            if ($names->count() !== count($programs)) {
                throw ValidationException::withMessages(['programs' => 'Select existing memberships.']);
            }
            $reserve = $rule['enabled'] && (! $header['ends_on'] || $header['ends_on'] >= $now->toDateString());
            if ($reserve) {
                $expired = DB::table('utility_benefits')->where('AgencyID', $agency)->where('ends_on', '<', $now->toDateString())->select('id');
                DB::table('membership_utility_benefits')->where('AgencyID', $agency)->where('reserved', 1)->whereIn('benefit_id', $expired)->update(['reserved' => null]);
                $conflict = DB::table('membership_utility_benefits as m')->join('utility_benefits as b', 'b.id', '=', 'm.benefit_id')
                    ->where(['m.AgencyID' => $agency, 'b.AgencyID' => $agency, 'm.reserved' => 1])
                    ->whereIn('m.program_id', $programs)->whereIn('m.service', $services)->first(['m.program_id', 'm.service', 'b.name']);
                if ($conflict) {
                    throw ValidationException::withMessages(['programs' => $names[$conflict->program_id].' / '.self::SERVICES[$conflict->service].' is already assigned to '.$conflict->name.'.']);
                }
            }
            $audit = ['AgencyID' => $agency, 'created_by' => $agency, 'created_at' => $now];
            $new = DB::table('utility_benefits')->insertGetId($header + $audit + ['previous_id' => $id]);
            $rows = [];
            foreach ($programs as $program) {
                foreach ($services as $service) {
                    $rows[] = $rule + $audit + ['program_id' => $program, 'service' => $service, 'benefit_id' => $new, 'reserved' => $reserve ? 1 : null];
                }
            }
            foreach (array_chunk($rows, 50) as $chunk) {
                DB::table('membership_utility_benefits')->insert($chunk);
            }

            return $new;
        }, 3);
    }
}
