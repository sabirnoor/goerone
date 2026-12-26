<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\Voucher\CustomerVoucherResource;
use App\Http\Resources\Voucher\VoucherOrderResource;
use App\Models\CustomerVoucher;
use App\Models\incorporation_details;
use App\Models\RewardWallet;
use App\Models\Store;
use App\Models\ServiceMaster;
use App\Services\Voucher\ServiceBillRule;
use App\Models\VoucherOrder;
use App\Models\Vouchers;
use App\Services\EmailService;
use App\Services\WhatsappNotification\GoeroneNotificationService;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

class VouchersController extends Controller
{
    public $APP_URL;

    public $APP_NAME;

    public function __construct()
    {
        $this->APP_URL = env('APP_URL');
        $this->APP_NAME = env('APP_NAME');
    }

    public function index(Request $request): Response
    {
        exit('index');

        return Inertia::render('Bus/Index', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
        ]);
    }

    public function addnew(Request $request)
    {
        $post = $request->all();

        if ($post && $request->isMethod('post')) {
            // memberships arrive as a JSON string (FormData), same pattern as stores_id
            $rawMemberships = $request->memberships;
            $membershipIds = is_array($rawMemberships) ? $rawMemberships : (json_decode($rawMemberships ?? '[]', true) ?: []);
            $membershipIds = array_values(array_unique(array_filter(array_map('intval', $membershipIds))));

            // only admin can create a welcome voucher (no store, free, valid everywhere)
            $isWelcome = (int) ($request->user()->UserType ?? 0) === 1 && $request->boolean('is_welcome');

            $validator = Validator::make($request->all(), [
                'service_id' => $isWelcome ? 'prohibited' : 'nullable|integer|min:1',
                'funded_by' => 'nullable|in:0,1',
                'stores_id' => 'required',
                'customer_type' => 'nullable|integer',
                'no_of_voucher' => 'required',
                'discount_value' => 'required',
                'voucher_name' => 'required',
                'terms_condition' => 'required',
                'voucher_price' => 'required|numeric',
                'max_discount_value' => 'required|numeric',
                'min_purchase_value' => 'required|numeric',
                'redemption_type' => 'required|in:1,2,3', // 1 = online, 2 = offline, 3 = both
                // commission to GoerOne at redeem - optional, admin only (0 = percentage, 1 = fixed)
                'comission_type' => 'nullable|in:0,1',
                'comission_value' => 'nullable|numeric|min:0',
            ]);

            // welcome vouchers: universal (every store) or limited to the selected stores
            $isUniversal = $isWelcome && $request->boolean('is_universal', true);
            $welcomeStoreIds = [];
            if ($isWelcome && ! $isUniversal) {
                $rawStores = json_decode($request->stores_id ?? '[]', true) ?: [];
                $welcomeStoreIds = array_values(array_unique(array_filter(array_map(
                    fn ($s) => (int) (is_array($s) ? ($s['id'] ?? 0) : $s),
                    $rawStores
                ))));
            }

            $validator->after(function ($v) use ($request, $membershipIds, $isWelcome, $isUniversal, $welcomeStoreIds) {
                $errs = $v->errors();

                // WELCOME VOUCHER LIMITS: one active "all stores" voucher per membership, and a store can be in only
                // one active store-specific welcome voucher per membership. Delete this block to allow more.
                if ($isWelcome && ! $isUniversal) {
                    if (count($welcomeStoreIds) === 0) {
                        $errs->add('stores_id', 'Select at least one store, or make it a universal welcome voucher');
                    } elseif (DB::table('stores')->whereIn('id', $welcomeStoreIds)->count() !== count($welcomeStoreIds)) {
                        $errs->add('stores_id', 'Invalid store selected');
                    }
                }
                if ($isWelcome && (int) $request->is_active === 1 && $membershipIds && ! $errs->has('stores_id')) {
                    $taken = DB::table('vouchers as v')
                        ->join('voucher_memberships as vm', 'vm.voucher_id', '=', 'v.id')
                        ->join('loyalty_program as lp', 'lp.program_id', '=', 'vm.program_id')
                        ->where('v.AgencyID', $request->user()->id)
                        ->where('v.is_welcome', 1)
                        ->where('v.is_active', 1)
                        ->where('v.id', '!=', (int) $request->id) // editing itself is fine
                        ->where(fn ($q) => $q->whereNull('v.valid_to')->orWhereDate('v.valid_to', '>=', today()))
                        ->whereIn('vm.program_id', $membershipIds);

                    if ($isUniversal) {
                        $rows = $taken->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('voucher_stores as vs')->whereColumn('vs.voucher_id', 'v.id'))
                            ->get(['v.voucher_name', 'lp.program_name']);
                        $list = $rows->map(fn ($t) => "{$t->program_name} ({$t->voucher_name})")->unique()->implode(', ');
                        $msg = "An active universal welcome voucher already exists for: {$list}. Deactivate it first.";
                    } else {
                        $rows = $taken->join('voucher_stores as vs', 'vs.voucher_id', '=', 'v.id')
                            ->join('stores as s', 's.id', '=', 'vs.store_id')
                            ->whereIn('vs.store_id', $welcomeStoreIds)
                            ->get(['v.voucher_name', 'lp.program_name', 's.store_name']);
                        $list = $rows->map(fn ($t) => "{$t->store_name} in {$t->program_name} ({$t->voucher_name})")->unique()->implode(', ');
                        $msg = "An active welcome voucher already exists for: {$list}. Remove the store or deactivate that voucher first.";
                    }

                    if ($rows->isNotEmpty()) {
                        $errs->add('memberships', $msg);
                    }
                }

                if (count($membershipIds) === 0) {
                    $errs->add('memberships', 'Select at least one membership');
                } elseif (DB::table('loyalty_program')->whereIn('program_id', $membershipIds)->count() !== count($membershipIds)) {
                    $errs->add('memberships', 'Invalid membership selected');
                }

                if (! $errs->hasAny(['voucher_price', 'max_discount_value'])) {
                    $max = (float) $request->max_discount_value;
                    if ($max > (float) $request->voucher_price) {
                        $errs->add('max_discount_value', 'Max discount value cannot be greater than voucher price');
                    }
                    // discount_type 1 = fixed, 2 = percentage
                    if ((int) $request->discount_type === 1 && $max > (float) $request->discount_value) {
                        $errs->add('max_discount_value', 'Max discount value cannot be greater than the fixed discount value');
                    }
                }

                // commission is only validated for admin; store input is ignored
                $u = $request->user();
                if (isset($u->UserType) && $u->UserType == 1 && ! $errs->hasAny(['comission_type', 'comission_value'])) {
                    if ((int) $request->comission_type === 0 && (float) $request->comission_value > 100) {
                        $errs->add('comission_value', 'Commission percentage cannot be more than 100%');
                    }
                }
            });

            if ($validator->fails()) {
                $errors = json_encode($validator->messages());
                $errorArray = [];
                if (json_decode($errors, 1)) {
                    foreach (json_decode($errors, 1) as $err) {
                        foreach ($err as $errs) {
                            $errorArray[] = ($errs);
                        }
                    }
                }

                return response()->json([
                    'status' => [
                        'success' => false,
                        'httpStatus' => 201,
                    ],
                    'message' => implode(',', $errorArray),
                    'error' => $validator->messages(),
                ]);
            } else {
                // return response()->json([
                //     'status' => [
                //         'success' => false,
                //         'httpStatus' => 201,
                //     ],
                //     'message' => $request->all(),
                // ]);
                DB::beginTransaction();
                try {
                    // $AgencyID = ($request->user()->UserType == 1) ? $request->user()->id : $request->user()->AgencyID;
                    // $UserSysId = $request->user()->id;
                    $user = $request->user();
                    $isAgency = isset($user->UserType) && $user->UserType == 1;

                    $AgencyID = $isAgency ? $user->id : $user->AgencyID;
                    $UserSysId = $isAgency ? $user->id : $user->AgencyID;
                    $createdByStore = $isAgency ? null : $user->id;
                    $approvalRequired = ! $isAgency;

                    $serviceId = $request->filled('service_id') ? (int) $request->service_id : null;
                    if ($serviceId) {
                        $service = ServiceMaster::where('AgencyID', $AgencyID)->lockForUpdate()->find($serviceId);
                        if (! $service || (! $service->status && ((int) $request->is_active === 1 || ! Vouchers::where('AgencyID', $AgencyID)
                            ->where('service_id', $serviceId)->whereKey($request->id)->exists()))) {
                            throw new \DomainException('Select an active product or service.');
                        }
                    }

                    if ($request->stores_id) {
                        $voucher_id = isset($request->id) ? $request->id : 0;
                        // a welcome voucher is a single row without a store
                        $stores_ids = $isWelcome ? [['id' => null]] : json_decode($request->stores_id, 1);
                        if (count($stores_ids) > 0) {
                            foreach ($stores_ids as $vl) {
                                if ($user instanceof Store && ((int) $vl['id'] !== (int) $user->id || $isWelcome)) {
                                    throw new \DomainException('Invalid voucher store.');
                                }
                                if ($serviceId && ((! $isAgency && (! ($user instanceof Store) || (int) $vl['id'] !== (int) $user->id))
                                    || ! Store::where('AgencyID', $AgencyID)->whereKey($vl['id'])->exists()
                                    || ! ServiceMaster::assigned($AgencyID, [$vl['id']])->whereKey($serviceId)->exists())) {
                                    throw new \DomainException('Invalid store for this service voucher.');
                                }
                                $exists = false;
                                if ($voucher_id == 0) {
                                    $exists = Vouchers::where('AgencyID', $AgencyID)->where('store_id', $vl['id'])->where('voucher_name', $request->voucher_name)->exists();
                                }
                                $dataSet = [
                                    'store_id' => $vl['id'],
                                    'service_id' => $serviceId,
                                    'customer_type' => $request->customer_type,
                                    'redemption_type' => (int) $request->redemption_type,
                                    // discount split removed: customer always gets the full purchase discount
                                    'customer_share' => 100,
                                    'owner_share' => 0,
                                    'AgencyID' => $AgencyID,
                                    // 'UserSysId' => $UserSysId,
                                    'no_of_voucher' => $request->no_of_voucher,
                                    'discount_value' => $request->discount_value,
                                    'discount_type' => $request->discount_type,
                                    'gtcoin_required' => $request->gtcoin_required ?? 0,
                                    'required_value' => $request->required_value ?? 0,
                                    'is_active' => $request->is_active ?? 0,
                                    'voucher_name' => $request->voucher_name ?? 0,
                                    'voucher_price' => $request->voucher_price ?? 0,
                                    'max_discount_value' => $request->max_discount_value ?? 0,
                                    'min_purchase_value' => $request->min_purchase_value ?? 0,
                                    'terms_condition' => $request->terms_condition ?? 0,
                                    'valid_from' => (! empty($request->valid_from) && $request->valid_from != 'null') ? $request->valid_from : null,
                                    'valid_to' => (! empty($request->valid_to) && $request->valid_from != 'null') ? $request->valid_to : null,
                                ];

                                if ($isWelcome) {
                                    $dataSet = array_merge($dataSet, [
                                        'is_welcome' => 1,
                                        'discount_source' => (int) ($request->funded_by ?? 0), // who pays: 0 = GoerOne, 1 = store
                                        'redemption_type' => 1, // online only
                                        'no_of_voucher' => 0,
                                        'discount_type' => 1,
                                        'discount_value' => 0,
                                        'max_discount_value' => 0,
                                        'gtcoin_required' => 0,
                                        'required_value' => 0,
                                    ]);
                                }

                                // Commission to GoerOne at redeem: only admin can set it (store edits never touch it)
                                if ($isAgency) {
                                    $dataSet['comission_type'] = (int) ($request->comission_type ?? 0);
                                    $dataSet['comission_value'] = ($request->comission_value !== null && $request->comission_value !== '') ? $request->comission_value : 0;
                                }
                                if ($isWelcome) {
                                    $dataSet['comission_value'] = 0;
                                }

                                // New vouchers from stores require approval.
                                // Existing approved vouchers can be deactivated directly by the store.
                                if ($approvalRequired && $voucher_id == 0) {
                                    $dataSet['is_active'] = 0;
                                    $dataSet['approval_status'] = 0;
                                    $dataSet['reject_reason'] = null;
                                }

                                if (! $exists && $voucher_id == 0) {
                                    // Set UserSysId only when creating a new voucher
                                    $dataSet['UserSysId'] = $UserSysId;
                                    $dataSet['created_by_store'] = $createdByStore;
                                    // 0 = admin funded discount, 1 = store funded discount (set once, never changed on edit)
                                    if (! $isWelcome) {
                                        $dataSet['discount_source'] = $isAgency ? 0 : 1;
                                    }
                                    $dataSet['approval_status'] = $isAgency ? 1 : 0;

                                    $Entry = Vouchers::create($dataSet);
                                    $this->syncMemberships($Entry->id, $membershipIds);
                                    if ($isWelcome) {
                                        $this->syncWelcomeStores($Entry->id, $welcomeStoreIds);
                                    }
                                } elseif ($voucher_id > 0) {
                                    $row = Vouchers::where('id', $voucher_id)->where('AgencyID', $AgencyID)->where('store_id', $vl['id'])->where(function ($q) use ($UserSysId) {
                                        $q->where('UserSysId', $UserSysId)
                                            ->orWhere('store_id', $UserSysId);
                                    })->first();

                                    if ($row) {
                                        if ($row->service_id && ! $isAgency && (! ($user instanceof Store) || (int) $row->store_id !== (int) $user->id)) {
                                            throw new \DomainException('Invalid store for this service voucher.');
                                        }
                                        if ($row->service_id && ! $request->has('service_id') && ! $isWelcome) {
                                            if ((int) $dataSet['is_active'] === 1 && !ServiceMaster::where('AgencyID', $AgencyID)
                                                ->where('status', true)->lockForUpdate()->find($row->service_id)) {
                                                throw new \DomainException('Select an active product or service.');
                                            }
                                            unset($dataSet['service_id']);
                                        }
                                        // a bought voucher can only be switched off; welcome codes keep their own value
                                        if (! $row->is_welcome && CustomerVoucher::where('voucher_id', $row->id)->exists()) {
                                            if ((int) $request->is_active === 0) {
                                                $row->update(['is_active' => 0]);

                                                continue;
                                            }

                                            DB::rollBack();

                                            return response()->json([
                                                'status' => [
                                                    'success' => false,
                                                    'httpStatus' => 422,
                                                ],
                                                'message' => 'This voucher has been bought. You cannot edit it.',
                                            ], 422);
                                        }
                                        if ($approvalRequired) {
                                            // Store can deactivate an already-approved voucher immediately.
                                            if ((int) $row->approval_status === 1 && (int) $request->is_active === 0) {
                                                $row->update(['is_active' => 0]);

                                                // Do not reset approval_status or submit for approval.
                                                // Preserve all other existing voucher details.
                                                continue;
                                            }
                                            // Existing store edit workflow: submit changes for approval.
                                            $dataSet['is_active'] = 0;
                                            $dataSet['approval_status'] = 0;
                                            $dataSet['reject_reason'] = null;
                                        }

                                        // Admin cannot activate a pending/rejected voucher through this form.
                                        if ($isAgency && (int) $row->approval_status !== 1) {
                                            $dataSet['is_active'] = 0;
                                        }

                                        $row->update($dataSet);
                                        $this->syncMemberships($row->id, $membershipIds);
                                        if ($isWelcome) {
                                            $this->syncWelcomeStores($row->id, $welcomeStoreIds);
                                        }
                                    }
                                    // if ($row) {
                                    //     // admin can't activate a pending/rejected voucher through the form; must use Approve
                                    //     if ($isAgency && (int) $row->approval_status !== 1) {
                                    //         $dataSet['is_active'] = 0;
                                    //     }
                                    //     $row->update($dataSet);
                                    //     $this->syncMemberships($row->id, $membershipIds);
                                    // }
                                } else {
                                    return [
                                        'status' => [
                                            'success' => false,
                                            'httpStatus' => 2002,
                                        ],
                                        'message' => 'Voucher name is already taken',
                                    ];
                                }
                            }
                        } else {
                            return [
                                'status' => [
                                    'success' => false,
                                    'httpStatus' => 2002,
                                ],
                                'message' => 'Select at least one store Name',
                            ];
                        }
                    }
                    DB::commit();

                    return [
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => $approvalRequired
                            ? 'Voucher submitted. It will go live after admin approval.'
                            : 'Add voucher successfully',
                    ];
                } catch (\Exception $e) {
                    DB::rollback();

                    return [
                        'status' => [
                            'success' => false,
                            'httpStatus' => 500,
                        ],
                        'message' => $e->getMessage(),
                    ];
                }
            }
        } else {

            exit('Bad request');
        }
    }

    public function voucherList(Request $request)
    {
        $post = $request->all();

        if ($request->isMethod('post')) {
            try {
                $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
                $result = Vouchers::getVoucher($request->user(), $perPage, $post);

                return [
                    'status' => [
                        'success' => true,
                        'httpStatus' => 200,
                    ],
                    'data' => $result,
                    'message' => 'SUCCESS',
                ];
            } catch (\Exception $e) {
                return [
                    'status' => [
                        'success' => false,
                        'httpStatus' => 500,
                    ],
                    'message' => $e->getMessage(),
                ];
            }
        } else {

            exit('Bad request');
        }
    }

    public function voucherListAPI(Request $request)
    {
        $post = $request->all();

        if ($request->isMethod('post')) {
            try {

                $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
                $result = Vouchers::getVoucherAPI($request->user(), $perPage, $post);

                return [
                    'status' => [
                        'success' => true,
                        'httpStatus' => 200,
                    ],
                    'data' => $result,
                    'message' => 'SUCCESS',
                ];
            } catch (\Exception $e) {
                return [
                    'status' => [
                        'success' => false,
                        'httpStatus' => 500,
                    ],
                    'message' => $e->getMessage(),
                ];
            }
        } else {

            exit('Bad request');
        }
    }

    /** Replace the stores a welcome voucher is limited to (none = universal) */
    private function syncWelcomeStores($voucherId, array $storeIds): void
    {
        DB::table('voucher_stores')->where('voucher_id', $voucherId)->delete();
        if ($storeIds) {
            DB::table('voucher_stores')->insert(array_map(
                fn ($storeId) => ['voucher_id' => $voucherId, 'store_id' => $storeId],
                $storeIds
            ));
        }
    }

    /** Replace the voucher's membership rows */
    private function syncMemberships($voucherId, array $membershipIds): void
    {
        DB::table('voucher_memberships')->where('voucher_id', $voucherId)->delete();
        DB::table('voucher_memberships')->insert(array_map(
            fn ($programId) => ['voucher_id' => $voucherId, 'program_id' => $programId],
            $membershipIds
        ));
    }

    public function orders(Request $request)
    {
        $orders = VoucherOrder::with('items')
            ->where('customer_id', $request->user()->id)
            ->latest()
            ->paginate($request->integer('per_page', 10));

        return VoucherOrderResource::collection($orders)->additional(['status' => true]);
    }

    /** Also used by the frontend to poll payment status after returning from the gateway */
    public function order(Request $request, string $orderNo)
    {
        // $ipAddress = $request->ip();

        // $companydetails = incorporation_details::where('UserSysId', $request->user()->id)->where('AgencyID', $request->user()->AgencyID)->first();
        // $data = [
        //         'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
        //         'companydetails' => $companydetails,
        //         'Sitename' => 'GoerOne',
        //         'customer_phone' => '9650654575',
        //         'staff_phone' => '9650654575',
        //         'customer'       => 'Umar Akmal',
        //     ];
        // $customeremail = 'umarakmal0712@gmail.com';
        // $subject = 'Test Notification - GoerOne';
        // $html = view('emails.test', $data)->render();
        // $emailRequest = app(EmailService::class)->sendEmail(
        //                 $request->user(),
        //                 $customeremail,
        //                 $subject,
        //                 $html,
        //                 $ipAddress
        //             );

        // $only = $request->user()->agency->WhatsAppAllowed == 1 ? ['customer', 'staff'] : ['customer'];

        // GoeroneNotificationService::notify('withdrawal_request', $request->user(), $data,reference: 'abcdef', only: $only);

        $order = VoucherOrder::with(['items', 'customerVouchers.orderItem'])
            ->where('customer_id', $request->user()->id)
            ->where('order_no', $orderNo)
            ->firstOrFail();

        $user = $request->user();
        $AgencyID = $user->UserType == 1 ? $user->id : $user->AgencyID;

        $coinsUsed = round((float) RewardWallet::where('AgencyID', $AgencyID)
            ->where('payer_id', $user->id)
            ->where('ReferenceNo', $order->order_no)
            ->where('type', 'DR')
            ->where('RewardMode', 'Pay')
            ->where('status', '!=', 'FAILED')
            ->sum('points'), 2);

        return (new VoucherOrderResource($order))->additional(['status' => true, 'coins_used' => $coinsUsed]);
        // return (new VoucherOrderResource($order))->additional(['status' => true]);
    }

    /** status = active | used | expired | cancelled (optional) */
    public function vouchers(Request $request)
    {
        $status = $request->query('status');

        $vouchers = CustomerVoucher::with(['orderItem', 'order:id,order_no'])
            ->where('customer_id', $request->user()->id)
            ->when($status === 'active', fn ($q) => $q->where('status', 'active')
                ->where(fn ($w) => $w->whereNull('valid_to')->orWhereDate('valid_to', '>=', today())))
            ->when($status === 'expired', fn ($q) => $q->where(fn ($w) => $w->where('status', 'expired')
                ->orWhere(fn ($x) => $x->where('status', 'active')->whereDate('valid_to', '<', today()))))
            ->when(in_array($status, ['used', 'cancelled'], true), fn ($q) => $q->where('status', $status))
            ->latest()
            ->paginate($request->integer('per_page', 15));

        return CustomerVoucherResource::collection($vouchers)->additional(['status' => true]);
    }

    public function vouchervalidate(Request $request)
    {
        $post = $request->all();
        $validator = Validator::make($request->all(), [
            'store_id' => 'required|integer|exists:stores,id',
            'voucher_code' => 'required|string|max:100',
            'bill_ref' => 'nullable|string|max:100|prohibits:category_payload',
            'category_payload' => 'nullable|string|max:250',
            'order_amount' => 'required_with:category_payload|integer|min:1|max:2147483647',
        ]);
        if ($validator->fails()) {
            $errors = json_encode($validator->messages());
            $errorArray = [];
            if (json_decode($errors, 1)) {
                foreach (json_decode($errors, 1) as $err) {
                    foreach ($err as $errs) {
                        $errorArray[] = ($errs);
                    }
                }
            }

            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 201,
                ],
                'message' => implode(',', $errorArray),
                'error' => $validator->messages(),
            ]);
        }
        $authUser = $request->user();
        $agencyId = (int) ($authUser->UserType ?? 0) === 1 ? $authUser->id : $authUser->AgencyID;

        if ($request->isMethod('post')) {
            $status = 'active';
            $store_id = $request->store_id ?? 0;
            try {
                $isStoreUser = $authUser instanceof Store;
                $ownStoreId = $isStoreUser ? $authUser->id : $store_id;

                $voucher = CustomerVoucher::with('voucher', 'customer:id,name')
                    ->select('customer_vouchers.*', 'vouchers.store_id as voucher_store_id', 'vouchers.is_welcome')
                    ->join('vouchers', 'customer_vouchers.voucher_id', '=', 'vouchers.id')
                    ->where('customer_vouchers.AgencyID', $agencyId)
                    ->when(! $isStoreUser, fn ($q) => $q->where('customer_vouchers.customer_id', $authUser->id))
                    ->where('customer_vouchers.voucher_code', $request->voucher_code);
                // this store's voucher, a universal welcome voucher, or a welcome voucher that lists this store
                $voucher = Vouchers::usableAtStore($voucher, $ownStoreId)->first();

                // 1. Voucher code doesn't exist for this customer
                if (! $voucher) {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 403,
                        ],
                        'message' => 'Invalid voucher code.',
                    ], 403);
                }

                // 2. Mandatory store check
                try {
                    $bill = ServiceBillRule::check($voucher, $authUser->id, $ownStoreId, $isStoreUser ? null : $request->input('bill_ref'));
                } catch (\App\Exceptions\VoucherException $e) {
                    return response()->json([
                        'status' => ['success' => false, 'httpStatus' => 422],
                        'message' => $e->getMessage(),
                    ], 422);
                }

                if (! $voucher->is_welcome && (int) $voucher->voucher_store_id !== (int) $store_id) {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 403,
                        ],
                        'message' => 'This voucher is not valid for this store.',
                    ], 403);
                }

                // 3. Expired (marked expired, or still "active" but past valid_to)
                $isExpired = $voucher->status === 'expired'
                    || ($voucher->status === 'active'
                        && $voucher->valid_to
                        && Carbon::parse($voucher->valid_to)->lt(today()));

                if ($isExpired) {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 422,
                        ],
                        'message' => 'This voucher has expired.',
                    ], 422);
                }

                // 4. Any other non-active state
                if ($voucher->status !== 'active') {
                    $message = match ($voucher->status) {
                        'used' => 'This voucher has already been used.',
                        'cancelled' => 'This voucher has been cancelled.',
                        default => 'This voucher is inactive.',
                    };

                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 422,
                        ],
                        'message' => $message,
                    ], 422);
                }

                $direct = $request->filled('category_payload');
                if ($direct || $bill?->category_lines) {
                    abort_unless($authUser instanceof \App\Models\User && (int) $authUser->active === 1
                        && in_array((int) $authUser->UserType, [0, 2], true) && config('category.enabled'), 403);
                    $store = Store::live()->where('AgencyID', $agencyId)->findOrFail($ownStoreId);
                    $rows = $direct ? \App\Services\CategoryCashback::decode($request->category_payload) : $bill->category_lines;
                    $allocation = ServiceBillRule::allocation($voucher, $rows);
                    $lines = \App\Services\CategoryCashback::calculate($rows,
                        \App\Services\CategoryCashback::offers($store, $authUser),
                        (int) ($direct ? $request->order_amount : $bill->amount) * 100, $direct, !$direct, $allocation['shares']);
                    $voucher->cashback_paise = array_sum(array_column($lines, 'cashback_paise'));
                }

                // 5. Valid voucher
                $voucher->face_value = $voucher->faceValue();

                return response()->json([
                    'status' => [
                        'success' => true,
                        'httpStatus' => 200,
                    ],
                    'message' => 'Voucher is valid.',
                    'data' => $voucher,
                ]);
            } catch (\App\Exceptions\VoucherException $e) {
                return response()->json(['status' => ['success' => false], 'message' => $e->getMessage()], 422);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                throw $e;
            } catch (\Exception $e) {
                return [
                    'status' => [
                        'success' => false,
                        'httpStatus' => 500,
                    ],
                    'message' => $e->getMessage(),
                ];
            }
        } else {

            exit('Bad request');
        }
    }

    public function review(Request $request)
    {
        $user = $request->user();
        if (! (isset($user->UserType) && $user->UserType == 1)) {
            return response()->json([
                'status' => ['success' => false, 'httpStatus' => 403],
                'message' => 'Only admin can approve or reject vouchers',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'id' => 'required|integer',
            'action' => 'required|in:approve,reject',
            'reject_reason' => 'required_if:action,reject|nullable|string|max:500',
        ], [
            'reject_reason.required_if' => 'Reject reason is required',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => ['success' => false, 'httpStatus' => 201],
                'message' => implode(',', $validator->errors()->all()),
                'error' => $validator->messages(),
            ]);
        }

        return DB::transaction(function () use ($request, $user) {
            $voucher = Vouchers::where('id', $request->id)->where('AgencyID', $user->id)->lockForUpdate()->first();
            if (! $voucher) {
                return ['status' => ['success' => false, 'httpStatus' => 404], 'message' => 'Voucher not found'];
            }
            if ((int) $voucher->approval_status !== 0) {
                return ['status' => ['success' => false, 'httpStatus' => 422], 'message' => 'Voucher is not pending approval'];
            }

            if ($request->action === 'approve') {
                if ($voucher->service_id && !ServiceMaster::assigned($user->id, [$voucher->store_id])
                    ->where('status', true)->lockForUpdate()->find($voucher->service_id)) {
                    return ['status' => ['success' => false, 'httpStatus' => 422],
                        'message' => 'Select an active product or service assigned to this store.'];
                }
                $voucher->update([
                    'approval_status' => 1,
                    'is_active' => 1,
                    'reject_reason' => null,
                    'reviewed_by' => $user->id,
                    'reviewed_at' => now(),
                ]);
                $msg = 'Voucher approved and is now live';
            } else {
                $voucher->update([
                    'approval_status' => 2,
                    'is_active' => 0,
                    'reject_reason' => trim($request->reject_reason),
                    'reviewed_by' => $user->id,
                    'reviewed_at' => now(),
                ]);
                $msg = 'Voucher rejected';
            }

            return ['status' => ['success' => true, 'httpStatus' => 200], 'message' => $msg];
        });
    }
}
