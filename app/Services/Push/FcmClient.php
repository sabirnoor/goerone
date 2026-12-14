<?php

namespace App\Services\Push;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Firebase Cloud Messaging HTTP v1, no SDK.
 *
 * Needs the Firebase service-account JSON (Firebase console > Project settings >
 * Service accounts > Generate new private key), stored OUTSIDE public/, e.g.
 *   storage/app/firebase/service-account.json
 * and FIREBASE_CREDENTIALS=/full/path/to/that/file in .env.
 *
 * Without it, push is simply off (enabled() = false) - nothing else changes.
 */
class FcmClient
{
    public const OK = 'ok';
    public const INVALID_TOKEN = 'invalid';   // token is dead: delete it
    public const FAILED = 'failed';           // try again next time

    private ?array $account = null;

    public function enabled(): bool
    {
        return $this->account() !== null;
    }

    /**
     * Send one message to many tokens, $concurrency requests at a time.
     *
     * @param  array  $message  FCM "message" object WITHOUT the token
     * @param  string[]  $tokens
     * @return array<string, string>  token => OK | INVALID_TOKEN | FAILED
     */
    public function sendMany(array $message, array $tokens, int $concurrency = 25): array
    {
        $tokens = array_values(array_unique(array_filter($tokens)));
        $results = [];
        if (!$tokens || !($account = $this->account())) {
            return array_fill_keys($tokens, self::FAILED);
        }

        $accessToken = $this->accessToken($account);
        if (!$accessToken) {
            return array_fill_keys($tokens, self::FAILED);
        }

        $url = 'https://fcm.googleapis.com/v1/projects/' . $account['project_id'] . '/messages:send';

        foreach (array_chunk($tokens, max(1, $concurrency)) as $chunk) {
            try {
                $responses = Http::pool(fn (Pool $pool) => array_map(
                    fn ($token) => $pool->as($token)
                        ->withToken($accessToken)
                        ->timeout(8)
                        ->connectTimeout(4)
                        ->post($url, ['message' => $message + ['token' => $token]]),
                    $chunk
                ));
            } catch (\Throwable $e) {
                Log::warning('[FCM] pool failed: ' . $e->getMessage());
                foreach ($chunk as $token) $results[$token] = self::FAILED;
                continue;
            }

            foreach ($chunk as $token) {
                $results[$token] = $this->classify($responses[$token] ?? null);
            }
        }

        return $results;
    }

    private function classify($response): string
    {
        if (!$response instanceof Response) {
            return self::FAILED;                       // connection error
        }
        if ($response->successful()) {
            return self::OK;
        }

        $error = $response->json('error') ?? [];
        $codes = [$error['status'] ?? ''];
        foreach (($error['details'] ?? []) as $d) {
            $codes[] = $d['errorCode'] ?? '';
        }
        // UNREGISTERED: app uninstalled / token rotated. INVALID_ARGUMENT on a
        // well-formed message means the token itself is malformed.
        if (array_intersect($codes, ['UNREGISTERED', 'NOT_FOUND']) ||
            ($response->status() === 400 && in_array('INVALID_ARGUMENT', $codes, true))) {
            return self::INVALID_TOKEN;
        }

        Log::warning('[FCM] send failed', ['http' => $response->status(), 'error' => $error['message'] ?? null]);
        return self::FAILED;
    }

    /** Service-account JSON, or null when not configured / unreadable. */
    private function account(): ?array
    {
        if ($this->account !== null) {
            return $this->account ?: null;
        }
        $path = config('services.fcm.credentials');
        $json = ($path && is_readable($path)) ? json_decode((string) file_get_contents($path), true) : null;
        $ok = is_array($json) && !empty($json['client_email']) && !empty($json['private_key']) && !empty($json['project_id']);
        $this->account = $ok ? $json : [];
        return $ok ? $json : null;
    }

    /** OAuth2 access token from a signed JWT, cached ~55 minutes. */
    private function accessToken(array $account): ?string
    {
        $key = 'fcm_access_token:' . md5($account['client_email']);

        try {
            if ($cached = Cache::get($key)) {
                return $cached;
            }

            $now = time();
            $tokenUri = $account['token_uri'] ?? 'https://oauth2.googleapis.com/token';
            $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $unsigned = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64(json_encode([
                'iss'   => $account['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud'   => $tokenUri,
                'iat'   => $now,
                'exp'   => $now + 3600,
            ]));
            if (!openssl_sign($unsigned, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
                Log::error('[FCM] could not sign JWT (check the private key)');
                return null;
            }

            $res = Http::asForm()->timeout(10)->post($tokenUri, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $unsigned . '.' . $b64($signature),
            ]);
            $token = $res->json('access_token');
            if (!$token) {
                Log::error('[FCM] OAuth token request failed', ['http' => $res->status(), 'error' => $res->json('error_description') ?? $res->json('error')]);
                return null;
            }

            Cache::put($key, $token, now()->addMinutes(55));
            return $token;
        } catch (\Throwable $e) {
            Log::error('[FCM] access token: ' . $e->getMessage());
            return null;
        }
    }
}
