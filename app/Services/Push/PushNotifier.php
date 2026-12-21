<?php

namespace App\Services\Push;

use App\Models\NotificationMaster;
use App\Models\PushDeviceToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Phone push for GoerOne customer + partner apps.
 *
 * Every in-app bell notification (NotifyMasterBellIcon::send) for a customer
 * or a store is also pushed to that account's phones, so there is ONE place
 * that decides what a person is told: config/notification_master.php.
 *
 * Never throws and never delays the API response: the push goes out after
 * the DB commit and after the HTTP response has been sent.
 *
 * Sound: "payment_received" (a customer paid the store) plays the payment sound
 * each partner-app phone picked (PushDeviceToken::SOUNDS, default: chime);
 * everything else uses the phone's default sound.
 */
class PushNotifier
{
    /** Android channel ids - created by the apps (same ids in both apps). */
    public const CHANNEL_DEFAULT = 'goerone_default';
    public const CHANNEL_PAYMENTS = 'goerone_payments';

    /** File names in the apps: android/app/src/main/res/raw/payment_received.wav, ios Runner/payment_received.caf */
    public const PAYMENT_SOUND_ANDROID = 'payment_received';
    public const PAYMENT_SOUND_IOS = 'payment_received.caf';

    /** Payload keys the app may use to open the right screen. */
    private const DATA_KEYS = ['ref', 'redemption_id', 'ticket_id', 'ticket_no', 'card_id', 'amount'];   // amount: partner app speaks it (voice alert)

    // ------------------------------------------------------------------ bell -> push

    /** Called right after a bell row is created. */
    public static function afterBell(NotificationMaster $n): void
    {
        try {
            if (!isset(PushDeviceToken::APP_FOR[$n->recipient_type])) return;   // admin / staff: web only
            if (!empty(($n->data ?? [])['by_store']) && $n->recipient_type === 'store') return; // the store did it itself
            if (!app(FcmClient::class)->enabled()) return;

            $id = (int) $n->id;
            DB::afterCommit(fn () => self::later(fn () => self::sendBell($id)));
        } catch (\Throwable $e) {
            Log::warning('[Push] afterBell: ' . $e->getMessage());
        }
    }

    public static function sendBell(int $notificationId): void
    {
        try {
            $n = NotificationMaster::find($notificationId);   // gone = rolled back
            if (!$n) return;
            app(\App\Services\NotifyMasterBellIcon::class)->redactStoreCashback($n);

            $data = is_array($n->data) ? $n->data : [];
            $extra = ['type' => (string) $n->type, 'notification_id' => (string) $n->id, 'action_url' => (string) ($n->action_url ?? '')];
            foreach (self::DATA_KEYS as $k) {
                if (isset($data[$k]) && is_scalar($data[$k])) $extra[$k] = (string) $data[$k];
            }

            // chat messages of one ticket replace each other on the lock screen
            $collapse = ($n->type === 'support_new_message' && isset($data['ticket_id'])) ? 'support-ticket-' . $data['ticket_id'] : null;

            self::toOwners($n->recipient_type, [(int) $n->recipient_id], $n->title, $n->message, $extra,
                payment: $n->type === 'payment_received', collapse: $collapse);
        } catch (\Throwable $e) {
            Log::warning('[Push] sendBell: ' . $e->getMessage());
        }
    }

    // ------------------------------------------------------------------ direct

    /**
     * Push to the devices of many owners (e.g. admin broadcast to stores).
     * @return int devices reached
     */
    public static function toOwners(string $ownerType, array $ownerIds, string $title, string $body, array $data = [], bool $payment = false, ?string $collapse = null, ?string $image = null): int
    {
        $app = PushDeviceToken::APP_FOR[$ownerType] ?? null;
        $fcm = app(FcmClient::class);
        if (!$app || !$ownerIds || !$fcm->enabled()) return 0;

        // token => chosen payment sound (only payment pushes care; others ignore it)
        $withSound = $payment && PushDeviceToken::hasSound();
        $tokens = [];
        foreach (array_chunk(array_values(array_unique($ownerIds)), 1000) as $chunk) {   // big customer lists
            $q = PushDeviceToken::where('owner_type', $ownerType)->where('app', $app)->whereIn('owner_id', $chunk);
            $tokens += $withSound ? $q->pluck('sound', 'token')->all() : array_fill_keys($q->pluck('token')->all(), null);
        }
        if (!$tokens) return 0;

        // one FCM message per sound group (usually just one)
        $groups = [];
        foreach ($tokens as $token => $sound) {
            $groups[isset(PushDeviceToken::SOUNDS[$sound]) ? $sound : 'chime'][] = (string) $token;
        }
        $results = [];
        foreach ($groups as $sound => $list) {
            $results += $fcm->sendMany(self::message($title, $body, $data, $payment, $collapse, $image, $sound), $list);
        }

        $dead = array_keys(array_filter($results, fn ($r) => $r === FcmClient::INVALID_TOKEN));
        $ok = array_keys(array_filter($results, fn ($r) => $r === FcmClient::OK));
        if ($dead) PushDeviceToken::whereIn('token', $dead)->delete();
        if ($ok) PushDeviceToken::whereIn('token', $ok)->update(['last_used_at' => now()]);

        return count($ok);
    }

    /** Run after the HTTP response (or now when there is no response: queue / cron). */
    public static function later(\Closure $fn): void
    {
        if (app()->runningInConsole()) {
            $fn();
            return;
        }
        app()->terminating(function () use ($fn) {
            @set_time_limit(600);   // big customer broadcasts: ~80 phones a second
            try { $fn(); } catch (\Throwable $e) { Log::warning('[Push] ' . $e->getMessage()); }
        });
    }

    /** FCM v1 message (without token). Data values must be strings. */
    public static function message(string $title, string $body, array $data, bool $payment, ?string $collapse = null, ?string $image = null, string $sound = 'chime'): array
    {
        $data = array_map(fn ($v) => (string) $v, array_filter($data, fn ($v) => is_scalar($v)));
        if ($collapse) $data['collapse'] = $collapse;
        [$payChannel, $payAndroid, $payIos] = PushDeviceToken::SOUNDS[$sound] ?? PushDeviceToken::SOUNDS['chime'];
        if ($payment) $data['sound'] = $sound;   // the app uses it for the in-app (foreground) notification

        $msg = [
            'notification' => ['title' => $title, 'body' => $body],
            'data' => (object) $data,
            'android' => [
                'priority' => 'HIGH',
                'notification' => [
                    'channel_id' => $payment ? $payChannel : self::CHANNEL_DEFAULT,
                    'sound' => $payment ? $payAndroid : 'default',
                ],
            ],
            'apns' => [
                'headers' => ['apns-priority' => '10'],
                'payload' => ['aps' => ['sound' => $payment ? $payIos : 'default']],
            ],
        ];
        // voice alert: silent channel, the app speaks the amount instead of a sound file
        if ($payment && $payAndroid === null) unset($msg['android']['notification']['sound']);
        if ($image) {
            // big picture in the tray (Android shows it as is; iOS needs a notification service extension)
            $msg['notification']['image'] = $image;
            $msg['android']['notification']['image'] = $image;
            $msg['apns']['payload']['aps']['mutable-content'] = 1;
            $msg['apns']['fcm_options'] = ['image' => $image];
        }
        if ($collapse) {
            $msg['android']['notification']['tag'] = $collapse;          // replaces the previous one in the tray
            $msg['apns']['headers']['apns-collapse-id'] = $collapse;
        }
        return $msg;
    }
}
