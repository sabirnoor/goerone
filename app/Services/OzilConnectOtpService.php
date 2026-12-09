<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Common OTP generate / verify through OzilConnect.
 * Used by GoerOneAuthController and StoreAuthController.
 *
 * Base URL : OZILCONNECT_API_URL  (config services.ozilconnect.url)
 * Auth     : OZILCONNECT_API_KEY  (config services.ozilconnect.key) sent as Bearer token
 */
class OzilConnectOtpService
{
    // Appended to OZILCONNECT_API_URL. Both are empty because the base URL is used as-is for now;
    // if verify lives on a different path later (e.g. '/verify'), only change it here.
    private const GENERATE_PATH = '/sms/sendotp';
    private const VERIFY_PATH = '/sms/verifyotp';

    /**
     * @return array{success: bool, request_id: int|null, message: string}
     */
    public function generate(string $phone, string $purpose = 'otp'): array
    {
        return $this->call(self::GENERATE_PATH, [
            'phone' => $phone,
            'purpose' => $purpose,
        ]);
    }

    public function verify(string $phone, string $otp): bool
    {
        $result = $this->call(self::VERIFY_PATH, [
            'phone' => $phone,
            'otp' => $otp,
        ]);

        return $result['success'];
    }

    private function call(string $path, array $payload): array
    {
        $baseUrl = config('services.ozilconnect.url');
        $apiKey = config('services.ozilconnect.key');

        if (empty($baseUrl) || empty($apiKey)) {
            Log::error('OzilConnect OTP: OZILCONNECT_API_URL / OZILCONNECT_API_KEY missing in env');
            return $this->result(false, null, 'OTP service is not configured.');
        }

        try {
            $response = Http::withToken($apiKey)
                ->acceptJson()
                ->asJson()
                ->timeout(15)
                ->post(rtrim($baseUrl, '/') . $path, $payload);

            $json = $response->json() ?? [];

            $success = $response->successful() && (bool) data_get($json, 'status.success', false);

            if (!$success) {
                Log::warning('OzilConnect OTP failed', [
                    'http' => $response->status(),
                    'phone' => $payload['phone'] ?? null,
                    'message' => $json['message'] ?? null,
                ]);
            }

            return $this->result(
                $success,
                $json['request_id'] ?? null,
                $json['message'] ?? ($success ? 'Success' : 'OTP request failed')
            );
        } catch (\Throwable $e) {
            Log::error('OzilConnect OTP exception', ['error' => $e->getMessage()]);
            return $this->result(false, null, 'Unable to reach OTP service. Please try again.');
        }
    }

    private function result(bool $success, $requestId, string $message): array
    {
        return [
            'success' => $success,
            'request_id' => $requestId,
            'message' => $message,
        ];
    }
}