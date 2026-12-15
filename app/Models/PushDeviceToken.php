<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/** One FCM token of one device (see the push_device_tokens migration). */
class PushDeviceToken extends Model
{
    protected $table = 'push_device_tokens';

    protected $guarded = ['id'];

    protected $casts = [
        'last_used_at' => 'datetime',
    ];

    /**
     * Payment sounds a partner-app phone can choose (column `sound`; null = chime).
     * key => [android channel id, android raw sound, iOS sound file]. The app creates
     * one channel per sound (Android cannot change a channel's sound later).
     */
    public const SOUNDS = [
        'chime'   => ['goerone_payments',    'payment_received', 'payment_received.caf'],
        'cash'    => ['goerone_pay_cash',    'pay_cash',         'pay_cash.caf'],
        'coins'   => ['goerone_pay_coins',   'pay_coins',        'pay_coins.caf'],
        'bell'    => ['goerone_pay_bell',    'pay_bell',         'pay_bell.caf'],
        'default' => ['goerone_pay_default', 'default',          'default'],
    ];

    /** False until the `sound` column is added on this server (push keeps working without it). */
    public static function hasSound(): bool
    {
        static $has = null;
        try {
            return $has ??= Schema::hasColumn('push_device_tokens', 'sound');
        } catch (\Throwable $e) {
            return $has = false;
        }
    }

    /** Which app a recipient type uses. */
    public const APP_FOR = [
        'customer' => 'customer',
        'store'    => 'partner',
    ];
}
