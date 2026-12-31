<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Utility\RechargeLog;
use App\Services\Utility\ScrizaPay;
use App\Services\Utility\UtilityCashback;
use App\Services\Utility\UtilityEnvironment;
use App\Services\Utility\UtilityFunding;
use App\Services\Utility\UtilityOrders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class UtilityController extends Controller
{
    public function __construct(private UtilityOrders $orders) {}

    private function customer(Request $request): User
    {
        $u = $request->user();
        abort_unless($u instanceof User && in_array((string) $u->UserType, ['0', '2'], true) && $u->AgencyID, 403);

        return $u;
    }

    private function requireProvider(User $user): void
    {
        abort_unless(UtilityEnvironment::allows($user->AgencyID), 503, 'Mobile recharge is currently unavailable.');
    }

    public function scrizaCallback(Request $request)
    {
        // ScrizaPay's unsigned callback only hints which paid order to verify.
        abort_unless($request->isMethod('GET'), 405);
        $data = $request->query();
        $rules = [
            'client_id' => 'required|string|regex:/^UT[A-Z0-9]{20}$/D',
            'payid' => 'required|string|regex:/^[1-9][0-9]{0,254}$/D',
            'status' => 'required|string|in:success,failure',
            'operator_ref' => 'present|nullable|string|max:255',
            'number' => 'required|string|regex:/^[0-9]{5,20}$/D',
            'provider_id' => 'required|string|regex:/^[1-9][0-9]{0,9}$/D',
            'wallet_type' => 'required|string|in:1',
        ];
        if (count($data) !== count($rules) || validator($data, $rules)->fails()) {
            RechargeLog::write('callback.invalid', []);

            return response()->json(['message' => 'Invalid callback.'], 422);
        }

        if (UtilityEnvironment::enabled()) {
            $order = DB::table('utility_transactions')
                ->where([
                    'client_id' => $data['client_id'],
                    'status' => 'pending',
                ])
                ->whereIn('service', UtilityOrders::services())
                ->where(fn ($q) => $q->whereNotNull('payment_transaction_id')->orWhereNotNull('funded_at'))
                ->first();

            if ($order && UtilityEnvironment::allows($order->AgencyID)) {
                if (($order->service === 'mobile_prepaid' && !preg_match('/^[6-9][0-9]{9}$/D', $data['number']))
                    || (string) $order->provider_id !== $data['provider_id']
                    || ($order->payid !== null && (string) $order->payid !== $data['payid'])
                    || Crypt::decryptString($order->subscriber) !== $data['number']) {
                    RechargeLog::event($order, 'callback.mismatch');
                } elseif (cache()->add('scriza-callback:'.$order->id, true, 30)) {
                    RechargeLog::event($order, 'callback.received', ['reported_status' => $data['status']]);
                    $this->orders->reconcile($order, interactive: true, callbackPayid: $data['payid']);
                }
            }
        }

        return response()->json(['status' => 'accepted'])
            ->header('Cache-Control', 'no-store');
    }

    public function providers(Request $request)
    {
        $user = $this->customer($request);
        $this->orders->program($user);
        $this->requireProvider($user);
        $service = $request->validate([
            'service' => ['required', 'string', 'in:'.implode(',', array_keys(ScrizaPay::SERVICES))],
        ])['service'];
        $context = ['agency_id' => $user->AgencyID, 'customer_id' => $user->id];
        try {
            $providers = $this->orders->provider->providers($service);
        } catch (\Throwable $error) {
            RechargeLog::write('providers.failed', $context, $service);
            throw $error;
        }
        RechargeLog::write('providers.loaded', $context + ['count' => count($providers)], $service);

        return ['service' => $service, 'providers' => $providers];
    }

    private function service(Request $request): string
    {
        return $request->validate(['service' => ['sometimes', 'string', 'in:'.implode(',', UtilityOrders::services())]])['service'] ?? 'mobile_prepaid';
    }

    public function validateBiller(Request $request)
    {
        return $this->billLookup($request, false);
    }

    public function verifyBill(Request $request)
    {
        return $this->billLookup($request, true);
    }

    private function billLookup(Request $request, bool $verify)
    {
        $user = $this->customer($request);
        $program = $this->orders->program($user);
        $this->requireProvider($user);
        abort_if(UtilityEnvironment::live(), 404);
        $input = $request->validate([
            'service' => 'required|string|in:mobile_postpaid,electricity',
            'provider_id' => 'required|integer|min:1|max:4294967295',
            'optional1' => [$verify ? 'required' : 'prohibited', 'string',
                $request->input('service') === 'mobile_postpaid' ? 'regex:/^[6-9][0-9]{9}$/D' : 'regex:~^[A-Za-z0-9./_-]{1,64}$~D'],
            'optional2' => ['nullable', 'string', 'regex:~^[A-Za-z0-9 ./_-]{1,64}$~D'],
            'optional3' => ['nullable', 'string', 'regex:~^[A-Za-z0-9 ./_-]{1,64}$~D'],
        ]);
        $result = $this->orders->provider->billLookup($input, $verify, $user->AgencyID, $user->id);

        if ($result['payment_enabled']) {
            $result = $this->quote($user, $program, $input['service'], $input['optional1'], $result + ['circle' => 'BBPS']);
        }

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    public function plans(Request $request)
    {
        $u = $this->customer($request);
        $program = $this->orders->program($u);
        $this->requireProvider($u);
        $service = $this->service($request);
        abort_unless(in_array($service, ['mobile_prepaid', 'dth'], true), 422);
        $dth = $service === 'dth';
        $input = $request->validate([
            'number' => ['required', 'string', $dth ? 'regex:/^[0-9]{5,20}$/D' : 'regex:/^[6-9][0-9]{9}$/D'],
            'provider_id' => [$dth ? 'required' : 'sometimes', 'integer', 'min:1', 'max:4294967295'],
        ]);
        $number = $input['number'];
        $data = $dth ? $this->orders->provider->dthPlans((int) $input['provider_id'], $number)
            : $this->orders->provider->plans($number);
        return response()->json($this->quote($u, $program, $service, $number, $data))->header('Cache-Control', 'no-store');
    }

    private function quote(User $u, int $program, string $service, string $number, array $data): array
    {
        $data['service'] = $service;
        $rule = UtilityCashback::forMember($u, $program, $service);
        $data['cashback'] = UtilityCashback::preview($u->AgencyID, $u->id, $program, $rule);
        foreach ($data['plans'] as $i => $plan) {
            $data['plans'][$i]['cashback_paise'] = UtilityCashback::estimate($data['cashback'], $plan['amount']);
        }
        if (isset($data['bill_key'])) {
            $data['bill_expires_at'] = now()->addMinutes(5)->toDateTimeString();
        }
        $ref = 'UT'.Str::upper(Str::random(20));
        cache()->put(UtilityEnvironment::quoteKey($ref), array_diff_key($data, ['account' => true]) + ['subscriber' => Crypt::encryptString($number), 'owner' => [$u->AgencyID, $u->id, $program]], now()->addMinutes(5));

        unset($data['bill_details'], $data['bill_key'], $data['bill_expires_at']);

        return $data + ['reference' => $ref, 'funding' => UtilityFunding::balances($u->AgencyID, $u->id, $program)];
    }

    public function submit(Request $request)
    {
        $u = $this->customer($request);
        $this->requireProvider($u);
        $input = $request->validate(['reference' => ['required', 'string', 'regex:/^UT[A-Z0-9]{20}$/D'], 'index' => 'required|integer|min:0|max:9999',
            'wallet_paise' => 'sometimes|integer|min:0|max:1000000', 'reward_paise' => 'sometimes|integer|min:0|max:1000000']);

        $result = $this->orders->submit($u, $input['reference'], $input['index'], $input['wallet_paise'] ?? 0, $input['reward_paise'] ?? 0);

        return $result['gateway'] === null ? array_replace($result, $this->receipt($u, $input['reference'])) : $result;
    }

    private function receipt(User $user, string $ref): array
    {
        $order = $this->orders->scope($user)->where('client_id', $ref)->firstOrFail([
            'status', 'payid', 'operator', 'operator_ref', 'amount_paise', 'wallet_paise', 'reward_paise',
            'cashback_paise', 'created_at', 'confirmed_at', 'funded_at', 'wallet_topup_id', 'refunded_at',
        ]);
        if ($order->status === 'pending' && !$order->payid) {
            $order->status_unconfirmed = true;
        }
        unset($order->payid);

        return $this->withCredits($order);
    }

    private function withCredits(object $order): array
    {
        $order->wallet_refund_paise = $order->refunded_at ? $order->amount_paise - $order->reward_paise : 0;
        $order->reward_refund_paise = $order->refunded_at ? (int) $order->reward_paise : 0;
        $order->unused_topup_paise = $order->wallet_topup_id && !$order->funded_at ? UtilityFunding::online($order) : 0;
        unset($order->wallet_topup_id);

        return (array) $order;
    }

    public function verify(Request $request)
    {
        $u = $this->customer($request);
        $this->requireProvider($u);
        $ref = $request->validate(['reference' => ['required', 'string', 'regex:/^UT[A-Z0-9]{20}$/D']])['reference'];
        $query = $this->orders->scope($u)->where('client_id', $ref);
        $order = $query->firstOrFail();
        if ($order->status === 'awaiting_payment') {
            $this->orders->verifyPayment($order);
        } elseif ($order->status === 'pending' && cache()->add('utility-poll:'.$ref, true, 3)) {
            $unconfirmed = !$this->orders->reconcile($order, interactive: true);
        }

        $receipt = $this->receipt($u, $ref);
        if (($unconfirmed ?? false) && $receipt['status'] === 'pending') {
            $receipt['status_unconfirmed'] = true;
        }

        return $receipt;
    }

    public function history(Request $request)
    {
        $u = $this->customer($request);
        $rows = $this->orders->scope($u)->where('service', $this->service($request))->latest('id')->limit(10)->get(['client_id', 'amount_paise', 'wallet_paise', 'reward_paise', 'funded_at', 'operator', 'status', 'cashback_paise', 'created_at', 'wallet_topup_id', 'refunded_at'])
            ->map(fn ($row) => $this->withCredits($row));

        return ['orders' => $rows];
    }

    public function access(Request $request)
    {
        $u = $this->customer($request);
        $program = $this->orders->program($u);

        $enabled = UtilityEnvironment::allows($u->AgencyID);

        return ['enabled' => $enabled, 'sandbox' => $enabled && ! UtilityEnvironment::live(),
            'cashback' => $enabled ? UtilityCashback::preview($u->AgencyID, $u->id, $program, UtilityCashback::forMember($u, $program, $this->service($request))) : null];
    }
}
