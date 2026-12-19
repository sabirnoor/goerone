<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

final class CustomerOtpService
{
    public function __construct(private OzilConnectOtpService $provider) {}

    public function isTestMobile(string $mobile): bool
    {
        $settings = config('services.customer_test_otp');

        return app()->environment('local', 'testing')
            && ($settings['enabled'] ?? false) === true
            && preg_match('/^[0-9]{10}$/D', $mobile)
            && $mobile === ($settings['mobile'] ?? null)
            && preg_match('/^[0-9]{6}$/D', $settings['code'] ?? '');
    }

    private function key(int $agency, string $mobile): string
    {
        return 'customer-otp:'.hash_hmac('sha256', "$agency|$mobile", config('app.key'));
    }

    public function generate(int $agency, string $mobile): array
    {
        if (! $this->isTestMobile($mobile)) {
            return $this->provider->generate($mobile);
        }

        $id = random_int(10000000, 99999999);
        $saved = Cache::store('file')->put($this->key($agency, $mobile), $id, 300);

        return ['success' => $saved, 'request_id' => $id, 'message' => $saved ? 'OTP generated successfully' : 'Unable to start verification'];
    }

    public function verify(int $agency, string $mobile, string $otp): bool
    {
        if (! $this->isTestMobile($mobile)) {
            return $this->provider->verify($mobile, $otp);
        }

        $key = $this->key($agency, $mobile);
        $cache = Cache::store('file');

        return (bool) $cache->lock($key.':lock', 5)->get(function () use ($cache, $key, $otp) {
            return hash_equals(config('services.customer_test_otp.code'), $otp)
                && $cache->pull($key) !== null;
        });
    }
}
