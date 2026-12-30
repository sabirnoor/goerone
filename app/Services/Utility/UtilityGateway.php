<?php

namespace App\Services\Utility;

use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class UtilityGateway
{
    const PRODUCT = 'Mobile Recharge';

    public function settings(int $agency): object
    {
        abort_unless(UtilityEnvironment::allows($agency), 503, 'Recharge unavailable for this agency.');
        $settings = DB::table('mst_payments_setting')->where(['AgencyID' => $agency, 'isdefault' => 1])->first();
        abort_unless($settings && in_array((string) $settings->ActivePG, ['2', '4'], true) && filled($settings->KeyID) && filled($settings->KeySecret), 503, 'Payment gateway unavailable.');

        return $settings;
    }

    private function cashfree(object $s)
    {
        return Http::timeout(12)->withoutRedirecting()->baseUrl(UtilityEnvironment::live() ? 'https://api.cashfree.com/pg' : 'https://sandbox.cashfree.com/pg')
            ->withHeaders(['x-api-version' => '2025-01-01', 'x-client-id' => $s->KeyID, 'x-client-secret' => $s->KeySecret]);
    }

    public function open(object $o, User $u, object $s): array
    {
        $id = $o->gateway_txnid;
        $amount = UtilityFunding::decimal(UtilityFunding::online($o));
        $phone = substr(preg_replace('/\D/', '', (string) $u->mobile), -10);
        $email = (string) $u->email;
        $name = trim((string) ($u->fname ?: $u->name ?: 'Member'));
        abort_unless(preg_match('/^[6-9]\d{9}$/D', $phone) && filter_var($email, FILTER_VALIDATE_EMAIL) && ! str_contains($name.$email, '|'), 422, 'Check your account phone and email.');
        $tags = ['udf1' => $o->client_id, 'udf2' => '6', 'udf3' => 'GoerOne', 'udf4' => (string) $u->id, 'udf5' => (string) $u->AgencyID, 'udf6' => 'INR'];
        try {
            if ((int) $o->gateway === 2) {
                $body = [
                    'order_id' => $id, 'order_amount' => $amount, 'order_currency' => 'INR',
                    'customer_details' => ['customer_id' => (string) $u->id, 'customer_phone' => $phone, 'customer_email' => $email, 'customer_name' => $name],
                    'order_tags' => $tags + ['productinfo' => self::PRODUCT]];
                // Cashfree requires a JSON number. Preserve the exact server-computed paise.
                $json = str_replace('"order_amount":"'.$amount.'"', '"order_amount":'.$amount, json_encode($body, JSON_THROW_ON_ERROR));
                $res = RechargeLog::exchange($o, 'cashfree.orders', $body, fn () =>
                    $this->cashfree($s)->withBody($json, 'application/json')->post('orders'));
                $key = $res->successful() && $res->json('order_id') === $id ? $res->json('payment_session_id') : null;
            } else {
                $return = rtrim(config('app.url'), '/').'/api/webhook/secureservereasebuzz';
                $body = ['key' => $s->KeyID, 'txnid' => $id, 'amount' => $amount, 'productinfo' => self::PRODUCT, 'firstname' => $name, 'email' => $email] + $tags + ['udf7' => '', 'udf8' => '', 'udf9' => '', 'udf10' => ''];
                $body['hash'] = hash('sha512', implode('|', $body).'|'.$s->KeySecret);
                $base = UtilityEnvironment::live() ? 'https://pay.easebuzz.in' : 'https://testpay.easebuzz.in';
                $res = RechargeLog::exchange($o, 'easebuzz.initiateLink', $body, fn () =>
                    Http::asForm()->timeout(12)->withoutRedirecting()->post($base.'/payment/initiateLink', $body + ['phone' => $phone, 'surl' => $return, 'furl' => $return]));
                $key = $res->successful() && (int) $res->json('status') === 1 ? $res->json('data') : null;
            }
        } catch (ConnectionException) {
            abort(503, 'Gateway unavailable.');
        }
        abort_unless(is_string($key) && $key !== '', 503, 'Checkout unavailable.');

        $mode = (int) $o->gateway === 2
            ? (UtilityEnvironment::live() ? 'production' : 'sandbox')
            : (UtilityEnvironment::live() ? 'prod' : 'test');

        return ['gateway' => (int) $o->gateway, 'mode' => $mode, 'session' => $key, 'reference' => $o->client_id];
    }

    public function verified(object $o): ?string
    {
        $s = $this->settings($o->AgencyID);
        if ((int) $s->ActivePG !== (int) $o->gateway) {
            return null;
        }
        $id = $o->gateway_txnid;
        try {
            if ((int) $o->gateway === 2) {
                $res = RechargeLog::exchange($o, 'cashfree.payments', ['order_id' => $id], fn () =>
                    $this->cashfree($s)->get('orders/'.$id.'/payments'));
                if (! $res->successful() || ! is_array($res->json())) {
                    return null;
                }
                foreach ($res->json() as $p) {
                    if (($p['order_id'] ?? null) === $id && ($p['payment_status'] ?? null) === 'SUCCESS' && ($p['payment_currency'] ?? null) === 'INR'
                    && ScrizaPay::paise($p['payment_amount'] ?? null) === UtilityFunding::online($o) && ! empty($p['cf_payment_id'])) {
                        return (string) $p['cf_payment_id'];
                    }
                }

                return null;
            }
            $base = UtilityEnvironment::live() ? 'https://dashboard.easebuzz.in' : 'https://testdashboard.easebuzz.in';
            $res = RechargeLog::exchange($o, 'easebuzz.retrieve', ['txnid' => $id], fn () =>
                Http::asForm()->timeout(12)->withoutRedirecting()->post($base.'/transaction/v2/retrieve', [
                    'key' => $s->KeyID, 'txnid' => $id, 'hash' => hash('sha512', implode('|', [$s->KeyID, $id, $s->KeySecret]))]));
            if (! $res->successful() || (int) $res->json('status') !== 1) {
                return null;
            }
            $data = $res->json('msg') ?? $res->json('data');
            $p = $data[0] ?? $data;
            if (($p['txnid'] ?? null) === $id && ($p['status'] ?? null) === 'success' && ($p['productinfo'] ?? null) === self::PRODUCT
            && ($p['udf1'] ?? null) === $o->client_id && ($p['udf6'] ?? null) === 'INR' && ($p['currency'] ?? 'INR') === 'INR'
            && ScrizaPay::paise($p['amount'] ?? null) === UtilityFunding::online($o) && ! empty($p['easepayid'])) {
                return (string) $p['easepayid'];
            }
        } catch (ConnectionException) {
            return null;
        }

        return null;
    }
}
