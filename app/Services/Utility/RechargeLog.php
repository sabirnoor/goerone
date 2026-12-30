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
        ] + $details);
    }

    // Never pass headers, URLs, free-text messages, customer details or session credentials.
    public static function write(string $event, array $context): void
    {
        try {
            Log::channel('recharge')->info($event, $context);
        } catch (\Throwable) {
            // A logging failure must not interrupt a financial transition.
            error_log('Recharge audit channel unavailable');
        }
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
        self::event($o, $operation.'.response', [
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
