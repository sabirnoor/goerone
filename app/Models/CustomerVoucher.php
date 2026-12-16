<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class CustomerVoucher extends Model
{
    protected $fillable = [
        'voucher_code',
        'voucher_order_id',
        'voucher_order_item_id',
        'customer_id',
        'voucher_id',
        'AgencyID',
        'valid_from',
        'valid_to',
        'status',
        'used_at',
        'used_ref',
        // welcome vouchers
        'face_value',
        'funded_by',
        'issue_ref',
    ];

    protected $casts = ['used_at' => 'datetime'];

    public function customer()
    {
        return $this->belongsTo(User::class, 'customer_id')->without('details', 'agency', 'symbal');
    }

    public function order()
    {
        return $this->belongsTo(VoucherOrder::class, 'voucher_order_id');
    }

    public function voucher()
    {
        return $this->belongsTo(Vouchers::class, 'voucher_id')->with([
            'store:id,store_name,address,phone',
            'welcomeStores' => fn ($q) => $q->select('stores.id', 'stores.store_name'),
        ]);
    }

    public function requiredServiceId(): ?int
    {
        $snapshot = $this->orderItem?->voucher_snapshot ?? [];

        return array_key_exists('service_id', $snapshot)
            ? $snapshot['service_id']
            : $this->voucher?->service_id;
    }

    public function orderItem()
    {
        return $this->belongsTo(VoucherOrderItem::class, 'voucher_order_item_id')->with('voucher');
    }

    /** Codes this customer can still redeem right now */
    public function scopeRedeemable(Builder $q, int $customerId): Builder
    {
        return $q->where('customer_id', $customerId)
            ->where('status', 'active')
            ->where(fn ($w) => $w->whereNull('valid_from')->orWhereDate('valid_from', '<=', today()))
            ->where(fn ($w) => $w->whereNull('valid_to')->orWhereDate('valid_to', '>=', today()));
    }

    /** What this code is worth: issued snapshot, else the price it was bought at */
    public function faceValue(): float
    {
        return round((float) ($this->face_value ?? $this->orderItem?->unit_price ?? $this->voucher?->voucher_price ?? 0), 2);
    }

    public function isExpired(): bool
    {
        return $this->valid_to && Carbon::parse($this->valid_to)->endOfDay()->isPast();
    }

    /** 'active' becomes 'expired' automatically once valid_to has passed */
    public function getEffectiveStatusAttribute(): string
    {
        if (
            $this->status === 'active'
            && $this->valid_to
            && Carbon::parse($this->valid_to)->endOfDay()->isPast()
        ) {
            return 'expired';
        }

        return $this->status;
    }
}
