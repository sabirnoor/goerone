<?php

namespace App\Services\Utility;

use Illuminate\Support\Facades\Http;

final class ScrizaPay
{
    public function enabled(): bool
    {
        return UtilityEnvironment::enabled();
    }

    private function request(string $path, array $params, bool $get = false, ?object $order = null, ?callable $observe = null, ?string $service = null): array
    {
        abort_unless($this->enabled(), 503);
        $params['api_token'] = config('utility.token');
        $http = Http::baseUrl('https://auth.scrizapay.in/api/')->withoutRedirecting()->connectTimeout(4)->timeout(15)->acceptJson();
        try {
            $send = fn () => $get ? $http->get($path, $params) : $http->asMultipart()->post($path, $params);
            $res = $order ? RechargeLog::exchange($order, 'scriza.'.$path, $params, $send) : $send();
            if ($observe) {
                $observe($res);
            }
            $body = $res->json();
            if ($res->successful() && is_array($body)) {
                if (!$order && !$observe && ($body['status'] ?? null) !== 'success') {
                    throw new ScrizaFailure(basename($path), $body, $path === 'plan/v1/find-operator' ? 422 : 503);
                }

                return $body;
            }
        } catch (ScrizaFailure $failure) {
            throw $failure;
        } catch (\Throwable) {
            // Transport exceptions can contain the provider token and subscriber.
        }
        throw new ScrizaFailure(basename($path), $body ?? null, 503, $service);
    }

    public const SERVICES = [
        'mobile_postpaid' => 'Mobile Postpaid',
        'dth' => 'DTH',
        'electricity' => 'Electricity',
    ];

    public function providers(string $service): array
    {
        abort_unless(isset(self::SERVICES[$service]), 422);
        $data = $this->request('application/v1/get-provider', []);
        abort_unless(($data['status'] ?? null) === 'success' && is_array($data['providers'] ?? null), 503);
        $providers = [];
        foreach ($data['providers'] as $row) {
            if (($row['service_name'] ?? null) !== self::SERVICES[$service]) {
                continue;
            }
            $id = $row['provider_id'] ?? null;
            $name = $row['provider_name'] ?? null;
            if ((is_int($id) || is_string($id)) && preg_match('/^[1-9][0-9]{0,9}$/D', (string) $id)
                && is_string($name) && trim($name) !== '') {
                $providers[$id] = ['provider_id' => (int) $id, 'provider_name' => trim($name)];
            }
        }

        return array_values($providers);
    }

    private function operator(string $service, int $id): string
    {
        $names = array_column($this->providers($service), 'provider_name', 'provider_id');
        abort_unless(isset($names[$id]) && strlen($names[$id]) <= 255, 422, 'Choose a valid provider.');

        return $names[$id];
    }

    // Keep the schema for fields whose values cannot be logged.
    private static function shape(array $data, int $depth = 0): array
    {
        $shape = [];
        foreach (array_slice($data, 0, $depth ? 10 : 30, true) as $key => $value) {
            if (is_int($key)) {
                $key = 'item';
            } elseif (!preg_match('/^[a-zA-Z_]{1,40}[1234]?$/D', $key) || preg_match('/token|secret|password|auth/i', $key)) {
                continue;
            }
            $shape[$key] = is_array($value) && $depth < 2 ? self::shape($value, $depth + 1) : get_debug_type($value);
            if ($key === 'item') {
                break;
            }
        }

        return $shape;
    }

    private static function billerFields(array $data): array
    {
        if (!in_array($data['is_validation'] ?? null, [1, '1'], true) || !is_array($data['params'] ?? null)) {
            return [];
        }
        $fields = [];
        foreach ($data['params'] as $param) {
            $key = $param['name'] ?? null;
            if (!in_array($key, ['optional1', 'optional2', 'optional3'], true) || isset($fields[$key])) {
                return [];
            }
            if (($param['visibility'] ?? true) === false && ($param['isOptional'] ?? false) === true) {
                continue;
            }
            $label = $param['placeholder'] ?? null;
            $min = (int) ($param['minLength'] ?? 1);
            $max = (int) ($param['maxLength'] ?? 64);
            if (!is_string($label) || trim($label) === '' || $min > $max || $min > 64 || $max < 1
                || ($param['visibility'] ?? true) === false) {
                return [];
            }
            $fields[$key] = [
                'name' => $key, 'label' => mb_substr(trim($label), 0, 80),
                'required' => $key === 'optional1' || ($param['isOptional'] ?? false) !== true,
                'min' => max(1, $min), 'max' => min(64, $max),
                'numeric' => in_array(strtolower((string) ($param['dataType'] ?? '')), ['numeric', 'number', 'integer'], true),
            ];
        }

        return isset($fields['optional1']) ? $fields : [];
    }

