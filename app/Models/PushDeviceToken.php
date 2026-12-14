<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One FCM token of one device (see the push_device_tokens migration). */
class PushDeviceToken extends Model
{
    protected $table = 'push_device_tokens';

    protected $guarded = ['id'];

    protected $casts = [
        'last_used_at' => 'datetime',
    ];

    /** Which app a recipient type uses. */
    public const APP_FOR = [
        'customer' => 'customer',
        'store'    => 'partner',
    ];
}
