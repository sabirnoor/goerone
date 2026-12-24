<?php

namespace App\Http\Controllers;

use App\Models\LoyaltyRedemption;
use App\Models\RewardScratchCard;
use App\Models\RewardWalletTemp;
use App\Models\Store;
use App\Models\User;
use App\Models\WalletModel;
use App\Services\Notifications\GoerOneNotifier;
use App\Services\NotifyMasterBellIcon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Services\RewardService;
use App\Services\RewardBill;
use Illuminate\Support\Facades\Storage;

class WalletController extends Controller
{
    private $rewardService;
    public $APP_URL;

    public function __construct(
        RewardService $rewardService,
    ) {
        $this->rewardService = $rewardService;
        $this->APP_URL = rtrim(config('app.url'), '/');
    }
    public function getWalletHistory(Request $request)
    {
        $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
        $filterData = (isset($request->filterData)) ? $request->filterData : [];
        $mode = $request->mode ?? '';
        if ($mode != 'web') {
            $validator = Validator::make($request->all(), [
                'customer_id' => 'required|integer|exists:users,id'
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
                        'httpStatus' => 422,
                    ],
                    'message' => implode(',', $errorArray),
                    'error' => $validator->messages(),
                    'mode' => $request->mode,
                ]);
            }
        }
        // return response()->json($request->user());

        $transactions = WalletModel::WalletHistory($request->user(), $request->customer_id, $perPage, $filterData);
        return response()->json($transactions);
    }
    public function getRewardSummary(Request $request)
    {
        $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
        $mode = (isset($request->mode) && $request->mode > 0) ? $request->mode : '';
        if (isset($request->mode) && $request->mode !== 'web') {
            $validator = Validator::make($request->all(), [
                'customer_id' => 'required|integer|exists:users,id'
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
                        'httpStatus' => 422,
                    ],
                    'message' => implode(',', $errorArray),
                    'error' => $validator->messages(),
                    'mode' => $request->mode,
                ]);
            }
        }
        $transactions = User::UserRewardsSummary($request->user(), $request->customer_id)->paginate($perPage);
        return response()->json($transactions);
    }
    public function getRewardHistory(Request $request)
    {
        $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
        $page = (isset($request->page) && $request->page > 0) ? $request->page : 1;
        $mode = (isset($request->mode) && $request->mode > 0) ? $request->mode : '';
        if (isset($request->mode) && $request->mode !== 'web') {
            $validator = Validator::make($request->all(), [
                'customer_id' => 'required|integer|exists:users,id'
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
                        'httpStatus' => 422,
                    ],
                    'message' => implode(',', $errorArray),
                    'error' => $validator->messages(),
                    'mode' => $request->mode,
                ]);
            }
        }
        // $transactions = User::UserRewardsHistory($request->user(), $request->customer_id)->first();
        $transactions = User::UserRewardsHistory($request->user(), $request->customer_id, $perPage, $page);

        return response()->json($transactions);
    }
    public function getWalletBalance(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'customer_id' => 'required|integer|exists:users,id'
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
                    'httpStatus' => 422,
                ],
                'message' => implode(',', $errorArray),
                'error' => $validator->messages(),
            ]);
        }

        $transactions = WalletModel::WalletBalance($request->user(), $request->customer_id);
        return response()->json($transactions);
    }

    public function topUpreward(Request $request)
    {
        $user = $request->user();
        $validator = Validator::make($request->all(), [
            'payer_id' => [
                'required',
                'integer',
                'exists:users,id',
                Rule::exists('users', 'id')->where(function ($query) use ($user) {
                    $AgencyID = ($user->UserType == 1) ? $user->id : $user->AgencyID;
                    return $query->where('WalletStatus', 1);
                }),
            ],
            'payee_id' => [
                'required',
                'integer',
                'exists:users,id',
                Rule::exists('users', 'id')->where(function ($query) use ($user) {
                    $AgencyID = ($user->UserType == 1) ? $user->id : $user->AgencyID;
                    return $query->where('AgencyID', $AgencyID)->where('WalletStatus', 1);
                }),
            ],
            'points' => 'required|numeric|min:0.01',
            'description' => 'nullable|string',
            'ReferenceNo' => 'required|string|max:200',
            'currency' => 'required|string',
        ], [
            'payer_id.exists' => 'The selected payer is not eligible for reward transactions. reward is not active',
            'payee_id.exists' => 'The selected payee is not eligible for reward transactions. reward is not active',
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
                    'httpStatus' => 422,
                ],
                'message' => implode(',', $errorArray),
                'error' => $validator->messages(),
            ]);
        }

        try {
            $AgencyID = ($request->user()->UserType == 1) ? $request->user()->id : $request->user()->AgencyID;
            $UserSysId = $request->user()->id;
            $validated = $request->all();

            $validated['AgencyID'] = $AgencyID;
            $validated['UserSysId'] = $UserSysId;
            $validated['PlanType'] = 1;
            // pr($validated);
            // die;
            if ($validated['points'] > 0) {
                return DB::transaction(function () use ($validated) {
                    $result = $this->rewardService->addPoints($validated);
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'data' => $result,
                        'message' => 'Reward top-up successful'
                    ]);
                });
            }
        } catch (\Throwable $th) {
            Storage::disk('public')->put('logs/reward/topup/' . $request->ReferenceNo . '/' . date('Y-m-d H:i:s') . '_catchResponse.json', json_encode($th->getMessage()));
            return [
                'status' => [
                    'success' => false,
                    'httpStatus' => 201,
                ],
                'message' => $th->getMessage(),
            ];
        }
    }
    public function RewardScanPay(Request $request)
    {
        $user = $request->user();
        $validator = Validator::make($request->all(), [
            'payer_id' => [
                'required',
                'integer',
                'exists:users,id',
                Rule::exists('users', 'id')->where(function ($query) use ($user) {
                    $AgencyID = ($user->UserType == 1) ? $user->id : $user->AgencyID;
                    return $query->where('WalletStatus', 1);
                }),
            ],
            'payee_id' => [
                'required',
                'integer',
                'exists:users,id',
                Rule::exists('users', 'id')->where(function ($query) use ($user) {
                    $AgencyID = ($user->UserType == 1) ? $user->id : $user->AgencyID;
                    return $query->where('WalletStatus', 1);
                }),
            ],
            'points' => 'required|numeric|min:0.01',
            'description' => 'nullable|string',
            // 'ReferenceNo' => 'required|string|max:200',
            'currency' => 'required|string',
        ], [
            'payer_id.exists' => 'The selected payer is not eligible for reward transactions. reward is not active',
            'payee_id.exists' => 'The selected payee is not eligible for reward transactions. reward is not active',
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
                    'httpStatus' => 422,
                ],
                'message' => implode(',', $errorArray),
                'error' => $validator->messages(),
            ]);
        }

        try {
            $AgencyID = ($request->user()->UserType == 1) ? $request->user()->id : $request->user()->AgencyID;
            $UserSysId = $request->user()->id;
            $validated = $request->all();

            $validated['AgencyID'] = $AgencyID;
            $validated['UserSysId'] = $UserSysId;
            $validated['PlanType'] = 4;

            if ($validated['points'] > 0) {
                return DB::transaction(function () use ($validated) {
                    $result = $this->rewardService->transferPoints($validated);
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'data' => $result,
                        'message' => 'Reward pay successful'
                    ]);
                });
            }
        } catch (\Throwable $th) {
            Storage::disk('public')->put('logs/reward/topup/' . $request->ReferenceNo . '/' . date('Y-m-d H:i:s') . '_catchResponse.json', json_encode($th->getMessage()));
            return [
                'status' => [
                    'success' => false,
                    'httpStatus' => 201,
                ],
                'message' => $th->getMessage(),
            ];
        }
    }
    public function RewardLedger(Request $request)
    {
        $user = $request->user();
        $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
        $mode = (isset($request->mode) && $request->mode > 0) ? $request->mode : '';
        if (isset($request->mode) && $request->mode !== 'web') {
            $validator = Validator::make($request->all(), [
                'customer_id' => [
                    'required',
                    'integer',
                    'exists:users,id',
                    Rule::exists('users', 'id')->where(function ($query) use ($user) {
                        $AgencyID = ($user->UserType == 1) ? $user->id : $user->AgencyID;
                        return $query->where('AgencyID', $AgencyID)->where('WalletStatus', 1);
                    }),
                ]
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
                        'httpStatus' => 422,
                    ],
                    'message' => implode(',', $errorArray),
                    'error' => $validator->messages(),
                    'mode' => $request->mode,
                ]);
            }
        }

        try {
            $AgencyID = ($request->user()->UserType == 1) ? $request->user()->id : $request->user()->AgencyID;
            $UserSysId = $request->user()->id;
            $validated = $request->all();

            $validated['AgencyID'] = $AgencyID;
            $validated['UserSysId'] = $UserSysId;
            $validated['FromDate'] = (isset($request->FromDate)) ? $request->FromDate : null;
            $validated['ToDate'] = (isset($request->ToDate)) ? $request->ToDate : null;
            $validated['bookingID'] = (isset($request->bookingID)) ? $request->bookingID : null;
            return DB::transaction(function () use ($validated, $perPage) {
                $result = $this->rewardService->getCustomerLedger($validated['customer_id'] ?? null, $validated['AgencyID'], $perPage, $validated);
                return response()->json([
                    'status' => [
                        'success' => true,
                        'httpStatus' => 200,
                    ],
                    'data' => $result,
                    'message' => 'Reward ledger successful'
                ]);
            });
        } catch (\Throwable $th) {
            return [
                'status' => [
                    'success' => false,
                    'httpStatus' => 201,
                ],
                'message' => $th->getMessage(),
            ];
        }
    }
    public function RewardLedgerTemp(Request $request)
    {
        $user = $request->user();
        $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
        $perPage = min(100, (int) $perPage);
        abort_unless($user instanceof Store || ($user instanceof User && (int) $user->active === 1), 403);
        if ($user instanceof User && (int) $user->UserType !== 1) {
            $request->merge(['customer_id' => $user->id]);
        }
        $mode = (isset($request->mode) && $request->mode > 0) ? $request->mode : '';
        if (isset($request->mode) && $request->mode !== 'web') {
            $validator = Validator::make($request->all(), [
                'customer_id' => [
                    'required',
                    'integer',
                    'exists:users,id',
                    Rule::exists('users', 'id')->where(function ($query) use ($user) {
                        $AgencyID = ($user->UserType == 1) ? $user->id : $user->AgencyID;
                        return $query->where('AgencyID', $AgencyID)->where('WalletStatus', 1);
                    }),
                ]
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
                        'httpStatus' => 422,
                    ],
                    'message' => implode(',', $errorArray),
                    'error' => $validator->messages(),
                    'mode' => $request->mode,
                ]);
            }
        }

        try {
            $AgencyID = ($request->user()->UserType == 1) ? $request->user()->id : $request->user()->AgencyID;
            $UserSysId = $request->user()->id;
            $validated = $request->all();

            $validated['AgencyID'] = $AgencyID;
            $validated['UserSysId'] = $UserSysId;
            $validated['FromDate'] = (isset($request->FromDate)) ? $request->FromDate : null;
            $validated['ToDate'] = (isset($request->ToDate)) ? $request->ToDate : null;
            $validated['bookingID'] = (isset($request->bookingID)) ? $request->bookingID : null;
            $authUser = $request->user();

            if ($authUser instanceof Store) {
                $validated['store_id'] = $request->user()->id ?? 0;
            }
            return DB::transaction(function () use ($validated, $perPage, $authUser) {
                $result = $this->rewardService->getCustomerLedgerTemp($validated['customer_id'] ?? null, $validated['AgencyID'], $perPage, $validated);
                if ($authUser instanceof User && (int) $authUser->UserType !== 1) {
                    $result->getCollection()->each->makeHidden(['categories']);
                }
                if ($authUser instanceof Store) {
                    $result->getCollection()->each->makeHidden(['points', 'balance_points', 'amount', 'running_balance']);
                    foreach ($result->getCollection() as $entry) {
                        if ($entry->categories) {
                            $entry->categories = [
                                'lines' => array_map(fn ($line) => array_intersect_key($line, ['service_id' => true, 'amount_paise' => true]), $entry->categories['lines']),
                                'offers' => array_map(fn ($offer) => array_intersect_key($offer, ['service_id' => true, 'service_name' => true]), $entry->categories['offers']),
                            ];
                        }
                    }
                    unset($result->balance_summary);
                }
                return response()->json([
                    'status' => [
                        'success' => true,
                        'httpStatus' => 200,
                    ],
                    'data' => $result,
                    'message' => 'Reward ledger successful'
                ]);
            });
        } catch (\Throwable $th) {
            report($th);
            return response()->json([
                'status' => ['success' => false, 'httpStatus' => 500],
                'message' => 'Unable to load the reward ledger. Please try again.',
            ], 500);
        }
    }

    public function TempRewardProcessed(Request $request)
    {
        $user = $request->user();
        abort_unless($user instanceof Store || ($user instanceof User && (int) $user->UserType === 1 && (int) $user->active === 1), 403);
        $storeId = $user instanceof Store ? (int) $user->id : null;
        $AgencyID = (int) ($storeId ? $user->AgencyID : $user->id);
        abort_unless($AgencyID > 0, 403);
        $validator = Validator::make($request->all(), [
            'ledger_id' => [
                'required',
                'integer',
                Rule::exists('reward_wallet_temp', 'id')->where('AgencyID', $AgencyID),
            ],
            'remarks' => ['nullable', 'string', 'max:500'],
            'is_rejected' => ['sometimes', 'boolean'],
            'category_review' => 'sometimes|array|max:42',
            'category_review.*' => 'array:service_id',
            'category_review.*.service_id' => 'required|integer|min:0',
            'uploaded_bill' => [
                'extensions:png,jpg,jpeg,pdf',
                'nullable',
                'file',
                'mimes:png,jpg,jpeg,pdf',
                'max:2048', // 2 MB (KB)
            ],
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
                    'httpStatus' => 422,
                ],
                'message' => implode(',', $errorArray),
                'error' => $validator->messages(),
            ]);
        }

        $billUrl = null;
        try {
            return DB::transaction(function () use ($storeId, $AgencyID, $request, &$billUrl) {
                $is_rejected = $request->is_rejected ?? 0;
                $remarks = $request->remarks ?? '';

                // Lock this ledger row first, then read it, so a second request waits here and then
                // sees the status this one wrote.
                $lockedRow = RewardWalletTemp::where('id', $request->ledger_id)
                    ->where('AgencyID', $AgencyID)
                    ->lockForUpdate()
                    ->first();

                $sale = $lockedRow ? DB::table('redemption as r')
                    ->join('stores as s', 's.id', '=', 'r.stores_id')
                    ->where('s.AgencyID', $AgencyID)->where('r.AgencyID', $AgencyID)
                    ->where('r.redemption_id', $lockedRow->redemption_id)
                    ->where('r.user_id', $lockedRow->payee_id)
                    ->lockForUpdate()
                    ->when($storeId, fn ($q, $id) => $q->where('s.id', $id))
                    ->select('s.id', 's.store_name', 's.address', 's.phone', 's.gst_number',
                        'r.order_amount', 'r.discountCust', 'r.status as sale_status', 'r.redemption_id',
                        'r.is_cash', 'r.referneceNo as sale_ref')
                    ->addSelect(RewardBill::paymentColumns('r'))
                    ->first() : null;

                if (!$sale || (!$is_rejected && strtolower($sale->sale_status) !== 'completed')) {
                    return response()->json(['status' => ['success' => false, 'httpStatus' => 404],
                        'message' => 'Eligible redemption not found.'], 404);
                }
                if ($lockedRow->status !== RewardWalletTemp::STATUS_PENDING
                    && ($is_rejected || $lockedRow->status !== RewardWalletTemp::STATUS_SUCCESS)) {
                    return response()->json(['status' => ['success' => false, 'httpStatus' => 409],
                        'message' => 'This reward has already been processed.'], 409);
                }

                $review = $lockedRow->status === RewardWalletTemp::STATUS_PENDING
                    ? \App\Services\CategoryReview::prepare($sale, $lockedRow, $request, $storeId, (bool) $is_rejected) : [];
                $card = null;
                $result = null;

                if ($is_rejected == 1) {
                    // A rejected cashback must not leave a scratch card behind.
                    if (RewardScratchCard::where('reward_wallet_temp_id', $request->ledger_id)->exists()) {
                        return response()->json([
                            'status' => [
                                'success' => false,
                                'httpStatus' => 409,
                            ],
                            'data' => null,
                            'message' => 'This cashback is already approved and has a scratch card, so it cannot be rejected'
                        ]);
                    }

                    $payload['is_store_approved']  = ($storeId > 0) ? 1 : 0;
                    $payload['approved_by'] = $request->user()->id;
                    $payload['approved_at']   = now();
                    $payload['description']   = $lockedRow->description . ' - ' . $remarks;
                    $payload['status']   = RewardWalletTemp::STATUS_FAILED;
                    RewardWalletTemp::where('id', $request->ledger_id)->where('AgencyID', $AgencyID)->update($payload);
                } else {
                    // Already approved (double click, retry, or an old directly-credited row):
                    // nothing to create, nothing to credit.
                    if ($lockedRow->status === RewardWalletTemp::STATUS_SUCCESS) {
                        $existing = RewardScratchCard::where('reward_wallet_temp_id', $request->ledger_id)->first();

                        return response()->json([
                            'status' => [
                                'success' => true,
                                'httpStatus' => 200,
                            ],
                            'data' => $existing ? ['scratch_card_id' => $existing->id] : null,
                            'message' => 'Cashback already approved'
                        ]);
                    }

                    // No addPoints() here any more - the wallet is credited when the customer scratches.
                    $payload['is_store_approved']  = ($storeId > 0) ? 1 : 0;
                    $payload['approved_by'] = $request->user()->id;
                    $payload['approved_at']   = now();
                    $payload['status']   = RewardWalletTemp::STATUS_SUCCESS;
                    if (!$request->hasFile('uploaded_bill') && !$lockedRow->uploaded_bill && RewardBill::paidAmount($sale) === null) {
                        return response()->json(['status' => ['success' => false, 'httpStatus' => 422],
                            'message' => 'The final payment could not be confirmed. Please check the transaction or attach the original vendor bill.'], 422);
                    }
                    if ($request->hasFile('uploaded_bill') || !$lockedRow->uploaded_bill) {
                        $billUrl = app(RewardBill::class)->save($sale, $request->file('uploaded_bill'));
                    }
                    if ($review) {
                        $payload['points'] = bcdiv((string) $review['points'], '100', 2);
                        $payload['balance_points'] = bcadd(bcsub((string) ($lockedRow->balance_points ?? 0),
                            (string) $lockedRow->points, 2), $payload['points'], 2);
                        $lockedRow->points = $payload['points'];
                    }
                    $payload['uploaded_bill'] = $billUrl ?? $lockedRow->uploaded_bill;
                    RewardWalletTemp::where('id', $request->ledger_id)->where('AgencyID', $AgencyID)->update($payload);

                    $points = (float) $lockedRow->points;
                    if ($points > 0) {
                        $now = now();
                        // One card per approved cashback: firstOrCreate on the unique reward_wallet_temp_id.
                        $card = RewardScratchCard::firstOrCreate(
                            ['reward_wallet_temp_id' => $lockedRow->id],
                            [
                                'AgencyID'      => $lockedRow->AgencyID,
                                'UserSysId'     => $lockedRow->UserSysId,
                                'customer_id'   => $lockedRow->payee_id,
                                'redemption_id' => $lockedRow->redemption_id,
                                'ReferenceNo'   => $lockedRow->ReferenceNo,
                                'amount'        => $points,          // fixed here; never taken from the client
                                'status'        => RewardScratchCard::STATUS_PENDING,
                                'available_at'  => $now,
                                'expires_at'    => $now->copy()->addDays((int) config('scratch_card.expiry_days', 30)),
                            ]
                        );

                        if ($card->wasRecentlyCreated) {
                            // After commit only, and without the amount (it is still hidden).
                            DB::afterCommit(function () use ($card, $lockedRow, $AgencyID) {
                                app(NotifyMasterBellIcon::class)->send(
                                    'scratch_card_available',
                                    'customer',
                                    (int) $lockedRow->payee_id,
                                    (int) $AgencyID,
                                    [
                                        'ref'           => $lockedRow->ReferenceNo,
                                        'card_id'       => $card->id,
                                        'redemption_id' => $lockedRow->redemption_id,
                                        'expires_on'    => $card->expires_at->format('d M Y'),
                                    ],
                                    'scratch_card_available:' . $card->id
                                );
                            });
                        }
                    }

                    $result = $card ? ['scratch_card_id' => $card->id, 'expires_at' => $card->expires_at->toDateTimeString()] : null;
                }

                if ($review) {
                    \App\Services\CategoryReview::record($review, $request->user()->id, $storeId);
                }
                return response()->json([
                    'status' => [
                        'success' => true,
                        'httpStatus' => 200,
                    ],
                    'data' => $result,
                    'message' => 'Reward ledger processed successful'
                ]);
            });
        } catch (\Throwable $th) {
            if ($th instanceof \Illuminate\Validation\ValidationException || $th instanceof \Symfony\Component\HttpKernel\Exception\HttpException) {
                throw $th;
            }
            // An after-commit notification can fail after the receipt is already permanent.
            if ($billUrl && !RewardWalletTemp::whereKey($request->ledger_id)->where('uploaded_bill', $billUrl)->exists()) {
                $this->removeUploadedBill($billUrl);
            }
            report($th);
            return response()->json(['status' => ['success' => false, 'httpStatus' => 500],
                'message' => 'Unable to process this reward. Please try again.'], 500);
        }
    }

    /**
     * Deletes a bill file that was uploaded with a request that then did nothing
     * (same safety check as the catch block: only inside uploads/store_bill/).
     */
    private function removeUploadedBill(?string $billUrl): void
    {
        if (!$billUrl) {
            return;
        }
        $rel = str_replace(rtrim($this->APP_URL, '/') . '/', '', $billUrl);
        if (str_starts_with($rel, 'uploads/store_bill/') && file_exists(public_path($rel))) {
            @unlink(public_path($rel));
        }
    }
    // public function TempRewardProcessed(Request $request)
    // {
    //     $user = $request->user();
    //     $existingBill = RewardWalletTemp::where('id', $request->ledger_id)->value('uploaded_bill');
    //     $validator = Validator::make($request->all(), [
    //         'ledger_id' => [
    //             'required',
    //             'integer',
    //             'exists:reward_wallet_temp,id',
    //             Rule::exists('reward_wallet_temp', 'id')->where(function ($query) use ($user) {
    //                 $AgencyID = ($user->UserType == 1) ? $user->id : $user->AgencyID;
    //                 return $query->where('AgencyID', $AgencyID);
    //             }),
    //         ],
    //         'uploaded_bill' => [
    //             Rule::requiredIf(fn () => (int) $request->is_rejected !== 1 && empty($existingBill)),
    //             'nullable',
    //             'file',
    //             'mimes:png,jpg,jpeg,pdf',
    //             'max:2048', // 2 MB (KB)
    //         ],
    //     ]);
    //     if ($validator->fails()) {
    //         $errors = json_encode($validator->messages());
    //         $errorArray = [];
    //         if (json_decode($errors, 1)) {
    //             foreach (json_decode($errors, 1) as $err) {
    //                 foreach ($err as $errs) {
    //                     $errorArray[] = ($errs);
    //                 }
    //             }
    //         }
    //         return response()->json([
    //             'status' => [
    //                 'success' => false,
    //                 'httpStatus' => 422,
    //             ],
    //             'message' => implode(',', $errorArray),
    //             'error' => $validator->messages(),
    //         ]);
    //     }

    //     $billUrl = null;
    //     try {
    //         $AgencyID = ($request->user()->UserType == 1) ? $request->user()->id : $request->user()->AgencyID;
    //         $UserSysId = $request->user()->id;
    //         $validated = $request->all();

    //         $validated['AgencyID'] = $AgencyID;
    //         $validated['UserSysId'] = $UserSysId;
    //         $validated['status'] = 'PENDING';
    //         $validated['store_id'] = 0;
    //         $authUser = $request->user();

            
    //         if ($authUser instanceof Store) {
    //             $validated['store_id'] = $request->user()->id ?? 0;
    //         }
            
    //         $storeId = ($authUser instanceof Store) ? $authUser->id : $AgencyID;

    //         if ($request->hasFile('uploaded_bill') && (int) ($request->is_rejected ?? 0) !== 1) {
    //         $uploadDir = public_path('uploads/store_bill/' . $storeId);
    //         if (!file_exists($uploadDir)) {
    //             mkdir($uploadDir, 0755, true);
    //         }
    //         $file = $request->file('uploaded_bill');
    //         $fileName = time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
    //         $file->move($uploadDir, $fileName);
    //         $billUrl = $this->APP_URL . '/uploads/store_bill/' . $storeId . '/' . $fileName;
    //         }

    //         return DB::transaction(function () use ($validated, $request,$billUrl) {
    //             $AgencyID = ($request->user()->UserType == 1) ? $request->user()->id : $request->user()->AgencyID;
    //             $RewardWalletTemp = $this->rewardService->getTempRewardDetails($validated['customer_id'] ?? null, $validated['AgencyID'], $validated);
    //             $is_rejected = $request->is_rejected ?? 0;
    //             $remarks = $request->remarks ?? '';
    //             if ($RewardWalletTemp) {
    //                 $RewardInsert = [
    //                     'AgencyID' => $RewardWalletTemp->AgencyID,
    //                     'UserSysId' =>  $RewardWalletTemp->UserSysId,
    //                     "payer_id" => $RewardWalletTemp->payer_id,
    //                     "payee_id" => $RewardWalletTemp->payee_id,
    //                     "points" => $RewardWalletTemp->points ?? 0,
    //                     "RewardMode" => "Earn",
    //                     'PlanType' => 10,
    //                     'redemption_id' => $RewardWalletTemp->redemption_id,
    //                     'ReferenceNo' => $RewardWalletTemp->ReferenceNo,
    //                     'description' => $RewardWalletTemp->description,
    //                     'uploaded_bill' => $billUrl ?? $RewardWalletTemp->uploaded_bill,
    //                 ];
    //                 if ($is_rejected == 1) {
    //                     $result = null;
    //                     $payload['is_store_approved']  = ($validated['store_id'] > 0) ? 1 : 0;
    //                     $payload['approved_by'] = $request->user()->id;
    //                     $payload['approved_at']   = now();
    //                     $payload['description']   = $RewardWalletTemp->description . ' - ' . $remarks;
    //                     $payload['status']   = RewardWalletTemp::STATUS_FAILED;
    //                     RewardWalletTemp::where('id', $request->ledger_id)->where('AgencyID', $AgencyID)->update($payload);
    //                 } else {
    //                     $result = $this->rewardService->addPoints($RewardInsert);
                        
    //                     $payload['is_store_approved']  = ($validated['store_id'] > 0) ? 1 : 0;
    //                     $payload['approved_by'] = $request->user()->id;
    //                     $payload['approved_at']   = now();
    //                     $payload['status']   = RewardWalletTemp::STATUS_SUCCESS;
    //                     $payload['uploaded_bill']     = $billUrl ?? $RewardWalletTemp->uploaded_bill;
    //                     RewardWalletTemp::where('id', $request->ledger_id)->where('AgencyID', $AgencyID)->update($payload);
                    
    //                     // To send notification to customers on approval of cashback
    //                     // $cashbackStoreId = LoyaltyRedemption::where('redemption_id', $RewardWalletTemp->redemption_id)->value('stores_id');

    //                     // DB::afterCommit(function () use ($RewardWalletTemp, $cashbackStoreId, $request) {
    //                     //     GoerOneNotifier::send('cashback_approved', [
    //                     //         'customer_id' => $RewardWalletTemp->payee_id,
    //                     //         'store_id'    => $cashbackStoreId,
    //                     //         'amount'      => $RewardWalletTemp->points ?? 0,
    //                     //         'ref'         => $RewardWalletTemp->ReferenceNo,
    //                     //         'ip'          => $request->ip(),
    //                     //     ]);
    //                     // });
    //                 }

    //                 // Tell the store only when someone else processed it (a store approving its own entry needs no notice)
    //                 if (!($request->user() instanceof Store)) {
    //                     $notifyStoreId = LoyaltyRedemption::where('redemption_id', $RewardWalletTemp->redemption_id)->value('stores_id');
    //                     if ($notifyStoreId) {
    //                         $customer = User::without('details', 'agency', 'symbal')->find($RewardWalletTemp->payee_id);
    //                         $custName = trim(($customer->fname ?? '') . ' ' . ($customer->lname ?? '')) ?: ($customer->name ?? 'Customer');
    //                         $notifyType = ((int) $is_rejected === 1) ? 'cashback_rejected' : 'cashback_released';

    //                         app(NotifyMasterBellIcon::class)->send($notifyType, 'store', (int) $notifyStoreId, (int) $AgencyID, [
    //                             'cashback'      => (float) ($RewardWalletTemp->points ?? 0),
    //                             'customer'      => $custName,
    //                             'ref'           => $RewardWalletTemp->ReferenceNo,
    //                             'redemption_id' => $RewardWalletTemp->redemption_id,
    //                             'remarks'       => $remarks,
    //                         ], $notifyType . ':' . $request->ledger_id);
    //                     }
    //                 }

    //                 return response()->json([
    //                     'status' => [
    //                         'success' => true,
    //                         'httpStatus' => 200,
    //                     ],
    //                     'data' => $result,
    //                     'message' => 'Reward ledger processed successful'
    //                 ]);
    //             } else {
    //                 return response()->json([
    //                     'status' => [
    //                         'success' => false,
    //                         'httpStatus' => 404,
    //                     ],
    //                     'data' => null,
    //                     'message' => 'Reward ledger not found'
    //                 ]);
    //             }
    //         });
    //     } catch (\Throwable $th) {
    //         if ($billUrl) {
    //         $rel = str_replace(rtrim($this->APP_URL, '/') . '/', '', $billUrl);
    //         if (str_starts_with($rel, 'uploads/store_bill/') && file_exists(public_path($rel))) {
    //             @unlink(public_path($rel));
    //         }
    //         }
    //         return [
    //             'status' => [
    //                 'success' => false,
    //                 'httpStatus' => 201,
    //             ],
    //             'message' => $th->getMessage(),
    //         ];
    //     }
    // }
    public function RewardBalance(Request $request)
    {
        $user = $request->user();
        if (isset($request->mode) && $request->mode !== 'web') {
            $validator = Validator::make($request->all(), [
                'customer_id' => [
                    'required',
                    'integer',
                    'exists:users,id',
                    Rule::exists('users', 'id')->where(function ($query) use ($user) {
                        $AgencyID = ($user->UserType == 1) ? $user->id : $user->AgencyID;
                        return $query->where('AgencyID', $AgencyID)->where('WalletStatus', 1);
                    }),
                ]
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
                        'httpStatus' => 422,
                    ],
                    'message' => implode(',', $errorArray),
                    'error' => $validator->messages(),
                    'mode' => $request->mode,
                ]);
            }
        }

        try {
            $AgencyID = ($request->user()->UserType == 1) ? $request->user()->id : $request->user()->AgencyID;
            $UserSysId = $request->user()->id;
            $validated = $request->all();
            $validated['AgencyID'] = $AgencyID;
            return DB::transaction(function () use ($validated) {
                $result = $this->rewardService->getRewardSummary($validated['customer_id'] ?? null, $validated['AgencyID']);
                return response()->json([
                    'status' => [
                        'success' => true,
                        'httpStatus' => 200,
                    ],
                    'data' => $result,
                    'message' => 'Reward balance successful'
                ]);
            });
        } catch (\Throwable $th) {
            return [
                'status' => [
                    'success' => false,
                    'httpStatus' => 201,
                ],
                'message' => $th->getMessage(),
            ];
        }
    }
}