    public function billLookup(array $input, bool $verify, int $agency, int $customer): array
    {
        abort_if(UtilityEnvironment::live(), 404);
        $service = $input['service'];
        abort_unless(in_array($service, ['mobile_postpaid', 'electricity'], true), 422);
        $id = (int) $input['provider_id'];
        $validationKey = UtilityEnvironment::quoteKey("biller:$agency:$customer:$service:$id");
        if (!$verify) {
            cache()->forget($validationKey);
        } else {
            $fields = cache()->get($validationKey);
            abort_unless(is_array($fields) && isset($fields['optional1']), 422, 'Check the provider again.');
            foreach (['optional1', 'optional2', 'optional3'] as $key) {
                $value = $input[$key] ?? '';
                $field = $fields[$key] ?? null;
                if ($value === '') {
                    abort_if($field['required'] ?? false, 422);
                } else {
                    abort_unless($field && strlen($value) >= $field['min'] && strlen($value) <= $field['max']
                        && (!$field['numeric'] || ctype_digit($value)), 422);
                }
            }
        }
        $name = $this->operator($service, $id);
        $params = ['provider_id' => $id];
        if ($verify) {
            foreach (['optional1', 'optional2', 'optional3'] as $field) {
                $params[$field] = $input[$field] ?? '';
            }
        }
        $operation = $verify ? 'bill-verify' : 'provider-validation';
        $context = ['agency_id' => $agency, 'customer_id' => $customer, 'provider_id' => $id];
        RechargeLog::write($operation.'.request', $context, $service);
        try {
            $data = $this->request('telecom/v1/'.$operation, $params, observe: function ($response) use ($operation, $params, $context, $service) {
                $body = $response->json();
                $body = is_array($body) ? $body : [];
                RechargeLog::write($operation.'.response', $context + [
                    'http_status' => $response->status(),
                    'success' => $response->successful() && ($body['status'] ?? null) === 'success',
                    'vendor_response' => RechargeLog::vendorResponse($operation, $body, $params),
                    'schema' => self::shape($body),
                ], $service);
            }, service: $service);
        } catch (\Throwable $error) {
            RechargeLog::write($operation.'.unavailable', $context, $service);
            throw $error;
        }
        $success = ($data['status'] ?? null) === 'success';

        $result = ['recognized_success' => $success, 'payment_enabled' => false];
        if (!$success) {
            return $result + (new ScrizaFailure($operation, $data, service: $service))->details();
        }
        if (!$verify) {
            $fields = self::billerFields($data);
            if ($fields) {
                cache()->put($validationKey, $fields, now()->addMinutes(5));
            }

            return $result + ['fields' => array_values($fields)];
        }

        $bill = $data['data'] ?? $data;
        if (!is_array($bill) || !in_array($bill['provider_id'] ?? null, [$id, (string) $id], true)
            || ($bill['optional1'] ?? null) !== $params['optional1']
            || (array_key_exists('number', $bill) && $bill['number'] !== $params['optional1'])
            || (array_key_exists('currency', $bill) && $bill['currency'] !== 'INR')) {
            return $result;
        }
        foreach (['optional2', 'optional3'] as $field) {
            $value = $bill[$field] ?? '';
            if (!is_string($value) || !preg_match('~^[A-Za-z0-9 ./_-]{0,64}$~D', $value)
                || ($params[$field] !== '' && $value !== $params[$field])) {
                return $result;
            }
            // Biller-supplied routing fields may be absent from the form. Keep these server-side.
            $params[$field] = $value;
        }
        $raw = $bill['amount'] ?? $bill['bill_amount'] ?? null;
        $amount = is_string($raw) ? self::paise($raw) : null;
        if (!$amount || (isset($bill['bill_amount']) && self::paise($bill['bill_amount']) !== $amount)) {
            return $result;
        }
        $due = $bill['duedate'] ?? null;
        if (!is_string($due) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $due, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            $due = null;
        }
        $result['bill'] = ['provider' => $name, 'amount_paise' => $amount, 'due_date' => $due];
        $reference = $bill['optional4'] ?? $bill['verified_ref_id'] ?? null;
        if (is_int($reference) && $reference > 0) {
            $reference = (string) $reference;
        }
        // A verification reference alone is not a stable bill identity across lookups.
        if (config('utility.uat_bbps') !== true || $amount > 1000000 || ($bill['currency'] ?? null) !== 'INR'
            || !is_string($bill['bill_number'] ?? null) || !preg_match('~^[A-Za-z0-9./_-]{1,100}$~D', $bill['bill_number'])
            || !is_string($reference) || $reference === '0' || !preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $reference)
            || (isset($bill['verified_ref_id']) && $reference !== $bill['verified_ref_id'])) {
            return $result;
        }
        $params['optional4'] = $reference;

