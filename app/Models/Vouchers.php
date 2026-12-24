<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Vouchers extends Model
{
    use HasFactory;

    public function serviceMaster()
    {
        return $this->belongsTo(ServiceMaster::class, 'service_id');
    }

    protected $table = 'vouchers';

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'service_id',
        'voucher_name',
        'voucher_price',
        'AgencyID',
        'UserSysId',
        'store_id',
        'created_by_store',
        'no_of_voucher',
        'customer_type',
        'discount_type',
        'discount_value',
        'max_discount_value',
        'gtcoin_required',
        'required_value',
        'valid_from',
        'valid_to',
        'is_active',
        'terms_condition',
        'redemption_type',
        'customer_share',
        'owner_share',
        'min_purchase_value',
        'approval_status',
        'reject_reason',
        'reviewed_by',
        'reviewed_at',
        'discount_source',
        'comission_type',
        'comission_value',
        'is_welcome',
    ];

    protected $casts = [
        'voucher_price' => 'decimal:2',
        'discount_value' => 'decimal:2',
        'max_discount_value' => 'decimal:2',
        'min_purchase_value' => 'decimal:2',
        'required_value' => 'decimal:2',
        'customer_share' => 'decimal:2',
        'owner_share' => 'decimal:2',
        'comission_value' => 'decimal:2',
    ];

    /**
     * Relationships
     */
    /** Stores a welcome voucher is limited to; empty = universal (every store) */
    public function welcomeStores()
    {
        return $this->belongsToMany(Store::class, 'voucher_stores', 'voucher_id', 'store_id');
    }

    /**
     * Limit a query that joins `vouchers` to codes usable at this store:
     * the store's own vouchers, universal welcome vouchers, or welcome vouchers that list the store.
     */
    public static function usableAtStore($query, $storeId)
    {
        $has = fn ($s) => $s->select(DB::raw(1))->from('voucher_stores')->whereColumn('voucher_stores.voucher_id', 'vouchers.id');

        return $query->where(fn ($w) => $w->where('vouchers.store_id', $storeId)
            ->orWhere(fn ($x) => $x->where('vouchers.is_welcome', 1)
                ->where(fn ($y) => $y->whereNotExists($has)
                    ->orWhereExists(fn ($s) => $has($s)->where('voucher_stores.store_id', $storeId)))));
    }

    public function store()
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    /** Vouchers that can be sold on the portal right now */
    public function scopePurchasable(Builder $q): Builder
    {
        return $q->where('is_active', 1)
            ->where('is_welcome', 0)
            ->where(fn ($w) => $w->whereNull('valid_to')->orWhereDate('valid_to', '>=', today()))
            ->where(fn ($w) => $w->whereNull('no_of_voucher')
                ->orWhere('no_of_voucher', 0)
                ->orWhereColumn('sold_count', '<', 'no_of_voucher'));
    }

    public function isUnlimited(): bool
    {
        return empty($this->no_of_voucher);
    }

    /** null = unlimited */
    public function remainingStock(): ?int
    {
        return $this->isUnlimited() ? null : max(0, (int) $this->no_of_voucher - (int) $this->sold_count);
    }

    public function isPurchasable(): bool
    {
        if (! $this->is_active || $this->is_welcome) {
            return false;
        }
        if ($this->valid_to && \Illuminate\Support\Carbon::parse($this->valid_to)->endOfDay()->isPast()) {
            return false;
        }
        $remaining = $this->remainingStock();

        return $remaining === null || $remaining > 0;
    }

    public function agency()
    {
        return $this->belongsTo(User::class, 'AgencyID');
    }

    protected static function withMemberships($paginator, $userMembershipAmount = null)
    {
        $rows = DB::table('voucher_memberships as vm')
            ->join('loyalty_program as lp', 'lp.program_id', '=', 'vm.program_id')
            ->whereIn('vm.voucher_id', $paginator->getCollection()->pluck('id'))
            ->when($userMembershipAmount !== null,
                function ($query) use ($userMembershipAmount) {
                    $query->where('lp.membership_amount', '>=', $userMembershipAmount);
                }
            )
            ->get(['vm.voucher_id', 'vm.program_id', 'lp.program_name', 'lp.membership_amount'])
            ->groupBy('voucher_id');

        $paginator->getCollection()->transform(function ($voucher) use ($rows) {
            $memberships = $rows->get($voucher->id, collect());

            $voucher->memberships = $memberships
                ->pluck('program_id')
                ->unique()
                ->map(fn ($id) => (int) $id)
                ->values();

            $voucher->membership_names = $memberships
                ->pluck('program_name')
                ->unique()
                ->implode(', ');

            return $voucher;
        });

        return $paginator;
    }

    /** Attach memberships (ids) / membership_names to each voucher of a paginated result */
    // protected static function withMemberships($paginator)
    // {
    //     $rows = DB::table('voucher_memberships as vm')
    //         ->join('loyalty_program as lp', 'lp.program_id', '=', 'vm.program_id')
    //         ->whereIn('vm.voucher_id', $paginator->getCollection()->pluck('id'))
    //         ->get(['vm.voucher_id', 'vm.program_id', 'lp.program_name'])
    //         ->groupBy('voucher_id');

    //     $paginator->getCollection()->transform(function ($v) use ($rows) {
    //         $m = $rows->get($v->id, collect());
    //         $v->memberships = $m->pluck('program_id')->map(fn($i) => (int) $i)->values();
    //         $v->membership_names = $m->pluck('program_name')->implode(', ');
    //         return $v;
    //     });

    //     return $paginator;
    // }

    /** Adds welcome_stores (id + name) to each welcome voucher; empty = universal */
    protected static function withWelcomeStores($paginator)
    {
        $ids = $paginator->getCollection()->where('is_welcome', 1)->pluck('id');
        $rows = $ids->isEmpty() ? collect() : DB::table('voucher_stores as vs')
            ->join('stores as s', 's.id', '=', 'vs.store_id')
            ->whereIn('vs.voucher_id', $ids)
            ->get(['vs.voucher_id', 's.id', 's.store_name'])
            ->groupBy('voucher_id');

        $paginator->getCollection()->transform(function ($v) use ($rows) {
            $v->welcome_stores = $rows->get($v->id, collect())
                ->map(fn ($r) => ['id' => (int) $r->id, 'store_name' => $r->store_name])->values();

            return $v;
        });

        return $paginator;
    }

    public static function getVoucher($User, $perPage, $post = [])
    {

        $responsedata = Vouchers::select(
            'vouchers.id',
            'vouchers.voucher_name',
            'vouchers.voucher_price',
            DB::raw('DATE_FORMAT(vouchers.created_at, "%d %b, %Y") as createdDate'),
            'vouchers.AgencyID',
            'vouchers.UserSysId',
            'vouchers.store_id',
            'vouchers.service_id',
            DB::raw('(SELECT service_name FROM service_masters WHERE service_masters.id = vouchers.service_id) as service_name'),
            'vouchers.no_of_voucher',
            'vouchers.customer_type',
            'vouchers.discount_type',
            'vouchers.discount_value',
            'vouchers.max_discount_value',
            'vouchers.min_purchase_value',
            'vouchers.gtcoin_required',
            'vouchers.required_value',
            'vouchers.valid_from',
            'vouchers.valid_to',
            'vouchers.is_active',
            'vouchers.approval_status',
            'vouchers.reject_reason',
            'vouchers.terms_condition',
            'vouchers.created_at',
            'vouchers.redemption_type',
            'vouchers.customer_share',
            'vouchers.owner_share',
            'vouchers.sold_count',
            'vouchers.created_by_store',
            'vouchers.discount_source',
            'vouchers.comission_type',
            'vouchers.comission_value',
            'cs.store_name as created_by_store_name',
            'stores.store_name',
            'stores.email as store_email',
            'vouchers.is_welcome',
            // subquery instead of a join: one row per voucher however many codes were issued
            DB::raw('(SELECT cv.status FROM customer_vouchers cv WHERE cv.voucher_id = vouchers.id LIMIT 1) as used_status'),
        )
            ->leftJoin('stores', 'stores.id', '=', 'vouchers.store_id')
            ->leftJoin('stores as cs', 'cs.id', '=', 'vouchers.created_by_store')
            ->where(function ($query) use ($User) {
                if ($User->UserType == 1) {
                    $query->where('vouchers.AgencyID', $User->id);
                } elseif ($User instanceof Store) {
                    $query->where('vouchers.AgencyID', $User->AgencyID)->where('vouchers.store_id', $User->id);
                } else {
                    $query->where(function ($q) use ($User) {
                        $q->where('vouchers.UserSysId', $User->id)
                            ->orWhere('vouchers.store_id', $User->id);
                    });
                }
            });

        self::applyListFilters($responsedata, $post);

        $responsedata = $responsedata
            ->orderBy('vouchers.id', 'DESC')
            ->paginate($perPage);

        return self::withWelcomeStores(self::withMemberships($responsedata));
    }

    /**
     * Filters for the vouchers list (Voucher.jsx).
     * keyword       : voucher name or store name
     * created_by    : all | admin | store
     * status        : all | pending | approved | rejected | active | inactive | expired
     * membership_id : voucher_memberships.program_id
     */
    protected static function applyListFilters($query, array $post): void
    {
        $keyword = trim((string) ($post['keyword'] ?? ''));
        $createdBy = (string) ($post['created_by'] ?? 'all');
        $status = (string) ($post['status'] ?? 'all');
        $membership = (int) ($post['membership_id'] ?? 0);

        if ($keyword !== '') {
            $like = '%'.addcslashes($keyword, '\\%_').'%';
            $query->where(function ($w) use ($like) {
                $w->where('vouchers.voucher_name', 'like', $like)
                    ->orWhere('stores.store_name', 'like', $like);
            });
        }

        if ($createdBy === 'admin') {
            $query->whereNull('vouchers.created_by_store');
        } elseif ($createdBy === 'store') {
            $query->whereNotNull('vouchers.created_by_store');
        }

        switch ($status) {
            case 'pending':
                $query->where('vouchers.approval_status', 0);
                break;
            case 'approved':
                $query->where('vouchers.approval_status', 1);
                break;
            case 'rejected':
                $query->where('vouchers.approval_status', 2);
                break;
            case 'active':
                // live right now: approved, switched on and not past its end date
                $query->where('vouchers.approval_status', 1)
                    ->where('vouchers.is_active', 1)
                    ->where(fn ($w) => $w->whereNull('vouchers.valid_to')->orWhereDate('vouchers.valid_to', '>=', today()));
                break;
            case 'inactive':
                $query->where('vouchers.approval_status', 1)->where('vouchers.is_active', 0);
                break;
            case 'expired':
                $query->whereNotNull('vouchers.valid_to')->whereDate('vouchers.valid_to', '<', today());
                break;
        }

        if ($membership > 0) {
            $query->whereExists(function ($q) use ($membership) {
                $q->select(DB::raw(1))
                    ->from('voucher_memberships as vmf')
                    ->whereColumn('vmf.voucher_id', 'vouchers.id')
                    ->where('vmf.program_id', $membership);
            });
        }
    }

    public static function getVoucherAPI($User, $perPage, $post = [])
    {
        $customer_id = $User->id;
        $AgencyID = ($User->UserType == 1) ? $User->id : $User->AgencyID;
        $cardExists = LoyaltyUserCard::select('user_card.card_id', 'user_card.card_number', 'user_card.card_id', 'loyalty_card.program_id', 'loyalty_card.card_type')
            ->join('loyalty_card', 'loyalty_card.card_id', '=', 'user_card.card_id')
            ->where(function ($query) use ($User) {
                $query->where('user_card.AgencyID', $User->AgencyID);
            })->where('user_card.status', 'active')->where('user_card.user_id', $customer_id)->where('loyalty_card.status', 'active')->first();
        $program_id = isset($cardExists->program_id) ? $cardExists->program_id : 0;
        $responsedata = Vouchers::select(
            'vouchers.id',
            'vouchers.voucher_name',
            'vouchers.voucher_price',
            DB::raw('DATE_FORMAT(vouchers.created_at, "%d %b, %Y") as createdDate'),
            'vouchers.AgencyID',
            'vouchers.UserSysId',
            'vouchers.store_id',
            'vouchers.service_id',
            DB::raw('(SELECT service_name FROM service_masters WHERE service_masters.id = vouchers.service_id) as service_name'),
            'vouchers.no_of_voucher',
            'vouchers.customer_type',
            'vouchers.discount_type',
            'vouchers.discount_value',
            'vouchers.max_discount_value',
            'vouchers.min_purchase_value',
            'vouchers.gtcoin_required',
            'vouchers.required_value',
            'vouchers.valid_from',
            'vouchers.valid_to',
            'vouchers.is_active',
            'vouchers.terms_condition',
            'vouchers.created_at',
            'vouchers.redemption_type',
            'vouchers.customer_share',
            'stores.store_name',
            'stores.email as store_email',
        )->leftJoin('stores', 'stores.id', '=', 'vouchers.store_id')
            ->where(function ($query) use ($User) {
                $query->where('vouchers.AgencyID', $User->AgencyID)
                    ->where('vouchers.approval_status', 1)
                    ->where('vouchers.is_welcome', 0); // welcome vouchers cannot be bought
            })->where(function ($query) use ($program_id) {
                // only vouchers tied to the customer's membership (program_id 0 = no membership -> none)
                $query->whereExists(function ($q) use ($program_id) {
                    $q->select(DB::raw(1))
                        ->from('voucher_memberships')
                        ->whereColumn('voucher_memberships.voucher_id', 'vouchers.id')
                        ->where('voucher_memberships.program_id', $program_id);
                });
            })
            ->orderBy('vouchers.id', 'DESC')
            ->paginate($perPage);

        return $responsedata;
    }

    // public static function getActiveVouchersByStore($storeId, $perPage, $page, $User = null,$userMembershipAmount = null)
    // {
    //     $now = Carbon::now();
    //     $AgencyID = $User->UserType == 1 ? $User->id : $User->AgencyID;
    //     $query = Vouchers::select(
    //         'vouchers.id',
    //         'vouchers.voucher_name',
    //         'vouchers.voucher_price',
    //         'vouchers.store_id',
    //         'vouchers.no_of_voucher',
    //         'vouchers.customer_type',
    //         'vouchers.discount_type',
    //         'vouchers.discount_value',
    //         'vouchers.max_discount_value',
    //         'vouchers.min_purchase_value',
    //         'vouchers.gtcoin_required',
    //         'vouchers.required_value',
    //         'vouchers.valid_from',
    //         'vouchers.valid_to',
    //         'vouchers.is_active',
    //         'vouchers.terms_condition',
    //         'vouchers.redemption_type',
    //         'vouchers.customer_share',
    //         'vouchers.sold_count'
    //     )
    //         ->where('vouchers.store_id', $storeId)
    //         ->where('vouchers.AgencyID', $AgencyID)
    //         ->where('vouchers.is_active', 1)
    //         ->where('vouchers.approval_status', 1)
    //         ->where(function ($q) use ($now) {
    //             $q->whereNull('vouchers.valid_from')
    //                 ->orWhere('vouchers.valid_from', '<=', $now);
    //         })
    //         ->where(function ($q) use ($now) {
    //             $q->whereNull('vouchers.valid_to')
    //                 ->orWhere('vouchers.valid_to', '>=', $now);
    //         });

    //     return self::withMemberships(
    //         $query->orderBy('vouchers.id', 'DESC')
    //             ->paginate($perPage, ['*'], 'voucher_page', $page)
    //     );
    // }
    public static function getActiveVouchersByStore($storeId, $perPage, $page, $User = null, $userMembershipAmount = null)
    {
        $now = Carbon::now();

        $AgencyID = $User->UserType == 1 ? $User->id : $User->AgencyID;

        $query = Vouchers::select(
            'vouchers.id',
            'vouchers.voucher_name',
            'vouchers.voucher_price',
            'vouchers.store_id',
            'vouchers.service_id',
            DB::raw('(SELECT service_name FROM service_masters WHERE service_masters.id = vouchers.service_id) as service_name'),
            'vouchers.no_of_voucher',
            'vouchers.customer_type',
            'vouchers.discount_type',
            'vouchers.discount_value',
            'vouchers.max_discount_value',
            'vouchers.min_purchase_value',
            'vouchers.gtcoin_required',
            'vouchers.required_value',
            'vouchers.valid_from',
            'vouchers.valid_to',
            'vouchers.is_active',
            'vouchers.terms_condition',
            'vouchers.redemption_type',
            'vouchers.customer_share',
            'vouchers.sold_count'
        )
            ->where('vouchers.store_id', $storeId)
            ->where('vouchers.AgencyID', $AgencyID)
            ->where('vouchers.is_active', 1)
            ->where('vouchers.approval_status', 1)
            ->where(function ($q) use ($now) {
                $q->whereNull('vouchers.valid_from')
                    ->orWhere('vouchers.valid_from', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('vouchers.valid_to')
                    ->orWhere('vouchers.valid_to', '>=', $now);
            });

        // Apply membership eligibility only when the customer has a membership.
        if ($userMembershipAmount !== null) {
            $query->whereExists(function ($subQuery) use ($userMembershipAmount) {
                $subQuery->select(DB::raw(1))
                    ->from('voucher_memberships as vm')
                    ->join(
                        'loyalty_program as lp',
                        'lp.program_id',
                        '=',
                        'vm.program_id'
                    )
                    ->whereColumn(
                        'vm.voucher_id',
                        'vouchers.id'
                    )
                    ->where(
                        'lp.membership_amount',
                        '>=',
                        $userMembershipAmount
                    );
            });
        }

        $paginator = $query
            ->orderBy('vouchers.id', 'DESC')
            ->paginate(
                $perPage,
                ['*'],
                'voucher_page',
                $page
            );

        return self::withMemberships(
            $paginator,
            $userMembershipAmount
        );
    }
}
