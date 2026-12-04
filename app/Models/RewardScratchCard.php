<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RewardScratchCard extends Model
{
    protected $table = 'reward_scratch_cards';

    protected $fillable = [
        'AgencyID',
        'UserSysId',
        'reward_wallet_temp_id',
        'customer_id',
        'redemption_id',
        'ReferenceNo',
        'amount',
        'status',
        'available_at',
        'expires_at',
        'scratched_at',
        'credited_at',
        'reward_ledger_id',
        'reminder_sent_at',
    ];

    protected $casts = [
        'amount'           => 'decimal:2',
        'available_at'     => 'datetime',
        'expires_at'       => 'datetime',
        'scratched_at'     => 'datetime',
        'credited_at'      => 'datetime',
        'reminder_sent_at' => 'datetime',
    ];

    // The amount must never leave the server while a card is unscratched, so it is hidden from
    // every toArray()/toJson() by default. Customer responses are built with toCustomerArray().
    protected $hidden = ['amount', 'AgencyID', 'UserSysId', 'reward_wallet_temp_id', 'reward_ledger_id'];

    const STATUS_PENDING   = 'pending';
    const STATUS_SCRATCHED = 'scratched';
    const STATUS_EXPIRED   = 'expired';
    const STATUS_CANCELLED = 'cancelled';

    public function walletTemp()
    {
        return $this->belongsTo(RewardWalletTemp::class, 'reward_wallet_temp_id');
    }

    /* ---------------------------------------------------------------- scopes */

    public function scopePending($query)
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    /** Pending cards whose time is up - what the expire command picks up. */
    public function scopeDueForExpiry($query)
    {
        return $query->where('status', self::STATUS_PENDING)->where('expires_at', '<=', now());
    }

    /* ---------------------------------------------------------------- helpers */

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->lte(now());
    }

    /** Pending cards past expires_at count as expired even before the scheduler has run. */
    public function effectiveStatus(): string
    {
        if ($this->status === self::STATUS_PENDING && $this->isExpired()) {
            return self::STATUS_EXPIRED;
        }
        return $this->status;
    }

    public function secondsRemaining(): int
    {
        if ($this->effectiveStatus() !== self::STATUS_PENDING) {
            return 0;
        }
        return max(0, now()->diffInSeconds($this->expires_at, false));
    }

    /**
     * The only shape that goes to the customer app.
     * `amount` is included for scratched cards only.
     */
    public function toCustomerArray(): array
    {
        $status = $this->effectiveStatus();

        $row = [
            'id'                => $this->id,
            'reference_no'      => $this->ReferenceNo,
            'redemption_id'     => $this->redemption_id,
            'status'            => $status,
            'available_at'      => optional($this->available_at)->toDateTimeString(),
            'expires_at'        => optional($this->expires_at)->toDateTimeString(),
            'seconds_remaining' => $this->secondsRemaining(),
            'scratched_at'      => optional($this->scratched_at)->toDateTimeString(),
            'credited_at'       => optional($this->credited_at)->toDateTimeString(),
        ];

        if ($status === self::STATUS_SCRATCHED) {
            $row['amount'] = (string) $this->getRawOriginal('amount');
        }

        return $row;
    }
}