        return ['payment_enabled' => true, 'bill' => $result['bill'], 'operator' => $name, 'provider_id' => $id,
            'bill_key' => hash_hmac('sha256', json_encode([$id, strtoupper($params['optional1']), strtoupper($bill['bill_number'])], JSON_THROW_ON_ERROR), config('app.key')),
            'bill_details' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($params, JSON_THROW_ON_ERROR)),
            'plans' => [['amount' => $amount, 'description' => 'Verified bill amount', 'validity' => '', 'category' => 'Bill']],
        ];
    }

    private function dthLookup(string $operation, array $params): array
    {
        $context = ['provider_id' => $params['provider_id']];
        try {
            $response = Http::withoutRedirecting()->connectTimeout(3)->timeout(8)
                ->withToken(config('utility.token'))->acceptJson()->asJson()
                ->post('https://auth.scrizapay.in/api/plan/v1/'.$operation, $params);
            $data = $response->json();
            RechargeLog::write($operation.'.response', $context + [
                'vendor_response' => RechargeLog::vendorResponse($operation, is_array($data) ? $data : [], $params),
                'http_status' => $response->status(), 'schema' => is_array($data) ? self::shape($data) : [],
            ], 'dth');
            if ($response->successful() && is_array($data) && ($data['status'] ?? null) === 'success') {
                return $data;
            }
        } catch (\Throwable) {
            RechargeLog::write($operation.'.unavailable', $context, 'dth');
        }
        throw new ScrizaFailure($operation, $data ?? null);
    }

    private function dthRows(mixed $items): array
    {
        $rows = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = $item['plan_name'] ?? $item['planname'] ?? '';
            $description = $item['desc'] ?? $item['description'] ?? '';
            if (!is_string($name) || !is_string($description)) {
                continue;
            }
            $name = trim($name);
            $description = trim($description);
            if ($name !== '' && $name !== $description) {
                $description = $name.($description !== '' ? ' - '.$description : '');
            }
            if (!is_array($item['rs'] ?? null)) {
                $rows[] = ['desc' => $description] + $item;
                continue;
            }
            foreach ($item['rs'] as $duration => $price) {
                if (!preg_match('/^([1-9][0-9]{0,2})\s+(month|day|year)s?$/iD', trim((string) $duration), $parts)) {
                    continue;
                }
                $validity = $parts[1].' '.strtolower($parts[2]).($parts[1] === '1' ? '' : 's');
                $rows[] = ['rs' => $price, 'desc' => $description, 'validity' => $validity];
            }
        }

        return $rows;
    }

    public function dthPlans(int $id, string $number): array
    {
        abort_if(UtilityEnvironment::live(), 404);
        $operator = $this->operator('dth', $id);
        $params = ['provider_id' => $id, 'number' => $number];
        $info = $this->dthLookup('dth-customer-info', $params);
        $tel = $info['tel'] ?? null;
        $exact = (is_int($tel) || is_string($tel)) && (string) $tel === $number;
        $masked = str_repeat('*', strlen($number) - 4).substr($number, -4);
        $reported = $info['operator'] ?? null;
        $matchesOperator = is_string($reported) && strcasecmp(trim($reported), trim($operator)) === 0;
        // A masked echo is only a consistency check. Never substitute it for the submitted ID.
        if ((!$exact && ($tel !== $masked || !$matchesOperator)) || ($reported !== null && !$matchesOperator)
            || !in_array($info['provider_id'] ?? $id, [$id, (string) $id], true)) {
            throw new ScrizaFailure('dth-customer-info', httpStatus: 422);
        }
        $account = [];
        foreach (['MonthlyRecharge', 'Balance', 'NextRechargeDate', 'planname'] as $key) {
            if (isset($info[$key]) && is_scalar($info[$key])) {
                $value = trim((string) $info[$key]);
                if ($value !== '' && strcasecmp($value, 'Not found') !== 0) {
                    $account[$key] = mb_substr($value, 0, 150);
                }
            }
        }
        $regular = $this->dthLookup('dth-plans', ['provider_id' => $id]);
        if (!is_array($regular['plans'] ?? null)) {
            throw new ScrizaFailure('dth-plans');
        }
        try {
            $offers = $this->dthLookup('dth-roffer', $params);
        } catch (ScrizaFailure $failure) {
            $offers = null;
            $warning = $failure->getMessage();
        }
        $groups = ['DTH' => $this->dthRows($regular['plans'] ?? []),
            'Special Offers' => $this->dthRows($offers['plans'] ?? [])];

        $plans = $this->planRows($groups);
        if (!is_array($offers['plans'] ?? null) || ($offers['plans'] && !in_array('Special Offers', array_column($plans, 'category'), true))) {
            $warning ??= (new ScrizaFailure('dth-roffer'))->getMessage();
        }

        return ($account ? ['account' => $account] : []) + ['operator' => $operator, 'provider_id' => $id, 'circle' => 'DTH',
            'offers_available' => !isset($warning), 'offers_warning' => $warning ?? null, 'plans' => $plans];
    }

    public function balancePaise(): int
    {
        $data = $this->request('telecom/v1/check-balance', [], true);
        $value = $data['balance']['normal_balance'] ?? null;
        // ScrizaPay returns rupees, sometimes grouped as 45,904.7 or 1,23,456.78.
        abort_unless(($data['status'] ?? null) === 'success' && is_scalar($value) && !is_bool($value)
            && preg_match('/^-?(?:\d+|\d{1,3}(?:,\d{3})+|\d{1,2}(?:,\d{2})+,\d{3})(?:\.\d{1,2})?$/D', (string) $value),
            503, 'Balance unavailable.');
        $amount = self::paise(str_replace(',', '', ltrim((string) $value, '-')));
        abort_if($amount === null, 503, 'Balance unavailable.');

        return str_starts_with((string) $value, '-') ? -$amount : $amount;
    }

    private function specialOffers(int $provider, string $number): array
    {
        try {
            $response = Http::withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->withToken(config('utility.token'))->acceptJson()->asJson()
                ->post('https://auth.scrizapay.in/api/plan/v1/r-offer', [
                    'provider_id' => $provider, 'mobile_number' => $number,
                ]);
            $offers = $response->json('plans');
            if ($response->successful() && $response->json('status') === 'success' && is_array($offers)) {
                return $offers;
            }
        } catch (\Illuminate\Http\Client\ConnectionException) {
            // The optional lookup must not block ordinary recharge plans.
        }

        throw new ScrizaFailure('r-offer', isset($response) ? $response->json() : null);
    }

    public function plans(string $number): array
    {
        $lookup = $this->request('plan/v1/find-operator', ['mobile_number' => $number]);
        $d = $lookup['details'] ?? [];
        abort_unless(($lookup['status'] ?? null) === 'success' && is_string($d['provider_name'] ?? null) && is_string($d['state_name'] ?? null) && ctype_digit((string) ($d['provider_id'] ?? '')) && ctype_digit((string) ($d['state_id'] ?? '')), 422, 'Operator unavailable.');
        $data = $this->request('plan/v1/prepaid-plan', ['provider_id' => (string) $d['provider_id'], 'state_id' => (string) $d['state_id']]);
        abort_unless(($data['status'] ?? null) === 'success', 503);
        try {
            $offers = $this->specialOffers((int) $d['provider_id'], $number);
        } catch (ScrizaFailure $failure) {
            $offers = [];
            $warning = $failure->getMessage();
        }
        $data['Special Offers'] = $offers ?? [];
        $plans = $this->planRows($data);
        if ($offers && !in_array('Special Offers', array_column($plans, 'category'), true)) {
            $warning = (new ScrizaFailure('r-offer'))->getMessage();
        }

        return ['operator' => $d['provider_name'], 'provider_id' => (int) $d['provider_id'], 'circle' => $d['state_name'],
            'offers_available' => !isset($warning), 'offers_warning' => $warning ?? null,
            'plans' => $plans];
    }

    private function planRows(array $data): array
    {
        $plans = [];
        foreach ($data as $group => $items) {
            if (! is_array($items)) {
                continue;
            }
            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $amount = self::paise($item['rs'] ?? $item['amount'] ?? null);
                if (! $amount || $amount % 100 || $amount > 1000000) {
                    continue;
                }
                $description = $item['desc'] ?? $item['description'] ?? $item['planname'] ?? $item['plan_name'] ?? '';
                $validity = $item['validity'] ?? '';
                if (is_string($description) && is_scalar($validity)) {
                    $plans[] = ['category' => str_replace('_', ' ', $group), 'amount' => $amount,
                        'description' => $description, 'validity' => (string) $validity];
                }
            }
        }
        abort_if(! $plans, 422, 'No plans available.');

        return $plans;
    }

    public static function paise(mixed $value): ?int
    {
        if (! is_scalar($value) || is_bool($value) || ! preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/D', (string) $value, $m)) {
            return null;
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');
    }

    public function submit(object $order, string $number): array
    {
        if (in_array($order->service ?? null, ['electricity', 'mobile_postpaid'], true)) {
            abort_if(UtilityEnvironment::live() || config('utility.uat_bbps') !== true, 503);
            $params = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($order->bill_details), true, 8, JSON_THROW_ON_ERROR);
            abort_unless($params['optional1'] === $number && $params['provider_id'] === (int) $order->provider_id, 503);

            $response = $this->request('telecom/v1/payment', $params + [
                'amount' => sprintf('%d.%02d', intdiv($order->amount_paise, 100), $order->amount_paise % 100),
                'client_id' => $order->client_id, 'type' => '1', 'environment' => 'UAT',
            ], false, $order);
            RechargeLog::event($order, 'bill-payment.response', [
                'schema' => self::shape($response),
                'vendor_response' => RechargeLog::vendorResponse('bill-payment', $response, $params),
            ]);

            return $response;
        }

        return $this->request('telecom/v1/payment', [
            'number' => $number, 'amount' => (string) intdiv($order->amount_paise, 100), 'provider_id' => $order->provider_id, 'client_id' => $order->client_id, 'environment' => config('utility.environment'),
        ], true, $order);
    }

    // Only for the synchronous HTTPS payment response, never a callback payload.
    public function submissionResult(object $order, string $number, array $response): ?array
    {
        $status = $response['status'] ?? null;
        $id = $response['payid'] ?? null;
        if (!is_string($status) || !(is_string($id) || is_int($id)) || !preg_match('/^[1-9][0-9]{0,63}$/D', (string) $id)) {
            return null;
        }
        foreach (['client_id' => $order->client_id, 'number' => $number, 'provider_id' => $order->provider_id] as $key => $expected) {
            if (array_key_exists($key, $response) && (!is_scalar($response[$key]) || (string) $response[$key] !== (string) $expected)) {
                return null;
            }
        }
        if (array_key_exists('amount', $response) && self::paise($response['amount']) !== (int) $order->amount_paise) {
            return null;
        }
        $state = match (strtolower(trim($status))) {
            'success' => 'success', 'failure', 'failed', 'fail' => 'failed', 'pending' => 'pending', default => null,
        };
        $ref = $response['operator_ref'] ?? '';
        if (!$state || !(is_string($ref) || is_int($ref)) || strlen((string) $ref) > 255) {
            return null;
        }

        return ['status' => $state, 'payid' => (string) $id, 'operator_ref' => (string) $ref ?: null,
            'provider_profit' => self::paise($response['profit'] ?? null) !== null ? $response['profit'] : null];
    }

    public function verify(object $order, string $number): ?array
    {
        $res = $this->request('telecom/v1/check-status', ['client_id' => $order->client_id], true, $order);
        $t = $res['transaction'] ?? [];
        if (($res['status'] ?? null) !== 'success' || ($t['client_id'] ?? null) !== $order->client_id ||
        (string) ($t['number'] ?? '') !== $number || self::paise($t['amount'] ?? null) !== (int) $order->amount_paise ||
        strcasecmp(trim($t['provider'] ?? ''), trim($order->operator)) !== 0 ||
        empty($t['id']) || ($order->payid && (string) $t['id'] !== $order->payid)) {
            return null;
        }
        $status = match (strtolower($t['status'] ?? '')) {
            'success' => 'success','failure' => 'failed','refund failure' => 'review',default => null
        };
        if (! $status) {
            return null;
        }

        return ['status' => $status, 'payid' => (string) $t['id'], 'operator_ref' => $t['txnid'] ?? null, 'provider_profit' => self::paise($t['profit'] ?? null) !== null ? $t['profit'] : null];
    }
}
