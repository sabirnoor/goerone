<?php

namespace App\Services\Utility;

use Illuminate\Support\Facades\Http;

final class ScrizaPay
{
    public function enabled(): bool
    {
        return UtilityEnvironment::enabled();
    }

    private function request(string $path, array $params, bool $get = false, ?object $order = null): array
    {
        abort_unless($this->enabled(), 503);
        $params['api_token'] = config('utility.token');
        $http = Http::baseUrl('https://auth.scrizapay.in/api/')->withoutRedirecting()->connectTimeout(4)->timeout(15)->acceptJson();
        try {
            $send = fn () => $get ? $http->get($path, $params) : $http->asMultipart()->post($path, $params);
            $res = $order ? RechargeLog::exchange($order, 'scriza.'.$path, $params, $send) : $send();
            if ($res->successful() && is_array($res->json())) {
                return $res->json();
            }
        } catch (\Throwable) {
            // Transport exceptions can contain the provider token and subscriber.
        }
        abort(503, 'Provider unavailable.');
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

    private function specialOffers(int $provider, string $number): ?array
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

        return null;
    }

    public function plans(string $number): array
    {
        $lookup = $this->request('plan/v1/find-operator', ['mobile_number' => $number]);
        $d = $lookup['details'] ?? [];
        abort_unless(($lookup['status'] ?? null) === 'success' && is_string($d['provider_name'] ?? null) && is_string($d['state_name'] ?? null) && ctype_digit((string) ($d['provider_id'] ?? '')) && ctype_digit((string) ($d['state_id'] ?? '')), 422, 'Operator unavailable.');
        $data = $this->request('plan/v1/prepaid-plan', ['provider_id' => (string) $d['provider_id'], 'state_id' => (string) $d['state_id']]);
        abort_unless(($data['status'] ?? null) === 'success', 503);
        $offers = $this->specialOffers((int) $d['provider_id'], $number);
        $data['Special Offers'] = $offers ?? [];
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
                $description = $item['desc'] ?? $item['description'] ?? '';
                $validity = $item['validity'] ?? '';
                if (is_string($description) && is_scalar($validity)) {
                    $plans[] = ['category' => str_replace('_', ' ', $group), 'amount' => $amount,
                        'description' => $description, 'validity' => (string) $validity];
                }
            }
        }
        abort_if(! $plans, 422, 'No plans available.');

        return ['operator' => $d['provider_name'], 'provider_id' => (int) $d['provider_id'], 'circle' => $d['state_name'],
            'offers_available' => $offers !== null && (!$offers || in_array('Special Offers', array_column($plans, 'category'), true)),
            'plans' => $plans];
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
