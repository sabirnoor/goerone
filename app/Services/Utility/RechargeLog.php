<?php

namespace App\Services\Utility;

use Illuminate\Support\Facades\Log;

final class RechargeLog
{
    public static function event(object $o, string $event, array $details = []): void
    {
        self::write($event, [
            'client_id' => $o->client_id, 'agency_id' => $o->AgencyID, 'customer_id' => $o->customer_id,
            'txnid' => $o->gateway_txnid, 'gateway' => $o->gateway, 'amount_paise' => $o->amount_paise,
            'wallet_paise' => $o->wallet_paise, 'reward_paise' => $o->reward_paise,
            'online_paise' => UtilityFunding::online($o),
        ] + $details, $o->service ?? 'mobile_prepaid');
    }

    // Never pass headers, URLs, unfiltered messages, customer details or session credentials.
    public static function write(string $event, array $context, string $service = 'mobile_prepaid'): void
    {
        try {
            $channel = match ($service) {
                'mobile_postpaid' => 'recharge_postpaid',
                'dth', 'electricity' => $service,
                default => 'recharge',
            };
            Log::channel($channel)->info($event, $context);
        } catch (\Throwable) {
            // A logging failure must not interrupt a financial transition.
            error_log('Recharge audit channel unavailable');
        }
    }

    // Only public biller metadata and filtered diagnostic text belong in UAT logs.
    public static function vendorResponse(string $operation, array $data, array $params): array
    {
        if (config('utility.environment') !== 'UAT') {
            return [];
        }
        $private = array_filter(array_map('strval', array_filter([
            config('utility.token'), $params['number'] ?? null, $params['optional1'] ?? null,
            $params['optional2'] ?? null, $params['optional3'] ?? null, $params['optional4'] ?? null,
            $data['customerName'] ?? null, $data['customer_name'] ?? null, $data['tel'] ?? null,
        ], 'is_scalar')), 'strlen');
        $safe = [];
        foreach (['status', 'code', 'error_code', 'response_code', 'is_validation'] as $key) {
            $value = $data[$key] ?? null;
            if (is_scalar($value) && preg_match('/^(?:[A-Za-z_ -]{1,32}|[A-Za-z_-]{0,10}\d{1,4})$/D', (string) $value)
                && !in_array((string) $value, $private, true)) {
                $safe[$key] = $value;
            }
        }
        foreach (['message', 'msg', 'error'] as $key) {
            if (!is_string($data[$key] ?? null)) {
                continue;
            }
            $text = str_ireplace($private, '[redacted]', $data[$key]);
            $text = preg_replace('~https?://\S+|\S+@\S+|[\x00-\x1f\x7f]+~i', ' ', $text);
            $text = preg_replace('/\b(?:bearer|token|password|otp|secret|signature|api[_ -]?key|customer[_ ]?name|address)\b.*$/i', '[redacted]', $text);
            $text = preg_replace('/\b(?:[a-z]*\d[\w-]{3,}|[a-zA-Z0-9_-]{28,})\b|(?:\d[ .-]*){5,}/i', '[redacted]', $text);
            $safe[$key] = mb_substr(trim($text), 0, 300);
        }
        if ($operation === 'provider-validation') {
            foreach (['params' => ['name', 'placeholder', 'dataType', 'isOptional', 'minLength', 'maxLength', 'regEx', 'visibility'],
                'payment_modes' => ['mode']] as $group => $keys) {
                if (!is_array($data[$group] ?? null)) {
                    continue;
                }
                foreach (array_slice($data[$group], 0, 12) as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $fields = [];
                    foreach ($keys as $key) {
                        $value = $row[$key] ?? null;
                        if (is_string($value)) {
                            $value = mb_substr(str_ireplace($private, '[redacted]', $value), 0, 200);
                            if ($key !== 'regEx') {
                                $value = preg_replace('~\d{5,}|\S+@\S+|https?://\S+~i', '[redacted]', $value);
                            }
                        }
                        if (is_scalar($value) || $value === null && array_key_exists($key, $row)) {
                            $fields[$key] = $value;
                        }
                    }
                    $safe[$group][] = $fields;
                }
            }
        }

        return $safe;
    }

    public static function exchange(object $o, string $operation, array $payload, callable $send)
    {
        $attempt = bin2hex(random_bytes(8));
        self::event($o, $operation.'.request', ['attempt' => $attempt, 'payload' => self::fields($payload)]);
        try {
            $response = $send();
        } catch (\Throwable $e) {
            self::event($o, $operation.'.error', ['attempt' => $attempt, 'exception' => get_class($e)]);
            throw $e;
        }
        $data = $response->json();
        $data = is_array($data) ? $data : [];
        $records = $data['transaction'] ?? $data['msg'] ?? $data['data'] ?? $data;
        $records = is_array($records) ? $records : [];
        $diagnostics = [];
        if (str_starts_with($operation, 'scriza.') && config('utility.environment') === 'UAT') {
            $diagnostics['vendor_response'] = self::vendorResponse($operation, $data, $payload);
        }
        self::event($o, $operation.'.response', $diagnostics + [
            'attempt' => $attempt, 'http_status' => $response->status(), 'payload' => self::fields($data),
            'transactions' => array_map([self::class, 'fields'], array_slice(array_is_list($records) ? $records : [$records], 0, 10)),
        ]);

        return $response;
    }

    private static function fields(mixed $data): array
    {
        if (!is_array($data)) {
            return [];
        }
        $keys = ['status','id','payid','client_id','operator_ref','provider_id','amount','environment','profit',
            'order_id','order_amount','order_currency','order_status','payment_status','payment_currency',
            'payment_amount','cf_payment_id','txnid','easepayid','productinfo','currency','udf1','code'];
        $safe = array_intersect_key($data, array_flip($keys));

        return array_filter($safe, fn ($v) => is_scalar($v) && preg_match('/^[a-zA-Z0-9_.: -]{1,80}$/D', (string) $v));
    }
}
