<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\Voucher\CustomerVoucherResource;
use App\Models\CustomerVoucher;
use App\Models\incorporation_details;
use App\Models\Invoices;
use App\Models\invoices_items;
use App\Models\LoyaltyCard;
use App\Models\LoyaltyProgram;
use App\Models\LoyaltyRedemption;
use App\Models\LoyaltyReward;
use App\Models\LoyaltyUserCard;
use App\Models\mst_currency;
use App\Models\mst_items;
use App\Models\mst_markups;
use App\Models\RewardEarn;
use App\Models\RewardWallet;
use App\Models\Store;
use App\Models\StorePayment;
use App\Models\StoresMapping;
use App\Services\StoreSwipeService;
use App\Services\CategoryCashback;
use App\Models\User;
use App\Models\Users;
use App\Models\Vouchers;
use App\Models\WalletModel;
use App\Services\EmailService;
use App\Services\Notifications\GoerOneNotifier;
use App\Services\NotifyMasterBellIcon;
use App\Services\OtpService;
use App\Services\OzilConnectOtpService;
use App\Services\RewardService;
use App\Services\ReferralService;
use App\Services\Voucher\VoucherRedeemService;
use App\Services\Voucher\WelcomeVoucherService;
use Carbon\Carbon;
use DateTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;
use Mpdf\Mpdf;

// use App\Services\StorePaymentNotifier;
// use App\Services\WhatsappNotification\GoeroneNotificationService;

class LoyaltyController extends Controller
{
    public $APP_URL;

    public $APP_NAME;

    public $API_URL;

    protected $otpService;

    protected $ozilOtp;

    private $rewardService;

    protected $emailService;

    public function __construct(OtpService $otpService, RewardService $rewardService, EmailService $emailService, OzilConnectOtpService $ozilOtp)
    {
        $this->APP_NAME = env('APP_NAME');
        $this->APP_URL = env('APP_URL');
        $this->API_URL = env('API_URL');
        $this->otpService = $otpService;
        $this->ozilOtp = $ozilOtp;
        $this->rewardService = $rewardService;
        $this->emailService = $emailService;
    }

    public function getMaxDiscount(array $slabs, float $amount): float
    {
        foreach ($slabs as $slab) {
            $from = (float) $slab['from'];
            $to = $slab['to'] !== '' && $slab['to'] !== null ? (float) $slab['to'] : null;

            if ($amount >= $from && ($to === null || $amount < $to)) {
                return (float) $slab['max_discount'];
            }
        }

        return 0;
    }

    private function calculateReverse($intAmount, $percentAgencySTax)
    {
        $intAmount = (float) $intAmount;
        $percentAgencySTax = (float) $percentAgencySTax;
        $TaxAmount = ($intAmount - ($intAmount * (100 / (100 + $percentAgencySTax))));
        $NetPrice = ($intAmount - $TaxAmount);

        return ['NetPrice' => $NetPrice, 'TaxAmount' => $TaxAmount];
    }

    private const DISCOUNT_RULE = 'regex:/^[0-9]{1,12}(\.[0-9]{1,2})?$/';

    private const SWIPE_RULES = [
        'voucher_code' => 'nullable|string|max:100',
        'category_payload' => 'nullable|string|max:250',
        'expected_cashback_paise' => 'sometimes|integer|min:0',
        'pg_fee' => 'sometimes|boolean',
        'ref' => 'required|string|max:100',
        'store_id' => 'required|integer|min:1',
        'order_amount' => 'required|integer|min:1|max:2147483647',
        'reward_id' => 'nullable|integer|min:1',
        'expected_discount' => ['sometimes', 'required', self::DISCOUNT_RULE],
        'expected_reward_eligible' => 'sometimes|boolean',
    ];

    private function cashSession(Store $store): string
    {
        $tokenId = $store->currentAccessToken()?->id;
        abort_unless($tokenId, 403);
        return "cash:{$store->AgencyID}:{$store->id}:{$tokenId}";
    }

    public function verifyCashCustomer(Request $request)
    {
        $store = $request->user();
        abort_unless($store instanceof Store && $store->is_active && config('category.enabled'), 403);
        $request->validate(['otp' => 'required|digits:6']);
        $key = $this->cashSession($store);
        $challenge = cache()->get($key.':challenge');
        abort_unless($challenge, 422, 'Request a new customer OTP.');
        $user = User::without('details', 'agency', 'symbal')->where('AgencyID', $store->AgencyID)
            ->where('active', 1)->whereIn('UserType', [0, 2])->findOrFail($challenge['id']);
        abort_unless(hash_equals($challenge['phone'], hash('sha256', (string) $user->mobile))
            && $this->ozilOtp->verify($user->mobile, $request->otp), 422, 'Invalid OTP or mobile number.');
        return cache()->lock($key.':lock', 5)->block(2, function () use ($key, $challenge) {
            abort_unless(cache()->get($key.':challenge') === $challenge, 409, 'Request a new OTP.');
            cache()->forget($key.':challenge');
            cache()->put($key.':verified', $challenge['id'], now()->addMinutes(10));
            return response()->json(['status' => ['success' => true, 'httpStatus' => 200]]);
        });
    }

    public function swipeEligibility(Request $request, StoreSwipeService $swipes)
    {
        $actor = $request->user();
        $cash = $actor instanceof Store;
        $data = $request->validate([
            'store_id' => 'required|integer|min:1',
            'user_id' => $cash ? 'required|integer|min:1' : 'prohibited',
            'expected_customer_id' => $cash ? 'prohibited' : 'sometimes|required|integer|min:1',
            'reserve' => 'sometimes|boolean',
            'bill_ref' => $cash ? 'prohibited' : 'sometimes|string|max:100',
        ]);
        // The preview ID is only an assertion. Never use it to choose the customer.
        if (isset($data['expected_customer_id']) && (int) $data['expected_customer_id'] !== (int) $actor->id) {
            return response()->json([
                'status' => ['success' => false, 'httpStatus' => 409],
                'code' => 'CUSTOMER_SESSION_MISMATCH',
                'message' => 'Your customer session changed. Reopen this customer from Admin.',
            ], 409)->header('Cache-Control', 'private, no-store');
        }
        $reserve = $request->boolean('reserve');
        if ($cash) {
            abort_unless(!$reserve && (int) $actor->id === (int) $data['store_id'], 403);
            $customer = User::without('details', 'agency', 'symbal')->where('AgencyID', $actor->AgencyID)->where('active', 1)
                ->whereIn('UserType', [0, 2])->findOrFail($data['user_id']);
        } else {
            $customer = $actor;
        }
        abort_unless($customer instanceof User && in_array((int) $customer->UserType, [0, 2], true)
            && (int) $customer->active === 1, 403);
        $store = Store::live()->where('AgencyID', $customer->AgencyID)->findOrFail($data['store_id']);
        if ($reserve) {
            $input = $request->validate([
                'expected_discount' => ['required', self::DISCOUNT_RULE],
                'expected_reward_eligible' => 'required|boolean',
            ] + self::SWIPE_RULES);
            $quote = $swipes->synchronized($store, $customer, fn () => $swipes->checkout($store, $customer, $input, true));
            $state = $quote['state'] + [
                'discount' => $quote['discount'],
                'reserved_until' => $quote['expires']
                    ? Carbon::parse($quote['expires'])->toIso8601String() : null,
            ];
        } else {
            $state = $swipes->eligibility($store, $customer);
            $verified = !$cash || (config('category.enabled') && (int) cache()->get($this->cashSession($actor).':verified') === (int) $customer->id);
            $offers = [];
            if ($verified && config('category.enabled') && $state['reward_eligible']) {
                $offers = CategoryCashback::offers($store, $customer);
                $state['category_offers'] = CategoryCashback::publicOffers($offers);
                $state['category_online'] = (bool) config('category.online');
            }
            if (isset($data['bill_ref']) && config('category.enabled')) {
                $bill = StorePayment::where('AgencyID', $store->AgencyID)->where('store_id', $store->id)
                    ->where('reference', $data['bill_ref'])->firstOrFail();
                if ($bill->category_lines) {
                    abort_if($bill->reference !== $data['bill_ref'] || ($bill->customer_id && (int) $bill->customer_id !== (int) $customer->id)
                        || !in_array($bill->status, ['pending', 'initiated'], true) || $bill->expires_at?->isPast(), 409);
                    $state['category_bill'] = CategoryCashback::billPreview($bill->category_lines, $offers, (int) $bill->amount);
                }
            }
        }

        if ($cash) {
            $state = $swipes->storeView($state);
        }

        return response()->json(['status' => ['success' => true, 'httpStatus' => 200], 'data' => $state])
            ->header('Cache-Control', 'private, no-store');
    }

    public function redeemReward(Request $request)
    {
        // Keep the authenticated account separate from the customer being charged.
        $authUser = $request->user();

        if (! $authUser) {
            return response()->json([
                'status' => ['success' => false, 'httpStatus' => 401],
                'message' => 'Unauthenticated.',
            ], 401);
        }

        // A Store model does not have UserType. In that case resolve the customer
        // from the authenticated store's agency and the supplied user_id.
        $isStore = $authUser instanceof Store;

        if ($isStore) {
            $AgencyID = (int) $authUser->AgencyID;

            $user = User::where('AgencyID', $AgencyID)
                ->where('id', $request->user_id)
                ->where('active', 1)
                ->first();

            if (! $user) {
                return response()->json([
                    'status' => [
                        'success' => false,
                        'httpStatus' => 404,
                    ],
                    'message' => 'Customer not found or inactive.',
                ], 404);
            }

            // For store-originated requests, the agency is the system actor.
            $UserSysId = $AgencyID;
        } else {
            // Preserve the existing behaviour for non-store authenticated users.
            $user = $authUser;
            $AgencyID = ((int) $authUser->UserType === 1)
                ? (int) $authUser->id
                : (int) $authUser->AgencyID;
            $UserSysId = (int) $authUser->id;
        }

        // Used for invoice supplier details when the authenticated account is a store.
        $agencyUser = User::find($AgencyID);
        if (isset($request->mep) && $request->mep == 1) {
            $validator = Validator::make($request->all(), [
                'ref' => 'required',
                'membershipId' => 'required|integer|exists:loyalty_program,program_id',

            ]);
        } else {
            $validator = Validator::make($request->all(), [
                'ref' => 'required',
                'order_amount' => 'required|integer|min:1',
                'membershipId' => 'nullable|integer|exists:loyalty_program,program_id',
                'reward_id' => [
                    'nullable',
                    'integer',
                    Rule::exists(LoyaltyReward::class, 'reward_id')
                        ->where(fn ($q) => $q->where('AgencyID', $AgencyID)),
                ],
                'store_id' => [
                    'required',
                    'integer',
                    Rule::exists(Store::class, 'id')
                        ->where(fn ($q) => $q->where('AgencyID', $AgencyID)),
                ],

            ], [
                'order_amount.min' => 'The order amount must be greater than 0.',
                'store_id' => 'Selected store is not found',
            ]);
        }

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
                'error' => $validator->errors(),
            ]);
        }

        // ---- Membership validity check (skip when this request is buying a membership) ----
        $isMembershipPurchase = ((int) ($request->mep ?? 0) === 1) || ((int) ($request->membershipId ?? 0) > 0);

        if (! $isMembershipPurchase) {
            $activeCard = LoyaltyUserCard::where('AgencyID', $user->AgencyID)
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->whereDate('deactivation_date', '>=', today())
                ->exists();

            if (! $activeCard) {
                // Did they ever have a membership? Then it has expired; otherwise they never bought one.
                $hadMembership = LoyaltyUserCard::where('AgencyID', $user->AgencyID)
                    ->where('user_id', $user->id)
                    ->exists();

                return response()->json([
                    'status' => [
                        'success' => false,
                        'httpStatus' => 403,
                    ],
                    'code' => $hadMembership ? 'MEMBERSHIP_EXPIRED' : 'NO_MEMBERSHIP',
                    'message' => $hadMembership
                        ? 'Your membership has expired. Please renew your membership to redeem.'
                        : 'You do not have a membership. Please buy a membership first to redeem.',
                ], 403);
            }
        }

        // vouchers are for online / wallet payments only
        if (! empty($request->voucher_code) && (int) $request->input('is_cash', 0) === 1) {
            return response()->json([
                'status' => ['success' => false, 'httpStatus' => 422],
                'message' => 'Vouchers cannot be used on cash payments.',
            ], 422);
        }

        if ((int) $request->mep === 1) {
            abort_if($isStore || (int) $request->rdm !== 0, 403);
            return $this->processRedemption($request, $user, $AgencyID, $UserSysId, $agencyUser, null, null);
        }

        $input = $request->validate(self::SWIPE_RULES + [
            'is_cash' => 'sometimes|boolean',
            'storeToken' => 'nullable|string',
        ]);
        abort_unless($user instanceof User && in_array((int) $user->UserType, [0, 2], true)
            && (int) $user->active === 1 && $isStore === $request->boolean('is_cash'), 403);
        abort_if($isStore && (int) $authUser->id !== (int) $input['store_id'], 403);
        $store = Store::live()->where('AgencyID', $AgencyID)->findOrFail($input['store_id']);
        if ($request->filled('storeToken')) {
            $token = PersonalAccessToken::findToken($request->storeToken);
            abort_unless($token && $token->tokenable instanceof Store && $token->tokenable->is($store), 403);
        }

        if ($request->filled('category_payload')) {
            abort_if($request->filled('membershipId'), 422,
                'Category cashback requires an existing membership.');
        }
        $swipes = app(StoreSwipeService::class);
        return $swipes->synchronized($store, $user, function () use ($swipes, $input, $store, $request, $user, $AgencyID, $UserSysId, $agencyUser) {
            if ($request->filled('membershipId') && StorePayment::where('AgencyID', $AgencyID)
                ->where('store_id', $store->id)->where('reference', $input['ref'])->first()?->category_lines) {
                abort(422, 'Membership purchases cannot be combined with a category bill.');
            }
            $cashKey = null;
            if (!empty($input['is_cash']) && isset($input['category_payload'])) {
                $cashKey = $this->cashSession($request->user()).':verified';
                abort_unless((int) cache()->get($cashKey) === (int) $user->id, 403, 'Verify the customer again.');
            }
            $quote = $swipes->checkout($store, $user, $input);
            if ($cashKey) {
                abort_unless((int) cache()->pull($cashKey) === (int) $user->id, 403);
            }
            return $this->processRedemption($request, $user, $AgencyID, $UserSysId, $agencyUser, $store, $quote);
        });
    }

    private function processRedemption(Request $request, User $user, int $AgencyID, int $UserSysId, $agencyUser, ?Store $storeData, ?array $quote)
    {
        $authUser = $request->user();
        DB::beginTransaction();
        try {

            $membershipId = $request->membershipId ?? 0;
            $voucher_code = $request->voucher_code ?? null;
            $mep = $request->mep ?? 0;

            $checkUserCardExist = LoyaltyUserCard::with('program')->select('user_card.*', 'loyalty_card.program_id')
                ->leftjoin('loyalty_card', 'loyalty_card.card_id', '=', 'user_card.card_id')
                ->where('user_card.AgencyID', $user->AgencyID)->where('user_card.user_id', $user->id)
                ->where('user_card.status', 'active')->whereDate('user_card.deactivation_date', '>=', today())
                ->when($mep == 1, function ($query) use ($membershipId) {
                    $query->where('loyalty_card.program_id', $membershipId);
                })->first();
            $program_id = isset($checkUserCardExist->program_id) ? $checkUserCardExist->program_id : 0;
            if (!empty($quote['category']) && (int) $program_id !== (int) $quote['category']['offers'][0]['program_id']) {
                DB::rollBack();
                return response()->json(['message' => 'Membership changed. Review the bill.'], 409);
            }
            $card_id = isset($checkUserCardExist->card_id) ? $checkUserCardExist->card_id : 0;

            if (isset($request->membershipId) && $request->membershipId > 0) {
                $LoyaltyProgram = LoyaltyProgram::getMembershipDetails($request->membershipId);
                $welcome_coin = isset($LoyaltyProgram->welcome_coin) ? $LoyaltyProgram->welcome_coin : 0;
                $program_id = isset($checkUserCardExist->program_id) ? $checkUserCardExist->program_id : 0;

                if ($program_id === 0) {
                    $post['cardNumbers'] = [];
                    $post['keyword'] = '';
                    $post['program_id'] = $request->membershipId ?? 0;
                    $UnAssignloyaltycard = LoyaltyCard::getUnAssignloyaltycardAuto($user, 25, $post);
                    $card_id = isset($UnAssignloyaltycard[0]['card_id']) ? $UnAssignloyaltycard[0]['card_id'] : 0;
                    $currentDate = Carbon::now()->format('Y-m-d H:i:s');
                    $twoMonthsLater = Carbon::now()->addMonths(12)->format('Y-m-d H:i:s');
                    $membership_amount = $LoyaltyProgram->membership_amount ?? 0;

                    $testUser = User::with('UserMembership.usercard')->where('id', $user->id)->where('AgencyID', $AgencyID)
                        ->whereIn('UserType', [0, 2])->first();
                    $MembershipCredit = getMembershipCredit($testUser);
                    $MemCrAMount = $MembershipCredit['amount'] ?? 0;
                    if ($membership_amount >= $MemCrAMount) {
                        $membership_amount = ($membership_amount - $MemCrAMount);
                    }

                    // $arrGSTOnAgencyFixMarkUp = $this->calculateServiceTax($membership_amount, 18);
                    // $TotalAmounts = ($arrGSTOnAgencyFixMarkUp['serviceTaxAmount'] + ($membership_amount ?? 0));

                    // $TotalAmount = $TotalAmounts;
                    // $SubTotal = $membership_amount ?? 0;
                    // $DiscountSubTotal = $membership_amount ?? 0;
                    $gstRate = 18;
                    $gstType = (int) ($LoyaltyProgram->gst_type ?? 0); // 0 = inclusive, 1 = exclusive
                    $membership_amount = (float) $membership_amount;

                    if ($gstType === 1) {
                        // Exclusive: GST is added on top of the membership amount
                        $gst = $this->calculateServiceTax($membership_amount, $gstRate);
                        $SubTotal = round($membership_amount, 2);
                        $TotalTaxAmount = round($gst['serviceTaxAmount'], 2);
                        $TotalAmounts = round($SubTotal + $TotalTaxAmount, 2);
                    } else {
                        // Inclusive: amount is already the payable total, so extract the GST from it
                        $rev = $this->calculateReverse($membership_amount, $gstRate);
                        $SubTotal = round($rev['NetPrice'], 2);
                        $TotalAmounts = round($membership_amount, 2);
                        // $SubTotal = round($membership_amount / (1 + $gstRate / 100), 2);
                        $TotalTaxAmount = round($TotalAmounts - $SubTotal, 2);
                    }

                    $TotalAmount = $TotalAmounts;
                    $DiscountSubTotal = $SubTotal;
                    // $TotalTaxAmount = $arrGSTOnAgencyFixMarkUp['serviceTaxAmount'] ?? 0;
                    $ItemName = $LoyaltyProgram->program_name ?? 'Membership';
                    $usereward = $request->ur ?? 0;

                    $Itemid = 0;
                    $mst_items = mst_items::where('name', 'like', '%'.$ItemName.'%')->where(function ($q) use ($AgencyID) {
                        $q->whereNull('AgencyID')
                            ->orWhere('AgencyID', $AgencyID);
                    })->first();
                    if ($usereward == 1) {
                        $RewardSummary = $this->rewardService->getRewardSummary($user->id, $AgencyID);
                        $points_to_redeem = isset($RewardSummary['total_rewardearn']) ? $RewardSummary['total_rewardearn'] : 0;
                        if ($points_to_redeem > $TotalAmount) {
                            $points_to_redeem = $TotalAmount;
                        }
                        $points_to_redeem = $points_to_redeem;

                        $RewardRequest = [
                            'points' => ($points_to_redeem),
                            'description' => 'Used on Loyalty Redeem',
                            'AgencyID' => $AgencyID,
                            'UserSysId' => $UserSysId,
                            'payer_id' => $user->id,
                            'payee_id' => $AgencyID,
                            'RewardMode' => 'Pay',
                            'ReferenceNo' => $request->ref,
                            'PlanType' => 10,
                        ];
                        $redemption = $this->rewardService->transferPoints($RewardRequest);
                        $success = $redemption['success'] ?? 0;
                        $message = isset($redemption['message']) ? $redemption['message'] : 0;
                        if ($success == 1) {
                            $TotalAmount = ($TotalAmount - ($points_to_redeem));
                        }
                        if ($success == 0) {
                            DB::rollback();

                            return response()->json([
                                'status' => [
                                    'success' => false,
                                    'httpStatus' => 1016,
                                ],
                                'message' => $message,
                            ]);
                        }
                    }

                    if ($TotalAmount > 0) {
                        $wallet = [
                            'customer_id' => $user->id,
                            'amount' => round($TotalAmount, 2),
                            'RefrenceNo' => isset($request->ref) ? $request->ref : date('YmdHis'),
                            'PlanType' => 10,
                            'Remark' => 'VIP Membership',
                            'PaymentMode' => $ItemName,
                        ];
                        $WalletBook = WalletModel::bookingUsingWalletBalance($user, $wallet);
                        $currentDate = Carbon::now()->format('Y-m-d H:i:s');
                        Storage::disk('public')->put('logs/membership/'.$currentDate.'_walletDebit.json', json_encode($WalletBook));
                        $status = isset($WalletBook['status']['success']) ? $WalletBook['status']['success'] : 0;
                        $message = isset($WalletBook['message']) ? $WalletBook['message'] : 0;
                        if ($status == 0) {
                            return response()->json([
                                'status' => [
                                    'success' => false,
                                    'httpStatus' => 1015,
                                ],
                                'message' => $message,
                            ]);
                        }
                    }

                    if ($card_id == 0) {
                        $card_number = generateCardNumber($user->AgencyID);
                        $CreateNewcard = [
                            'AgencyID' => $AgencyID,
                            'UserSysId' => $UserSysId,
                            'program_id' => $request->membershipId ?? 0,
                            'status' => 'active',
                            'card_number' => $card_number,
                            'card_type' => 'premium',
                            'issue_date' => $currentDate,
                            'initial_points' => '0',
                            'expiration_date' => $twoMonthsLater,
                        ];
                        $card_id = LoyaltyCard::insertGetId($CreateNewcard);
                    }
                    $cardDetails = LoyaltyCard::getcardDetails($user, $card_id);
                    $card_number = LoyaltyUserCard::createUniqueCardNumber($user);

                    $MasterCardNo = (str_replace(' ', '', ($cardDetails->card_number)));

                    $CreateData = [
                        'AgencyID' => $AgencyID,
                        'UserSysId' => $UserSysId,
                        'user_id' => $user->id,
                        'card_id' => $card_id,
                        'points_balance' => 0,
                        'ref' => $request->ref ?? null,
                        'status' => 'active',
                        'card_number' => $MasterCardNo,
                        // 'card_number' => $MasterCardNo . $card_number['card_no'],
                        'card_no' => $card_number['card_no'],
                        'is_primary_card' => true,
                        'notes' => 'Auto Assign',
                        'activation_date' => $currentDate,
                        'deactivation_date' => $twoMonthsLater,
                    ];
                    if (empty($mst_items)) {
                        $Insert = [
                            'AgencyID' => $AgencyID,
                            'UserSysId' => $UserSysId,
                            'types' => 1,
                            'name' => $ItemName,
                            'HSNCode' => 998599,
                            'TaxPreference' => 1,
                            'SellingPrice' => $SubTotal,
                            'Description' => 'GoerOne Membership '.$ItemName,
                            'taxrate' => 18,
                            'active' => 1,
                            'created_at' => date('Y-m-d H:i:s'),
                            'updated_at' => date('Y-m-d H:i:s'),
                        ];
                        $Itemid = mst_items::insertGetId($Insert);
                    } else {
                        $Itemid = $mst_items->id ?? 0;
                    }
                    $currentDateTime = new DateTime('now');
                    $currentDate = $currentDateTime->format('Y-m-d');
                    $currentDateNote = $currentDateTime->format('d/m/Y');
                    $InvoiceNo = Invoices::generateInvoiceNo(($user->UserType == 1) ? $user->id : $user->AgencyID);
                    $notes = 'Dear Customer,<br>
                        I hope this message finds you well.<br><br>
                        This is a friendly reminder to request that the payment for invoice '.$InvoiceNo.' be made before the due date of '.$currentDateNote.'. Prompt payment would be greatly appreciated and will help us continue providing you with excellent service.<br><br>
                        Please let us know if you have any questions or if there are any issues we can assist with.  <br><br>
                        Thank you for your attention to this matter.';

                    $mst_currency = mst_currency::where('name', 'LIKE', '%'.trim(($request->currency ?? 'INR')).'%')->first();
                    $checkMarkup = mst_markups::where('AgencyID', $user->AgencyID)->where('parent_id', 0)
                        ->where('upgrade_vip', 1)->first();

                    $InvoiceInsert['AgencyID'] = ($user->UserType == 1) ? $user->id : $user->AgencyID;
                    $InvoiceInsert['UserSysId'] = $UserSysId;
                    $InvoiceInsert['customer_id'] = $user->id;
                    $InvoiceInsert['TPSystemID'] = 0;
                    $InvoiceInsert['DueOnReceipt'] = 0;
                    $InvoiceInsert['InvoiceCurrency'] = (isset($mst_currency->id) && ! empty($mst_currency->id)) ? $mst_currency->id : 1;
                    $InvoiceInsert['tdstcsApplied'] = 0;
                    $InvoiceInsert['invoiceNo'] = $InvoiceNo;
                    $InvoiceInsert['SupplierState'] = $agencyUser->details->mst_state_id ?? ($user->details->mst_state_id ?? 0);
                    $InvoiceInsert['InvoiceDueDate'] = date('Y-m-d H:i:s');
                    $InvoiceInsert['InvoiceDate'] = date('Y-m-d');
                    $InvoiceInsert['TotalTds'] = 0;
                    $InvoiceInsert['tds_taxes'] = 0;
                    $InvoiceInsert['tdstaxid'] = 0;
                    $InvoiceInsert['Notes'] = $notes;
                    $InvoiceInsert['TermsCondition'] = '';
                    $InvoiceInsert['discount'] = 0; // isset($data['discount']) ? $data['discount'] : 0;
                    $InvoiceInsert['TotalDiscount'] = 0; // isset($IntTotalDiscount) ? $IntTotalDiscount : 0;
                    $InvoiceInsert['SubTotal'] = isset($SubTotal) ? $SubTotal : 0;
                    $InvoiceInsert['TotalTaxAmount'] = isset($TotalTaxAmount) ? $TotalTaxAmount : 0;
                    $InvoiceInsert['TotalAmount'] = isset($TotalAmount) ? ($TotalAmount) : 0;
                    $InvoiceInsert['TotalAmountRec'] = $TotalAmount;
                    $InvoiceInsert['DiscountSubTotal'] = isset($DiscountSubTotal) ? $DiscountSubTotal : 0;
                    $InvoiceInsert['TaxTypeobj'] = json_encode(['18' => $TotalTaxAmount]);
                    $InvoiceInsert['status'] = 1;
                    $InvoiceInsert['PlanType'] = 4;

                    $InvoiceInsert['created_at'] = date('Y-m-d H:i:s');
                    $InvoiceInsert['updated_at'] = date('Y-m-d H:i:s');

                    $ItemInsert[0]['ItemName'] = $ItemName;
                    $ItemInsert[0]['Quantity'] = 1;
                    $ItemInsert[0]['Rate'] = $SubTotal;
                    $ItemInsert[0]['TaxType'] = 18;
                    $ItemInsert[0]['Amount'] = $SubTotal;
                    $ItemInsert[0]['TaxAmount'] = $TotalTaxAmount;
                    $ItemInsert[0]['TotalDiscount'] = 0;
                    $ItemInsert[0]['discount'] = 0;
                    $ItemInsert[0]['discountedAmount'] = $SubTotal;
                    $ItemInsert[0]['Itemid'] = $Itemid;
                    $ItemInsert[0]['created_at'] = date('Y-m-d H:i:s');
                    $ItemInsert[0]['updated_at'] = date('Y-m-d H:i:s');

                    $invoice_id = Invoices::insertGetId($InvoiceInsert);

                    foreach ($ItemInsert as $key => $rowss) {
                        $Inset = $rowss;
                        $Inset['invoice_id'] = $invoice_id;
                        invoices_items::insertGetId($Inset);
                    }

                    $checkExist = LoyaltyUserCard::where('AgencyID', $user->AgencyID)
                        ->where('user_id', $user->id)->where('card_id', $card_id)->first();
                    if (empty($checkExist)) {
                        app(ReferralService::class)->activate($AgencyID, $user->id, $LoyaltyProgram);
                        LoyaltyUserCard::where('AgencyID', $user->AgencyID)->where('user_id', $user->id)->update(['status' => 'inactive']);
                        $AddCard = LoyaltyUserCard::insertGetId($CreateData);
                    }

                    $updateData['MarketPlaceID'] = (isset($checkMarkup->id) && $checkMarkup->id > 0) ? $checkMarkup->id : 0;
                    $updateData['VIPPaymentStatus'] = 1;
                    $updateData['VIPAgency'] = 1;
                    $updateData['updated_at'] = date('Y-m-d H:i:s');
                    incorporation_details::where('UserSysId', $UserSysId)->where('AgencyID', $AgencyID)->update($updateData);
                    if ($welcome_coin > 0) {
                        $RewardInsert = [
                            'AgencyID' => $AgencyID,
                            'UserSysId' => $UserSysId,
                            'payer_id' => $AgencyID,
                            'payee_id' => $user->id,
                            'points' => $welcome_coin,
                            'RewardMode' => 'Welcome',
                            'PlanType' => 10,
                            'ReferenceNo' => $request->ref ?? '',
                            'description' => 'GoerOne Membership Welcome Reward',
                        ];
                        $this->rewardService->addPoints($RewardInsert);
                    }
                    // welcome voucher(s) of this membership; a failure here must not undo a paid membership
                    try {
                        app(WelcomeVoucherService::class)->issue($user, $AgencyID, (int) $request->membershipId, (string) $request->ref, $twoMonthsLater);
                    } catch (\Throwable $e) {
                        Log::error('Welcome voucher issue failed', ['user_id' => $user->id, 'ref' => $request->ref, 'error' => $e->getMessage()]);
                    }
                    DB::commit();
                    if (isset($request->mep) && $request->mep == 1) {
                        //    Notification for membership purchase
                        //    GoerOneNotifier::send('membership_purchased', [
                        //         'customer_id'     => $user->id,
                        //         'invoice_id'      => $invoice_id,        // <- triggers the PDF attachment
                        //         'membership_name' => $ItemName,          // builder reads membership_name, not membership
                        //         'amount'          => $TotalAmount,       // amount actually paid (after coins)
                        //         'valid_till'      => $twoMonthsLater,
                        //         'ref'             => $request->ref,
                        //         'ip'              => $request->ip(),
                        //         'payment_at'      => Carbon::now()->format('d M Y, h:i A'),
                        //     ]);

                        $checkUserCardExist = LoyaltyUserCard::with('usercard')->select('user_card.*', 'loyalty_card.program_id')
                            ->leftjoin('loyalty_card', 'loyalty_card.card_id', '=', 'user_card.card_id')
                            ->where('user_card.AgencyID', $user->AgencyID)->where('user_card.user_id', $user->id)
                            ->where('user_card.status', 'active')->first();

                        return response()->json([
                            'status' => [
                                'success' => true,
                                'httpStatus' => 200,
                            ],
                            'message' => 'Membership processed success.',
                            'mep' => $request->mep ?? 0,
                            'rdm' => $request->rdm ?? 0,
                            'ref' => $request->ref ?? null,
                            'UserCard' => $checkUserCardExist,
                        ]);
                    }
                } else {
                    $card_id = $checkUserCardExist->card_id;
                }
            }

            $referneceNo = $request->ref ?? null;

            if (!$storeData || !$quote) {
                DB::rollBack();
                return response()->json(['message' => 'Membership already active.'], 409);
            }
            if (DB::transactionLevel() === 0) {
                DB::beginTransaction();
            }
            $Reward = $quote['reward'];
            $result = $quote['pricing'];
            $request->merge(['reward_id' => $Reward->reward_id ?? 0]);

            $rewardtype = isset($Reward->rewardtype) ? $Reward->rewardtype : 0;
            $ordervalue = isset($Reward->ordervalue) ? $Reward->ordervalue : 0;
            $rewardvalue = isset($Reward->rewardvalue) ? $Reward->rewardvalue : 0;
            $max_reward_value = isset($Reward->max_reward_value) ? $Reward->max_reward_value : 0;

            $discount = $result['commission'] ?? 0;
            $store_discount = $result['store_discount'] ?? 0;
            $discountOwner = $result['goerone_discount'] ?? 0;
            $discountCust = $result['customer_discount'] ?? 0;
            if ($rewardtype === 0 && ! ($request->order_amount < $ordervalue)) {
                $rewardEarns = (($request->order_amount * (float) $rewardvalue) / 100);
            } elseif ($rewardtype === 1 && ! ($request->order_amount < $ordervalue)) {
                $rewardEarns = $rewardvalue;
            } else {
                $rewardEarns = 0;
            }
            if (!$quote['state']['reward_eligible']) {
                $rewardEarns = 0;
            }
            if ($rewardEarns > $max_reward_value) {
                $rewardEarns = $max_reward_value;
            }
            if (!empty($quote['category'])) {
                $rewardEarns = $result['cashback'];
            }

            if (! empty($voucher_code)) {
                $dsdsds = app(VoucherRedeemService::class)->validate($user, $voucher_code, ($request->order_amount - $discountCust), $storeData->id, null, (float) $request->order_amount, $referneceNo);
            }

            $request->merge(['discount' => $discount]);
            $request->merge(['user_id' => $user->id]);
            $request->merge(['card_id' => $card_id]);
            $request->merge(['status' => 'SUCCESS']);
            $pgFee = 0;
            // Calculate platform fee only when PG fee is applicable
            if (
                $request->boolean('pg_fee') &&
                $storeData &&
                $storeData->platform_fee_payer === 'store' &&
                (float) $storeData->platform_fee > 0
            ) {
                $platformFeePercent = (float) $storeData->platform_fee;

                $pgFee = round(
                    (((float) $request->order_amount - (float) ($discountCust ?? 0)) * $platformFeePercent) / 100,
                    2
                );
            }

            $WalletBook = null;
            $points_to_redeem = 0;
            $storeCoinDebit = null;
            // The authenticated actor and cash mode have already been matched.
            $isCash = (int) $request->input('is_cash', 0);

            $TotalRewardEarning = RewardEarn::TotalRewardEarning($user, ['user_id' => $request->user_id]);

            $availablereward = isset($TotalRewardEarning->total_rewardearn) ? (float) $TotalRewardEarning->total_rewardearn : 0;
            $rewardrequired = isset($storeData->rewardrequired) ? (float) $storeData->rewardrequired : 0;

            if ($storeData && $storeData->vendortype == 1) {
                $eventDate = Carbon::parse($storeData->event_date);
                $today = Carbon::today();
                if ($eventDate->lt($today)) {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 403,
                        ],
                        'message' => 'This event has already expired',
                    ]);
                }
                $TotalReddemPass = LoyaltyRedemption::where('AgencyID', $AgencyID)->where('stores_id', $storeData->id)->count();
                $Isredeem = LoyaltyRedemption::where('AgencyID', $AgencyID)->where('user_id', $request->user_id)->where('stores_id', $storeData->id)->count();

                if ($TotalReddemPass >= $storeData->noOfPass) {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 403,
                        ],
                        'message' => 'No more pass available',
                    ]);
                }
                if ($Isredeem > 0) {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 403,
                        ],
                        'message' => 'The pass you already swiped for (or downloaded) has been successfully saved. Please check your Pass History to view and use it.',
                    ]);
                }

                if ($availablereward < $rewardrequired) {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 403,
                        ],
                        'message' => 'Insufficient reward balance : to redeem this required at least '.$rewardrequired.' reward points',
                    ]);
                }
            }

            // if ($storeData && $storeData->OTPAllowed == 1) {
            //     $otp = !empty($request->otp) ? $request->otp : 0;
            //     $verified = $this->otpService->verifyOtp($user, $request->phone, $otp);
            // } else {
            $verified = true;
            // }

            if ($verified) {
                $stores_id = (int) $storeData->id;

                if ($stores_id > 0) {
                    // Verify the card belongs to the user
                    $cardExists = DB::table('user_card')
                        ->where(function ($query) use ($user) {
                            if ($user->UserType == 1) {
                                $query->where('user_card.AgencyID', $user->id);
                            } else {
                                $query->where('user_card.UserSysId', $user->id);
                            }
                        })->where('user_id', $request->user_id)->where('user_card.status', 'active')->where('card_id', $request->card_id)->exists();
                    if (! $cardExists) {
                        return response()->json([
                            'status' => [
                                'success' => false,
                                'httpStatus' => 403,
                            ],
                            'message' => 'The specified card does not belong to this user',
                        ]);
                    }
                    $usereward = $request->ur ?? 0;
                    $BookingAmount = ($request->order_amount - $discountCust);
                    if ($isCash == 0) {
                        $walletTransactions = WalletModel::from('wallet as w')->where('w.AgencyID', $AgencyID)
                            ->where('w.customer_id', $user->id)
                            ->where('w.RefrenceNo', $request->ref)
                            ->where('w.PType', 'DR')
                            ->whereNull('w.CreditSystemID')
                            ->where('w.IsCreditPayment', false)
                            ->where('w.is_profit', false)
                            ->exists();
                        if ($walletTransactions) {
                            return response()->json([
                                'status' => [
                                    'success' => false,
                                    'httpStatus' => 4001,
                                ],
                                'message' => 'Redemption already processed.',
                            ]);
                        }
                        $UserCard = LoyaltyUserCard::with('program')->select('user_card.*', 'loyalty_card.program_id')
                            ->leftjoin('loyalty_card', 'loyalty_card.card_id', '=', 'user_card.card_id')
                            ->where('user_card.AgencyID', $user->AgencyID)->where('user_card.user_id', $user->id)
                            ->where('user_card.status', 'active')->whereDate('user_card.deactivation_date', '>=', today())
                            ->when($mep == 1, function ($query) use ($membershipId) {
                                $query->where('loyalty_card.program_id', $membershipId);
                            })->first();
                        // voucher comes off first, coins apply on what is left
                        $redm = [];
                        if (! empty($voucher_code)) {
                            $validate = app(VoucherRedeemService::class)->validate($user, $voucher_code, $BookingAmount, $storeData->id, null, (float) $request->order_amount, $referneceNo);
                            $redm = app(VoucherRedeemService::class)->redeem(
                                $user,
                                $voucher_code,
                                $request->order_amount,
                                'CustomerUsed',
                                $referneceNo,
                                storeId: $storeData->id,
                                expectedAllocation: $quote['allocation'] ?? null,
                                categoryLines: $quote['category']['lines'] ?? []
                            );
                            $BookingAmount = (float) ($validate['payable'] ?? 0);
                        }

                        // $max_coin_usage_percent = ($UserCard->program->max_coin_usage_percent ?? 0);
                        $coinPercent = min(100, max(0, (float) ($UserCard->program->max_coin_usage_percent ?? 0)));

                        if ($usereward == 1) {
                            $RewardSummary = $this->rewardService->getRewardSummary($user->id, $AgencyID);
                            $coinBalance = (float) ($RewardSummary['total_rewardearn'] ?? 0);
                            $coinCap = round(($BookingAmount * $coinPercent) / 100, 2);  // % of ORDER, not balance
                            $points_to_redeem = round(min($coinBalance, $coinCap), 2);
                            // $points_to_redeem = isset($RewardSummary['total_rewardearn']) ? $RewardSummary['total_rewardearn'] : 0;
                            if ($points_to_redeem > $BookingAmount) {
                                $points_to_redeem = $BookingAmount;
                            }
                            // $points_to_redeem = (($points_to_redeem * (float)$max_coin_usage_percent) / 100);
                            if ($points_to_redeem > 0) {
                                $RewardRequest = [
                                    'points' => ($points_to_redeem),
                                    'description' => 'Used on Loyalty Redeem',
                                    'AgencyID' => $AgencyID,
                                    'UserSysId' => $UserSysId,
                                    'payer_id' => $user->id,
                                    'payee_id' => $AgencyID,
                                    'RewardMode' => 'Pay',
                                    'ReferenceNo' => $request->ref,
                                    'PlanType' => 10,
                                ];

                                $redemption = $this->rewardService->transferPoints($RewardRequest);
                                $success = $redemption['success'] ?? 0;
                                $message = isset($redemption['message']) ? $redemption['message'] : 0;
                                if ($success == 1) {
                                    $storeCoinDebit = $redemption['debit_entry'] ?? null;
                                    $BookingAmount = ($BookingAmount - ($points_to_redeem));
                                }
                                if ($success == 0) {
                                    DB::rollback();

                                    return response()->json([
                                        'status' => [
                                            'success' => false,
                                            'httpStatus' => 1016,
                                        ],
                                        'message' => $message,
                                    ]);
                                }
                            }
                        }
                        $wallet = [
                            'customer_id' => $user->id,
                            'amount' => $BookingAmount,
                            'RefrenceNo' => isset($request->ref) ? $request->ref : date('YmdHis'),
                            'PlanType' => 10,
                            'Remark' => 'Redeem at '.($storeData->store_name ?? 'Store'),
                            'PaymentMode' => 'Redeem',
                        ];
                        if ($BookingAmount > 0) {
                            $WalletBook = WalletModel::bookingUsingWalletBalance($user, $wallet);
                            $status = isset($WalletBook['status']['success']) ? $WalletBook['status']['success'] : 0;
                            $message = isset($WalletBook['message']) ? $WalletBook['message'] : 0;
                        } else {
                            $status = 1;
                            $message = '';
                        }

                        if ($status == 0) {
                            DB::rollback();

                            return response()->json([
                                'status' => [
                                    'success' => false,
                                    'httpStatus' => 1015,
                                ],
                                'message' => $message,
                            ]);
                        }
                    }

                    try {
                        $limit = 12;
                        $redem_id = 0;
                        for ($i = 0; $i < $limit; $i++) {
                            $redem_id .= mt_rand(0, 9);
                        }
                        $uploadPath = public_path('uploads/redemption/'.$AgencyID.'/'.$stores_id.'/receipt');

                        // ✅ Create folder if not exists
                        if (! File::exists($uploadPath)) {
                            File::makeDirectory($uploadPath, 0755, true);
                        }
                        // ✅ Check & upload file
                        if ($request->hasFile('receipt')) {
                            $file = $request->file('receipt');
                            // Generate unique file name
                            $fileName = 'receipt_'.time().'_'.Str::random(6).'.'.$file->getClientOriginalExtension();
                            // Move file
                            $file->move($uploadPath, $fileName);
                            // Save path in DB (relative path recommended)
                            $receipt = url('uploads/redemption/'.$AgencyID.'/'.$stores_id.'/receipt/'.$fileName);
                        } else {
                            $receipt = null; // optional
                        }

                        // Call the stored procedure
                        $results = DB::select(
                            'CALL process_redemption(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, @status, @message, @redemption_id)',
                            [
                                $request->user_id,
                                $request->card_id,
                                $request->reward_id,
                                $AgencyID,
                                $UserSysId,
                                ! empty($request->discount) ? $request->discount : 0,
                                ! empty($request->order_amount) ? $request->order_amount : 0,
                                $stores_id,
                                $store_discount,
                                ! empty($discountOwner) ? $discountOwner : 0,
                                ! empty($discountCust) ? $discountCust : 0,
                                ! empty($redem_id) ? 'GTR'.$redem_id : 0,
                                ! empty($receipt) ? $receipt : null,
                                ! empty($referneceNo) ? $referneceNo : null,
                                $pgFee,
                                $isCash,
                            ]
                        );
                        // Get the output parameters
                        $results = DB::select('SELECT @status as status, @message as message, @redemption_id as redemption_id');
                        $status = $results[0]->status;
                        $message = $results[0]->message ?? '';
                        $redemption_id = $results[0]->redemption_id ?? 0;

                        if ($status === 'SUCCESS') {
                            // Restore Laravel's transaction level if the procedure committed internally.
                            if (!DB::connection()->getPdo()->inTransaction()) {
                                DB::rollBack(0);
                                DB::beginTransaction();
                            }
                            if ($storeData && $storeData->vendortype == 1) {

                                $RewardRedeem = [
                                    'points' => ceil($rewardrequired),
                                    'description' => 'Event Pass - '.$storeData->store_name,
                                    'AgencyID' => $AgencyID,
                                    'UserSysId' => $UserSysId,
                                    'payer_id' => $request->user_id,
                                    'payee_id' => $AgencyID,
                                    'RewardMode' => 'Pay',
                                    'PlanType' => 10,
                                    'redemption_id' => $redemption_id,
                                ];
                                $redemption = $this->rewardService->transferPoints($RewardRedeem);
                            }

                            if (!empty($quote['category'])) {
                                DB::table('redemption_categories')->insert(array_map(
                                    fn ($line) => $line + ['agency_id' => $AgencyID, 'redemption_id' => $redemption_id],
                                    $quote['category']['lines']
                                ));
                            }
                            if ($rewardEarns > 0) {
                                $RewardInsert = [
                                    'AgencyID' => $AgencyID,
                                    'UserSysId' => $UserSysId,
                                    'payer_id' => $AgencyID,
                                    'payee_id' => $request->user_id,
                                    'points' => $rewardEarns,
                                    'RewardMode' => 'Earn',
                                    'PlanType' => 10,
                                    'redemption_id' => $redemption_id,
                                    'ReferenceNo' => $request->ref ?? '',
                                    'description' => 'Earn on Redeem - '.($storeData->store_name ?? 'Store'),
                                ];
                                $this->rewardService->addPointsTemp($RewardInsert);
                            }

                            $bill = StorePayment::where('AgencyID',$AgencyID)->where('store_id',$stores_id)
                                ->where('customer_id',$user->id)->where('reference',$referneceNo)
                                ->where('status','initiated')->lockForUpdate()->first();

                            $completed = DB::table('redemption')->where('AgencyID', $AgencyID)
                                ->where('user_id', $user->id)->where('stores_id', $stores_id)
                                ->where('redemption_id', $redemption_id)->where('status', 'completed')
                                ->where('order_amount','>',0)->first();
                            $storeCash = $isCash === 1 && $authUser instanceof Store && (int) $authUser->id === (int) $stores_id;
                            $matchedBill = $bill && $completed
                                && ReferralService::paise((string) $bill->amount) === ReferralService::paise((string) $completed->order_amount);
                            $customerPaid = $isCash === 0 && $authUser instanceof User && (
                                isset($redm['voucher']) || ($matchedBill && (!empty($WalletBook['data']) || $points_to_redeem > 0))
                                || (!$bill && $completed && (int) $authUser->id === (int) $user->id
                                    && $storeData && (int) $storeData->vendortype !== 1
                                    && ReferralService::directStorePaid($completed, (string) $referneceNo,
                                        $WalletBook['data']->id ?? null, $storeCoinDebit->id ?? null))
                            );
                            if ($customerPaid && $matchedBill) {
                                $bill->update(['status' => 'success', 'paid_at' => now(),
                                    'gateway_response' => ['redemption_id' => $redemption_id]]);
                            }
                            if ($completed && ($storeCash || $customerPaid) && $storeData && (int)$storeData->vendortype !== 1
                                && Store::where('AgencyID',$AgencyID)->where('id',$stores_id)->exists()) {
                                app(ReferralService::class)->qualify(
                                    $AgencyID, $user->id, $UserSysId, isset($redm['voucher']) ? 'voucher_redemption' : 'store_bill',
                                    (string)$redemption_id, (string)$completed->order_amount
                                );
                            }

                            app(StoreSwipeService::class)->record(
                                $storeData, $user, $referneceNo, (int) $request->order_amount,
                                $request->reward_id ?: null, $quote, (int) $redemption_id, $rewardEarns > 0 || $discountCust > 0
                            );
                            DB::commit();

                            // bell notifications for the store
                            $notifier = app(NotifyMasterBellIcon::class);
                            $custName = trim(($user->fname ?? '').' '.($user->lname ?? '')) ?: ($user->name ?? 'Customer');
                            // true = the store recorded it itself (cash at the counter): no phone push to the store
                            $byStore = $authUser instanceof Store;

                            $notifier->send('payment_received', 'store', (int) $stores_id, (int) $AgencyID, [
                                'amount' => (float) $request->order_amount,
                                'net_amount' => (float) $request->order_amount - ((float) $discount + (float) $store_discount),
                                'customer' => $custName,
                                'ref' => $referneceNo,
                                'redemption_id' => $redemption_id,
                                'by_store' => $byStore,
                            ], 'payment_received:'.$redemption_id);

                            if ($rewardEarns > 0) {
                                $notifier->send('cashback_pending', 'store', (int) $stores_id, (int) $AgencyID, [
                                    'customer' => $custName,
                                    'ref' => $referneceNo,
                                    'redemption_id' => $redemption_id,
                                    'by_store' => $byStore,
                                ], 'cashback_pending:'.$redemption_id);
                            }

                            // receipt for the customer (bell + push)
                            try {
                                $notifier->send('payment_success', 'customer', (int) $user->id, (int) $AgencyID, [
                                    'amount' => (float) $request->order_amount,
                                    'store' => (string) (Store::where('id', (int) $stores_id)->value('store_name') ?: 'the store'),
                                    'ref' => $referneceNo,
                                    'redemption_id' => $redemption_id,
                                ], 'payment_success:'.$redemption_id);
                            } catch (\Throwable $e) {
                                Log::warning('payment_success notify: '.$e->getMessage());
                            }
                            // For Notification to customer and store
                            // if ((int) ($request->mep ?? 0) !== 1) {
                            //     GoerOneNotifier::send('store_payment', [
                            //         'customer_id' => $user->id,
                            //         'store_id'    => $store->id,
                            //         'amount'      => $request->order_amount,
                            //         'ref'         => $request->ref,
                            //         'ip'          => $request->ip(),
                            //         'payment_at'  => Carbon::now()->format('d M Y, h:i A'),
                            //     ]);
                            // }

                            return response()->json([
                                'status' => [
                                    'success' => true,
                                    'httpStatus' => 200,
                                ],
                                'message' => $message,
                                'results' => $results,
                                'data' => [
                                    'user_id' => $request->user_id,
                                    'card_id' => $request->card_id,
                                    'reward_id' => $request->reward_id,
                                    'StoreId' => $stores_id,
                                    'swipe' => $isCash ? app(StoreSwipeService::class)->storeView($quote['state']) : $quote['state'],
                                    'reward_applied' => $rewardEarns > 0 || $discountCust > 0,
                                    'offer_discount' => $quote['discount'],
                                ],
                                'voucher' => $redm ?? [],
                                'mep' => $request->mep ?? 0,
                                'rdm' => $request->rdm ?? 0,
                                'ref' => $request->ref ?? null,
                            ], 200);
                        } else {
                            DB::rollback();

                            return response()->json([
                                'status' => [
                                    'success' => false,
                                    'httpStatus' => 400,
                                ],
                                'message' => $message,
                                'results' => $results,
                            ]);
                        }
                    } catch (\Exception $e) {
                        DB::rollback();

                        return response()->json([
                            'status' => [
                                'success' => false,
                                'httpStatus' => 500,
                            ],
                            'message' => 'Redemption processing failed',
                        ]);
                    }
                } else {
                    DB::rollback();

                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 202,
                        ],
                        'message' => 'This reward is currently unavailable in your store',
                    ]);
                }
            } else {
                DB::rollback();

                return response()->json([
                    'status' => [
                        'success' => false,
                        'httpStatus' => 400,
                    ],
                    'message' => 'Invalid OTP or mobile number',
                ]);
            }
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => 'Unable to complete redemption. Check your payment status before retrying.',
            ], 400);
        }
    }

    public function redeemRewardDetails(Request $request)
    {
        $user = $request->user();
        abort_unless($user instanceof User && in_array((int) $user->UserType, [0, 2], true), 403);
        $AgencyID = $request->user()->UserType == 1 ? $request->user()->id : $request->user()->AgencyID;

        $validator = Validator::make($request->all(), [
            'referneceNo' => [
                'required',
                'string',
                // Rule::exists(LoyaltyRedemption::class, 'referneceNo')
                //     ->where(fn($q) => $q->where('AgencyID', $AgencyID)->where('user_id', $request->user()->id))
            ],
        ]);
        // GoerOneNotifier::send('membership_purchased', [
        //                 'customer_id'     => 364,
        //                 'invoice_id'      => 1025,        // <- triggers the PDF attachment
        //                 'membership_name' => 'Goerone',          // builder reads membership_name, not membership
        //                 'amount'          => 3675,       // amount actually paid (after coins)
        //                 'valid_till'      => '27-11-2027',
        //                 'ref'             => 'T9QBX87B5V',
        //                 'ip'              => $request->ip(),
        //                 'payment_at'      => Carbon::now()->format('d M Y, h:i A'),
        //             ]);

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
                'error' => $validator->errors(),
            ]);
        }
        $cashPaid = null;
        $coinsUsed = null;
        try {

            $referneceNo = $request->referneceNo ?? null;
            $checkUserCardExist = LoyaltyUserCard::with('usercard')->select('user_card.*', 'loyalty_card.program_id')
                ->leftjoin('loyalty_card', 'loyalty_card.card_id', '=', 'user_card.card_id')
                ->where('user_card.AgencyID', $user->AgencyID)->where('user_card.ref', $referneceNo)->where('user_card.user_id', $request->user()->id)
                ->where('user_card.status', 'active')->first();

            $ReddemPass = LoyaltyRedemption::where('AgencyID', $AgencyID)->where('referneceNo', $referneceNo)
                ->where('user_id', $request->user()->id)->first();

            $UsedVoucher = CustomerVoucher::with('voucher')->where('AgencyID', $AgencyID)->where('used_ref', $referneceNo)
                ->where('customer_id', $request->user()->id)->where('status', 'used')->first();

            $welcomeVouchers = CustomerVoucher::with(['voucher', 'orderItem', 'order'])
                ->where('AgencyID', $AgencyID)
                ->where('customer_id', $user->id)
                ->where('issue_ref', $referneceNo)
                ->get();

            $BalanceTemp = $this->rewardService->getCustomerNetBalanceTemp($request->user()->id, $AgencyID, $referneceNo);
            $Balance = $this->rewardService->getCRTranByReference($request->user(), $referneceNo, $AgencyID);
            $BalanceDR = $this->rewardService->getPaymentReference($referneceNo, $AgencyID, (int) $user->id);
            $convertedData = [];
            if ($BalanceDR) {
                $convertedData = [
                    'id' => $BalanceDR['id'],
                    'AgencyID' => $BalanceDR['AgencyID'],
                    'CreditSystemID' => null,
                    'IsCreditPayment' => false,
                    'is_profit' => 0,
                    'UserSysId' => $BalanceDR['UserSysId'],
                    'customer_id' => $BalanceDR['customer_id'],
                    'PType' => $BalanceDR['type'],
                    'amount' => $BalanceDR['points'],
                    'RefrenceNo' => $BalanceDR['ReferenceNo'],
                    'BalanceAmount' => $BalanceDR['balance_points'],
                    'Remark' => $BalanceDR['description'],
                    'PlanType' => $BalanceDR['PlanType'],
                    'approved' => $BalanceDR['status'] === 'SUCCESS' ? 1 : 0,
                    'TrxId' => null,
                    'PaymentGUID' => null,
                    'PaymentMode' => $BalanceDR['RewardMode'] === 'Pay' ? 'Redeem' : $BalanceDR['RewardMode'],
                    'TDS' => '0.00',
                    'Notes' => null,
                    'PaymentDate' => $BalanceDR['created_at'],
                    'DueDate' => null,
                    'profit_booking_id' => null,
                    'currency' => 'INR',
                    'credit_refund' => 0,
                    'created_at' => $BalanceDR['created_at'],
                ];
            }
            $walletTransactions = WalletModel::from('wallet as w')->where('w.AgencyID', $AgencyID)
                ->where('w.customer_id', $user->id)
                ->where('w.RefrenceNo', $referneceNo)
                ->where('w.PType', 'DR')
                ->whereNull('w.CreditSystemID')
                ->where('w.IsCreditPayment', false)
                ->where('w.is_profit', false)
                ->first();

            $coinsUsed = round((float) RewardWallet::where('AgencyID', $AgencyID)
                ->where('payer_id', $user->id)
                ->where('ReferenceNo', $referneceNo)
                ->where('type', 'DR')
                ->where('RewardMode', 'Pay')
                ->where('status', '!=', 'FAILED')
                ->sum('points'), 2);

            $cashPaid = round((float) ($walletTransactions->amount ?? 0), 2);

            $membershipSummary = null;

            if (! empty($checkUserCardExist)) {
                $program = LoyaltyProgram::getMembershipDetails($checkUserCardExist->program_id);
                $gstRate = 18;
                $gstType = (int) ($program->gst_type ?? 0); // 0 = inclusive, 1 = exclusive
                $listFee = round((float) ($program->membership_amount ?? 0), 2);

                // $cashPaid  = round((float) ($walletTransactions->amount ?? 0), 2);
                // coins spent on this purchase (the "Pay" row, not the Welcome row)
                // $coinsUsed = (!empty($BalanceDR) && ($BalanceDR['RewardMode'] ?? '') === 'Pay')
                //     ? round((float) $BalanceDR['points'], 2) : 0;

                $totalPayable = round($cashPaid + $coinsUsed, 2);                 // incl. GST, after credit, before coins
                $taxable = round($totalPayable / (1 + $gstRate / 100), 2);   // GST-excluded value
                $gstAmount = round($totalPayable - $taxable, 2);

                // fee after credit: inclusive plans compare on gross, exclusive plans on the pre-GST base
                $feeAfterCredit = $gstType === 1 ? $taxable : $totalPayable;
                $creditUsed = max(0, round($listFee - $feeAfterCredit, 2));

                $membershipSummary = [
                    'gst_type' => $gstType,
                    'gst_rate' => $gstRate,
                    'list_fee' => $listFee,
                    'credit_used' => $creditUsed,
                    'taxable' => $taxable,
                    'gst_amount' => $gstAmount,
                    'total_payable' => $totalPayable,
                    'coins_used' => $coinsUsed,
                    'cash_paid' => $cashPaid,
                ];
            }

            return response()->json([
                'status' => [
                    'success' => true,
                    'httpStatus' => 200,
                ],
                'message' => 'Success',
                'cashback_status' => ($BalanceTemp > 0) ? false : true,
                'cashback' => ($BalanceTemp > 0) ? $BalanceTemp : $Balance,
                'data' => $ReddemPass,
                'swipe_result' => $ReddemPass ? app(StoreSwipeService::class)->result(
                    $user, (int) $ReddemPass->stores_id, $referneceNo, (int) $ReddemPass->redemption_id
                ) : null,
                'transactions' => ! empty($walletTransactions) ? $walletTransactions : $convertedData,
                'payment' => empty($walletTransactions) ? false : true,
                'rdm' => empty($ReddemPass) ? false : true,
                'mep' => empty($checkUserCardExist) ? false : true,
                'UserCard' => $checkUserCardExist,
                'UsedVoucher' => ($UsedVoucher) ? true : false,
                'membership_summary' => $membershipSummary,
                'coins_used' => $coinsUsed,
                'cash_paid' => $cashPaid,
                'VoucherAmount' => $UsedVoucher ? $UsedVoucher->faceValue() : 0,
                'welcome_vouchers' => CustomerVoucherResource::collection($welcomeVouchers),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => [
                    'success' => true,
                    'httpStatus' => 500,
                ],
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    public function calculateServiceTax($intAmount, $percentAgencySTax)
    {
        $intAmount = (float) $intAmount;
        $intNetSTax = (($intAmount * (float) $percentAgencySTax) / 100);
        $BasePriceWithSTax = $intNetSTax + $intAmount;
        $arrSerciceTax = [
            'BasePrice' => $intAmount,
            'serviceTaxAmount' => $intNetSTax,
            'BasePriceWithSTax' => $BasePriceWithSTax,
            'ServiceTaxPercentage' => $percentAgencySTax,
        ];

        return $arrSerciceTax;
    }

    public function loyaltyCard(Request $request)
    {
        try {
            if ($request->isMethod('post')) {

                $cardNumbers = isset($request->cardNumbers) ? $request->cardNumbers : [];
                $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
                $user = $request->user();
                $post['cardNumbers'] = $cardNumbers;
                $result = LoyaltyCard::getloyaltycard($user, $perPage, $post);
                if ($user && $result) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'data' => $result,
                    ]);
                } else {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 500,
                        ],
                        'message' => 'Oops something went wrong',
                    ]);
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function loyaltyCardUnAssign(Request $request)
    {
        try {
            if ($request->isMethod('post')) {

                $cardNumbers = isset($request->cardNumbers) ? $request->cardNumbers : [];
                $keyword = isset($request->keyword) ? $request->keyword : null;
                $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
                $user = $request->user();
                $post['cardNumbers'] = $cardNumbers;
                $post['keyword'] = $keyword;
                $result = LoyaltyCard::getUnAssignloyaltycardAuto($user, $perPage, $post);
                if ($user && $result) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'data' => $result,
                    ]);
                } else {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 500,
                        ],
                        'message' => 'Oops something went wrong',
                    ]);
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function loyaltyUserCard(Request $request)
    {
        try {
            if ($request->isMethod('post')) {
                $Filter = isset($request->Filter) ? $request->Filter : [];
                $cardNumbers = isset($request->cardNumbers) ? $request->cardNumbers : [];
                $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
                $user = $request->user();
                $post['cardNumbers'] = $cardNumbers;
                $post['Filter'] = $Filter;
                $result = LoyaltyUserCard::getloyaltyUserCard($user, $perPage, $post);
                if ($user && $result) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'data' => $result,
                        'UserType' => UserType(),
                    ]);
                } else {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 500,
                        ],
                        'message' => 'Oops something went wrong',
                    ]);
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function loyaltyReward(Request $request)
    {
        try {
            if ($request->isMethod('post')) {
                $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
                $user = $request->user();
                $result = LoyaltyReward::getloyaltyReward($user, $perPage, $request->only(['created_by', 'status', 'keyword']));
                if ($user && $result) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'data' => $result,
                    ]);
                } else {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 500,
                        ],
                        'message' => 'Oops something went wrong',
                    ]);
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function loyaltyRewardPrent(Request $request, $parent_id)
    {
        try {
            if ($request->isMethod('post')) {
                $user = $request->user();
                $result = LoyaltyReward::getloyaltyRewardParent($user, $parent_id);
                if ($user && $result) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'data' => $result,
                    ]);
                } else {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 500,
                        ],
                        'message' => 'Oops something went wrong',
                    ]);
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function storeReward(Request $request)
    {
        try {
            if ($request->isMethod('post')) {

                $stores_id = (isset($request->stores_id) && $request->stores_id > 0) ? $request->stores_id : 0;
                $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
                $user = $request->user();
                $post['stores_id'] = $stores_id;
                $result = LoyaltyReward::getStoreReward($user, $perPage, $post);
                if ($user && $result) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'data' => $result,
                    ]);
                } else {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 500,
                        ],
                        'message' => 'Oops something went wrong',
                    ]);
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function getRedemptionHistory(Request $request)
    {
        try {

            if ($request->isMethod('post')) {
                $validator = Validator::make($request->all(), [
                    'storeToken' => 'required',
                ], [
                    'storeToken' => "Token can't be null.",
                ]);
                if ($validator->fails()) {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 422,
                        ],
                        'message' => 'Validation failed',
                        'error' => $validator->errors(),
                    ]);
                }
                $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
                $user = $request->user();
                $accessToken = PersonalAccessToken::findToken($request->storeToken);
                if (! $accessToken) {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 401,
                        ],
                        'message' => 'Unauthorized Store',
                    ]);
                }
                $AgencyID = ($user->UserType == 1) ? $user->id : $user->AgencyID;
                $post['stores_id'] = $accessToken->tokenable_id;
                $post['AgencyID'] = $AgencyID;

                $result = LoyaltyRedemption::getloyaltyRedemtion($user, $perPage, $post);

                if ($user && $result) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'data' => $result,
                    ]);
                } else {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 500,
                        ],
                        'message' => 'Oops something went wrong',
                    ]);
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function getRedemptionHistoryCustomer(Request $request)
    {
        try {

            if ($request->isMethod('post')) {
                $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
                $user = $request->user();
                // pr($user);
                // die;
                $post['stores_id'] = 0;
                $AgencyID = ($user->UserType == 1) ? $user->id : $user->AgencyID;
                $post['AgencyID'] = $AgencyID;
                $result = LoyaltyRedemption::getloyaltyRedemtionCustomer($user, $perPage, $post);
                $total = RewardEarn::where('AgencyID', $AgencyID)->where('user_id', $user->id)->sum('rewardearn');
                if ($user && $result) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'reward_earn' => round($total, 2),
                        'data' => $result,
                    ]);
                } else {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 500,
                        ],
                        'message' => 'Oops something went wrong',
                    ]);
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function getRedemptionHistoryAll(Request $request)
    {
        try {

            if ($request->isMethod('post')) {
                $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
                $user = $request->user();
                $post['stores_id'] = 0;
                $post['customer_history'] = $user instanceof User && in_array((string) $user->UserType, ['0', '2'], true);
                $AgencyID = ($user->UserType == 1) ? $user->id : $user->AgencyID;
                $post['AgencyID'] = $AgencyID;
                $result = LoyaltyRedemption::getloyaltyRedemtion($user, $perPage, $post);
                if ($user && $result) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'data' => $result,
                    ]);
                } else {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 500,
                        ],
                        'message' => 'Oops something went wrong',
                    ]);
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function getLoyaltyProgram(Request $request)
    {
        try {
            if ($request->isMethod('post')) {
                $user = $request->user();
                $result = LoyaltyProgram::where('is_active', 1)->get();
                if ($user && $result) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'data' => $result,
                    ]);
                } else {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 500,
                        ],
                        'message' => 'Oops something went wrong',
                    ]);
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function addcard(Request $request)
    {
        try {
            if ($request->isMethod('post')) {
                $user = $request->user();
                $validator = Validator::make($request->all(), [
                    'program_id' => 'required',
                    'status' => 'required',
                    'card_type' => 'required|max:191',
                    'card_number' => 'required',
                    'issue_date' => 'required',
                    'expiration_date' => 'required',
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

                    // print_r($errorArray);
                    return response()->json([
                        'status' => false,
                        'httpStatus' => 201,
                        'message' => implode(',', $errorArray),
                        'error' => $validator->messages(),
                    ]);
                } else {
                    $CreateData = [
                        'AgencyID' => $request->user()->UserType == 1 ? $request->user()->id : $request->user()->AgencyID,
                        'UserSysId' => $request->user()->id,
                        'program_id' => $request->program_id,
                        'status' => $request->status,
                        'card_number' => $request->card_number,
                        'card_type' => $request->card_type,
                        'issue_date' => $request->issue_date,
                        'initial_points' => $request->initial_points,
                        'expiration_date' => $request->expiration_date,
                    ];
                    $card_id = (isset($request->card_id) && $request->card_id > 0) ? $request->card_id : 0;
                    if ($card_id > 0) {
                        LoyaltyCard::where('card_id', $card_id)->update($CreateData);
                        $AddCard = $card_id;
                        $message = 'Edited card successfully!';
                    } else {
                        $AddCard = LoyaltyCard::insertGetId($CreateData);
                        $message = 'Add card successfully!';
                    }

                    if ($user && $AddCard) {
                        return response()->json([
                            'status' => [
                                'success' => true,
                                'httpStatus' => 200,
                            ],
                            'message' => $message,
                            'data' => $AddCard,
                        ]);
                    } else {
                        return response()->json([
                            'status' => [
                                'success' => false,
                                'httpStatus' => 500,
                            ],
                            'message' => 'Oops something went wrong',
                        ]);
                    }
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function addreward(Request $request)
    {
        DB::beginTransaction();
        try {
            if ($request->isMethod('post')) {

                // return response()->json([
                //     'status' => [
                //         'success' => false,
                //         'httpStatus' => 500,
                //     ],
                //     'data' => $request->all(),
                //     'program_id' => explode(',', $request->program_id),
                //     'message' => 'Oops something went wrong',
                // ]);
                $user = $request->user();
                // pr($request->file('reward_logo'));
                // die('ddd');
                $adminRule = isset($user->UserType) ? 'required' : 'nullable';
                $validator = Validator::make($request->all(), [
                    'program_id' => 'required',
                    // Store users are always mapped to their own store, so they don't send a store list.
                    'stores_id' => isset($user->UserType) ? 'required' : 'nullable',
                    'is_active' => 'required',
                    'reward_name' => 'required|max:191',
                    'description' => 'required',
                    // Reward deal values
                    'ordervalue' => 'sometimes|nullable|numeric|gte:0',
                    'dealvalue' => 'required|numeric|gt:0',
                    // GoerOne discount fields are checked below, only when discount_enabled includes GoerOne.
                    'custvalue' => 'nullable|numeric|min:0|max:100',
                    'goerone_discount_type' => 'nullable|in:0,1',
                    'store_disc_type' => 'nullable|in:0,1',
                    'store_disc_value' => 'nullable|numeric|min:0',
                ]);
                $slabs = [];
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

                    // print_r($errorArray);
                    return response()->json([
                        'status' => false,
                        'httpStatus' => 201,
                        'message' => implode(',', $errorArray),
                        'error' => $validator->messages(),
                    ]);
                } else {

                    $isStoreUser = ! isset($user->UserType);

                    $fail = function ($message) {
                        DB::rollback();

                        return response()->json([
                            'status' => ['success' => false, 'httpStatus' => 422],
                            'message' => $message,
                        ]);
                    };

                    // discount_enabled: 0 = GoerOne, 1 = Store, 2 = Both, null = no customer discount.
                    // Admin sends it directly; a store user can only switch its own (store) part on or off.
                    $custValue = 0.0;
                    $goeroneDiscType = 0;         // 0 = percentage, 1 = fixed
                    $goeroneDiscSource = LoyaltyReward::DISCOUNT_SOURCE_COMMISSION; // 0 = commission (default), 1 = order amount
                    $ownerValue = 0;          // GoerOne keeps the whole commission unless a customer discount is set
                    $storeDiscType = 0;
                    $storeDiscValue = 0.0;
                    $storeSlabs = [];

                    if ($isStoreUser) {
                        $goeroneOn = false;
                        $storeOn = filter_var($request->store_disc_enabled, FILTER_VALIDATE_BOOLEAN);
                    } else {
                        $goeroneOn = LoyaltyReward::goeroneEnabled($request->discount_enabled);
                        $storeOn = LoyaltyReward::storeEnabled($request->discount_enabled);
                    }

                    if ($goeroneOn) {
                        $goeroneDiscType = (int) $request->goerone_discount_type === 1 ? 1 : 0;
                        $goeroneDiscSource = (int) $request->goerone_discount_source === LoyaltyReward::DISCOUNT_SOURCE_ORDER
                            ? LoyaltyReward::DISCOUNT_SOURCE_ORDER
                            : LoyaltyReward::DISCOUNT_SOURCE_COMMISSION;
                        $custValue = (float) $request->custvalue;
                        if ($custValue <= 0) {
                            return $fail('Enter the customer discount.');
                        }
                        if ($goeroneDiscType === 0 && $custValue > 100) {
                            return $fail('Customer discount must be between 0% and 100%.');
                        }
                        // GoerOne share is not asked any more: the remainder for percentage, none for a fixed amount
                        // $ownerValue = $goeroneDiscType === 0 ? 100 - $custValue : 0;
                        $ownerValue = 0;

                        [$slabs, $slabError] = LoyaltyReward::normalizeSlabs(
                            $request->maxdiscount_slabs,
                            $goeroneDiscType,
                            $custValue
                        );
                        if ($slabError) {
                            return $fail($slabError);
                        }
                    }

                    if (! $isStoreUser && ! $goeroneOn && ! $storeOn && ! ((float) $request->rewardvalue > 0)) {
                        return $fail('Enable at least one customer discount (GoerOne or Store) or set a cashback value.');
                    }

                    if ($storeOn && $isStoreUser) {
                        $storeDiscType = (int) $request->store_disc_type === 1 ? 1 : 0;
                        $storeDiscValue = (float) $request->store_disc_value;
                        if ($storeDiscValue <= 0) {
                            return $fail('Enter store discount value.');
                        }
                        if ($storeDiscType === 0 && $storeDiscValue > 100) {
                            return $fail('Store discount must be between 0% and 100%.');
                        }

                        [$storeSlabs, $storeSlabError] = LoyaltyReward::normalizeSlabs(
                            $request->store_maxdiscount_slabs,
                            $storeDiscType,
                            $storeDiscValue
                        );
                        if ($storeSlabError) {
                            return $fail('Store discount - '.$storeSlabError);
                        }
                    }

                    $isStoreUser = ! isset($user->UserType);
                    $AgencyID = isset($user->UserType) && $user->UserType == 1 ? $user->id : $user->AgencyID;
                    $UserSysId = $isStoreUser ? $user->AgencyID : $user->id;
                    $storeId = $isStoreUser ? $user->id : null;

                    // $AgencyID = $request->user()->UserType == 1 ? $request->user()->id : $request->user()->AgencyID;
                    $reward_id = (isset($request->reward_id) && $request->reward_id > 0) ? $request->reward_id : 0;
                    $parent_id = (isset($request->parent_id) && $request->parent_id > 0) ? $request->parent_id : 0;

                    $categoryId = $request->input('category_service_id');
                    $protected = LoyaltyReward::where('AgencyID', $AgencyID)->whereIn('reward_id', array_filter([$reward_id, $parent_id]));
                    if ((clone $protected)->where('isMultipleReward', 1)->exists()) {
                        return $fail('System rewards cannot be edited.');
                    }
                    if (!$request->has('category_service_id')) {
                        $categoryId = $protected->value('category_service_id');
                    }
                    if ($categoryId && !config('category.enabled')) {
                        return $fail('Category cashback is not enabled.');
                    }
                    if ($categoryId && (($isStoreUser ? !($user instanceof Store) : (int) $user->UserType !== 1)
                        || $goeroneOn || $storeOn || !is_scalar($categoryId) || !ctype_digit((string) $categoryId)
                        || (!$isStoreUser && (!is_numeric($request->rewardvalue) || $request->rewardvalue <= 0 || $request->max_reward_value <= 0)))) {
                        return $fail('Choose an active category and a capped cashback offer without instant discounts.');
                    }
                    if ($categoryId) {
                        $stores = is_string($request->stores_id) ? json_decode($request->stores_id, true) : null;
                        $stores = $isStoreUser ? [['id' => $user->id]] : $stores;
                        $ids = is_array($stores) ? array_column($stores, 'id') : [];
                        if (!$ids || count($ids) !== count($stores)
                            || array_filter($ids, fn ($id) => !is_scalar($id) || !ctype_digit((string) $id))
                            || Store::where('AgencyID', $AgencyID)->whereIn('id', $ids)->count() !== count($ids)
                            || !\App\Models\ServiceMaster::assigned($AgencyID, $ids)->where('status', 1)->lockForUpdate()->find($categoryId)) {
                            return $fail('Select valid stores belonging to your agency.');
                        }
                    }
                    // ---- Store-created / approval rules ----------------------------------
                    $isEdit = $reward_id > 0;
                    $rootId = $parent_id > 0 ? $parent_id : $reward_id; // parent row of the program group
                    $creatorStoreId = $isEdit ? LoyaltyReward::getCreatedByStore($reward_id) : null;
                    $isStoreCreated = ! empty($creatorStoreId);
                    if ($categoryId && $isStoreCreated && array_map('intval', $ids) !== [(int) $creatorStoreId]) {
                        return $fail('Choose a category for the original store.');
                    }
                    $preservedStatus = [];

                    if ($isStoreUser && $isEdit && (! $isStoreCreated || (int) $creatorStoreId !== (int) $user->id)) {
                        // Rewards created by admin (or by another store) are read-only for stores.
                        DB::rollback();

                        return response()->json([
                            'status' => ['success' => false, 'httpStatus' => 403],
                            'message' => 'This reward has been created by admin. If you want to change it, please contact admin.',
                        ]);
                    }

                    if (! $isStoreUser && $isStoreCreated) {
                        // Admin editing a store-created reward: status is only changed from the approval page.
                        $rootRow = LoyaltyReward::where('reward_id', $rootId)->where('AgencyID', $AgencyID)->first();
                        if ($rootRow) {
                            $preservedStatus = [
                                'is_active' => in_array((int) $rootRow->approval_status, [0, 2], true)
                                    ? $rootRow->is_active
                                    : (int) $request->is_active,
                                'approval_status' => $rootRow->approval_status,
                                'reject_reason' => $rootRow->reject_reason,
                            ];
                        }
                    }
                    // -----------------------------------------------------------------------

                    if ($isStoreUser) {
                        // Keep whatever admin already decided for GoerOne; only the store part is the store's to change.
                        $existingEnabled = $isEdit
                            ? LoyaltyReward::where('AgencyID', $AgencyID)->where('reward_id', $rootId)->value('discount_enabled')
                            : null;
                        $discountEnabled = $categoryId ? null : LoyaltyReward::buildDiscountEnabled(LoyaltyReward::goeroneEnabled($existingEnabled), $storeOn);
                    } else {
                        $discountEnabled = LoyaltyReward::buildDiscountEnabled($goeroneOn, $storeOn);
                    }

                    if ($request->program_id && explode(',', $request->program_id)) {
                        $parentId = 0;
                        foreach (explode(',', $request->program_id) as $key => $value) {
                            $exists = LoyaltyReward::where('parent_id', $parent_id)->where('reward_id', $reward_id)->where('program_id', $value)->where('AgencyID', $AgencyID)->exists();

                            $CreateData = [
                                'category_service_id' => $categoryId ?: null,
                                'AgencyID' => $request->user()->UserType == 1 ? $request->user()->id : $request->user()->AgencyID,
                                'UserSysId' => $UserSysId,
                                'program_id' => $value, // $request->program_id,
                                // 'stores_id' => $request->stores_id,
                                // Store-created rewards always start inactive until admin approves.
                                'is_active' => $isStoreUser ? 0 : $request->is_active,
                                'points_required' => $request->points_required,
                                'reward_name' => $request->reward_name,
                                // 'stock_quantity' => 0,
                                'description' => $request->description,
                                'start_date' => (isset($request->start_date) && ! empty($request->start_date) && $request->start_date !== 'null') ? $request->start_date : null,
                                'end_date' => (isset($request->end_date) && ! empty($request->end_date) && $request->end_date !== 'null') ? $request->end_date.' 23:59:00' : null,
                                'dealtype' => isset($request->dealtype) ? (int) $request->dealtype : 0,
                                'rewardtype' => isset($request->rewardtype) ? (int) $request->rewardtype : 0,
                                'dealvalue' => isset($request->dealvalue) ? (float) $request->dealvalue : 0,
                                'ownervalue' => $ownerValue,
                                'custvalue' => $custValue,
                                'ordervalue' => isset($request->ordervalue) ? (float) $request->ordervalue : 0,
                                'rewardvalue' => isset($request->rewardvalue) ? (float) $request->rewardvalue : 0,
                                'maxdiscount_slabs' => json_encode($slabs),
                                'discount_enabled' => $discountEnabled,
                                'goerone_discount_type' => $goeroneDiscType,
                                'goerone_discount_source' => $goeroneDiscSource,
                                'store_disc_type' => $storeDiscType,
                                'store_disc_value' => $storeDiscValue,
                                'store_maxdiscount_slabs' => json_encode($storeSlabs),
                                'max_reward_value' => isset($request->max_reward_value) ? (float) $request->max_reward_value : 0,
                            ];
                            if ($isStoreUser) {
                                // Store users must never overwrite admin-controlled fields.
                                $CreateData = array_diff_key(
                                    $CreateData,
                                    array_flip(LoyaltyReward::ADMIN_ONLY_FIELDS)
                                );
                            } else {
                                $CreateData = array_diff_key($CreateData, array_flip([
                                    'store_disc_type',
                                    'store_disc_value',
                                    'store_maxdiscount_slabs',
                                ]));
                            }
                            if ($isStoreUser) {
                                // New or edited store rewards require admin approval.
                                $CreateData['approval_status'] = 0;
                                $CreateData['is_active'] = 0;
                                $CreateData['reject_reason'] = null;
                            } elseif (! empty($preservedStatus)) {
                                $CreateData = array_merge($CreateData, $preservedStatus);
                            }
                            $imagePath = '';
                            if ($request->hasFile('reward_logo')) {
                                $image = $request->file('reward_logo');
                                $originalName = $request->file('reward_logo')->getClientOriginalName();
                                $originalName = cleanImageName($originalName);
                                $imageName = $originalName.'_'.time().'_'.uniqid().'.'.$image->getClientOriginalExtension();
                                // $imageName = $originalName; //. '.' . $image->getClientOriginalExtension();
                                $image->move(public_path('uploads/reward'), $imageName);
                                $imagePath = 'uploads/reward/'.$imageName;
                            }
                            if (! empty($imagePath)) {
                                $CreateData['reward_logo'] = $this->APP_URL.'/'.$imagePath;
                            }

                            if ($reward_id > 0 && $exists) {
                                $CreateData['updated_at'] = date('Y-m-d H:i:s');
                                LoyaltyReward::where('AgencyID', $AgencyID)->where('reward_id', $reward_id)->update($CreateData);
                                $insertGetId = $reward_id;
                                $message = 'Edited reward successfully!';
                            } else {
                                if ($parent_id > 0) {
                                    $exists = LoyaltyReward::where('parent_id', $parent_id)->where('reward_id', $reward_id)->where('AgencyID', $AgencyID)->exists();
                                }
                                if ($exists) {
                                    $CreateData['updated_at'] = date('Y-m-d H:i:s');
                                    LoyaltyReward::where('AgencyID', $AgencyID)->where('reward_id', $reward_id)->update($CreateData);
                                    $insertGetId = $reward_id;
                                    $message = 'Edited reward successfully!';
                                } else {
                                    $CreateData['created_at'] = date('Y-m-d H:i:s');
                                    $CreateData['updated_at'] = date('Y-m-d H:i:s');
                                    if ($reward_id > 0) {
                                        $CreateData['parent_id'] = ($parent_id > 0) ? $parent_id : $reward_id;
                                    } else {
                                        $CreateData['parent_id'] = $parentId;
                                    }

                                    // New membership on an existing reward: inherit what this request doesn't carry
                                    if ($rootId > 0) {
                                        $root = LoyaltyReward::where('AgencyID', $AgencyID)
                                            ->where('reward_id', $rootId)->first();
                                        if ($root) {
                                            $inherit = [
                                                'store_disc_type' => $root->store_disc_type,
                                                'store_disc_value' => $root->store_disc_value,
                                                'store_maxdiscount_slabs' => $root->getRawOriginal('store_maxdiscount_slabs'),
                                            ];
                                            if ($isStoreUser) {
                                                // keep admin's deal values instead of resetting them to 0
                                                foreach (LoyaltyReward::ADMIN_ONLY_FIELDS as $f) {
                                                    $inherit[$f] = $root->getRawOriginal($f);
                                                }
                                                $inherit['discount_enabled'] = $root->discount_enabled;
                                            }
                                            if (empty($imagePath)) {
                                                $inherit['reward_logo'] = $root->reward_logo;
                                            }
                                            // request values win; root only fills what's missing
                                            $CreateData = $CreateData + array_diff_key($inherit, $CreateData);
                                        }
                                    }

                                    if ($isStoreUser) {
                                        $CreateData += LoyaltyReward::ADMIN_FIELD_DEFAULTS;
                                    }
                                    $insertGetId = LoyaltyReward::insertGetId($CreateData);
                                    if ($reward_id > 0) {
                                        $parentId = ($parent_id > 0) ? $parent_id : $reward_id;
                                    } else {
                                        if ($key == 0) {
                                            $parentId = $insertGetId;
                                        }
                                    }
                                    $message = 'Add reward successfully!';
                                }
                            }

                            // if ($user && $insertGetId) {
                            //     if ($request->stores_id) {

                            //         $MappingUpdate['isdelete'] = 1;
                            //         $MappingUpdate['updated_at'] = date('Y-m-d H:i:s');
                            //         StoresMapping::where('reward_id', $insertGetId)->where('AgencyID', $AgencyID)->update($MappingUpdate);
                            //         $stores_ids = json_decode($request->stores_id, 1);
                            //         foreach ($stores_ids as $vl) {
                            //             $Mapping = [
                            //                 'AgencyID' => $request->user()->UserType == 1 ? $request->user()->id : $request->user()->AgencyID,
                            //                 'UserSysId' => $request->user()->id,
                            //                 'stores_id' => $vl['id'],
                            //                 'store_name' => $vl['store_name'],
                            //                 'reward_id' => $insertGetId,
                            //             ];

                            //             $Mapping['created_at'] = date('Y-m-d H:i:s');
                            //             $Mapping['updated_at'] = date('Y-m-d H:i:s');
                            //             StoresMapping::insertGetId($Mapping);
                            //         }
                            //     }
                            //     DB::commit();
                            // }
                            if ($user && $insertGetId) {
                                if ($request->stores_id || $isStoreUser) {

                                    $stores_ids = json_decode($request->stores_id ?? '[]', true) ?: [];

                                    if ($isStoreUser) {
                                        // Store user: only ever touches its own mapping; the name comes from the DB, not the request.
                                        $ownStoreName = Store::where('id', $user->id)->value('store_name') ?? ($stores_ids[0]['store_name'] ?? '');
                                        foreach ([['id' => $user->id, 'store_name' => $ownStoreName]] as $vl) {
                                            $mapping = StoresMapping::where(
                                                'reward_id',
                                                $insertGetId
                                            )
                                                ->where('AgencyID', $AgencyID)
                                                ->where('stores_id', $user->id)
                                                ->where('isdelete', 0)
                                                ->first();

                                            if ($mapping) {
                                                $mapping->store_name = $vl['store_name'];
                                                $mapping->updated_by_store = $user->id;
                                                $mapping->updated_at = date('Y-m-d H:i:s');
                                                $mapping->save();
                                            } else {
                                                // Create a mapping for this store if none exists.
                                                StoresMapping::insert([
                                                    'AgencyID' => $AgencyID,
                                                    'UserSysId' => $AgencyID,
                                                    'stores_id' => $user->id,
                                                    'store_name' => $vl['store_name'],
                                                    'reward_id' => $insertGetId,
                                                    'created_by_store' => $user->id,
                                                    'created_at' => date('Y-m-d H:i:s'),
                                                    'updated_at' => date('Y-m-d H:i:s'),
                                                    'isdelete' => 0,
                                                ]);
                                            }
                                        }
                                    } elseif ($isStoreCreated) {
                                        // Admin editing a store-created reward: store assignment is locked.
                                        // Only a newly created child (program) row needs mappings, copied from the parent.
                                        $hasMapping = StoresMapping::where('reward_id', $insertGetId)->where('isdelete', 0)->exists();
                                        if (! $hasMapping) {
                                            foreach (StoresMapping::where('reward_id', $rootId)->where('isdelete', 0)->get() as $m) {
                                                StoresMapping::insert([
                                                    'AgencyID' => $m->AgencyID,
                                                    'UserSysId' => $m->UserSysId,
                                                    'stores_id' => $m->stores_id,
                                                    'store_name' => $m->store_name,
                                                    'reward_id' => $insertGetId,
                                                    'created_by_store' => $m->created_by_store,
                                                    'created_at' => date('Y-m-d H:i:s'),
                                                    'updated_at' => date('Y-m-d H:i:s'),
                                                ]);
                                            }
                                        }
                                    } else {
                                        // Existing agency/user behavior.
                                        $MappingUpdate = [
                                            'isdelete' => 1,
                                            'updated_at' => date('Y-m-d H:i:s'),
                                        ];

                                        StoresMapping::where('reward_id', $insertGetId)
                                            ->where('AgencyID', $AgencyID)
                                            ->update($MappingUpdate);

                                        foreach ($stores_ids as $vl) {
                                            StoresMapping::insert([
                                                'AgencyID' => $AgencyID,
                                                'UserSysId' => $user->id,
                                                'stores_id' => $vl['id'],
                                                'store_name' => $vl['store_name'],
                                                'reward_id' => $insertGetId,
                                                'created_at' => date('Y-m-d H:i:s'),
                                                'updated_at' => date('Y-m-d H:i:s'),
                                            ]);
                                        }
                                    }
                                }

                                DB::commit();
                            } else {
                                DB::rollback();

                                return response()->json([
                                    'status' => [
                                        'success' => false,
                                        'httpStatus' => 500,
                                    ],
                                    'message' => 'Oops something went wrong',
                                ]);
                            }
                        }

                        if (! $isStoreUser && $isStoreCreated) {
                            LoyaltyReward::syncAdminFields($AgencyID, $rootId, [
                                'rewardtype' => (int) $request->rewardtype,
                                'rewardvalue' => (float) $request->rewardvalue,
                                'max_reward_value' => (float) $request->max_reward_value,
                                'custvalue' => $custValue,
                                'ownervalue' => $ownerValue,
                                'discount_enabled' => $discountEnabled,
                                'goerone_discount_type' => $goeroneDiscType,
                                'goerone_discount_source' => $goeroneDiscSource,
                                'maxdiscount_slabs' => json_encode($slabs),
                            ]);
                        }

                        if ($isStoreUser) {
                            if ($isEdit) {
                                // Reset the reward and all its program rows to pending approval.
                                LoyaltyReward::where('AgencyID', $AgencyID)
                                    ->where(function ($q) use ($rootId) {
                                        $q->where('reward_id', $rootId)
                                            ->orWhere('parent_id', $rootId);
                                    })
                                    ->update([
                                        'approval_status' => 0,
                                        'is_active' => 0,
                                        'reject_reason' => null,
                                    ]);
                            }

                            $message = ($isEdit ? 'Reward updated' : 'Reward created')
                                .' and sent for admin approval. It stays inactive until admin approves it.';
                        }

                        return response()->json([
                            'status' => [
                                'success' => true,
                                'httpStatus' => 200,
                            ],
                            'message' => $message,
                            'data' => $insertGetId,
                        ]);
                    }
                }
            }
        } catch (\Throwable $th) {
            DB::rollback();

            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    /**
     * Admin approval queue (store-created rewards).
     * POST: status = pending | rejected | approved | all, per_page
     */
    public function rewardApprovalList(Request $request)
    {
        try {
            $user = $request->user();
            if (! LoyaltyReward::canApprove($user)) {
                return response()->json([
                    'status' => ['success' => false, 'httpStatus' => 403],
                    'message' => 'Only admin can view reward approvals.',
                ]);
            }

            $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
            $status = in_array($request->status, ['pending', 'rejected', 'approved', 'all'], true) ? $request->status : 'pending';
            $result = LoyaltyReward::getApprovalList($user, $perPage, $status);

            return response()->json([
                'status' => ['success' => true, 'httpStatus' => 200],
                'message' => 'Success',
                'data' => $result,
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => ['success' => false, 'httpStatus' => 500],
                'message' => $th->getMessage(),
            ]);
        }
    }

    /** POST: reward_id */
    public function approveReward(Request $request)
    {
        try {
            $user = $request->user();
            if (! LoyaltyReward::canApprove($user)) {
                return response()->json([
                    'status' => ['success' => false, 'httpStatus' => 403],
                    'message' => 'Only admin can approve rewards.',
                ]);
            }

            $validator = Validator::make($request->all(), ['reward_id' => 'required|integer']);
            if ($validator->fails()) {
                return response()->json([
                    'status' => ['success' => false, 'httpStatus' => 422],
                    'message' => $validator->errors()->first(),
                ]);
            }

            [$ok, $message] = DB::transaction(fn () =>
                LoyaltyReward::setApprovalStatus($user, (int) $request->reward_id, true));

            return response()->json([
                'status' => ['success' => $ok, 'httpStatus' => $ok ? 200 : 422],
                'message' => $message,
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => ['success' => false, 'httpStatus' => 500],
                'message' => $th->getMessage(),
            ]);
        }
    }

    /**
     * Store deactivates its own approved reward.
     * POST: reward_id
     */
    public function deactivateReward(Request $request)
    {
        try {
            $user = $request->user();

            // Store users do not have UserType in the existing auth convention.
            if (! $user || isset($user->UserType)) {
                return response()->json([
                    'status' => [
                        'success' => false,
                        'httpStatus' => 403,
                    ],
                    'message' => 'Only store users can use this action.',
                ]);
            }

            $validator = Validator::make($request->all(), [
                'reward_id' => 'required|integer|min:1',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => [
                        'success' => false,
                        'httpStatus' => 422,
                    ],
                    'message' => $validator->errors()->first(),
                ]);
            }

            $AgencyID = $user->AgencyID;
            $rewardId = (int) $request->reward_id;

            $row = LoyaltyReward::where('AgencyID', $AgencyID)
                ->where('reward_id', $rewardId)
                ->first();

            if (! $row) {
                return response()->json([
                    'status' => [
                        'success' => false,
                        'httpStatus' => 404,
                    ],
                    'message' => 'Reward not found.',
                ]);
            }

            // Resolve a child row to its root reward.
            $rootId = $row->parent_id > 0
                ? $row->parent_id
                : $row->reward_id;

            // A store may only deactivate rewards created by that same store.
            $createdByStore = LoyaltyReward::getCreatedByStore($rootId);

            if ((int) $createdByStore !== (int) $user->id) {
                return response()->json([
                    'status' => [
                        'success' => false,
                        'httpStatus' => 403,
                    ],
                    'message' => 'You can only deactivate rewards created by your store.',
                ]);
            }

            $root = LoyaltyReward::where('AgencyID', $AgencyID)
                ->where('reward_id', $rootId)
                ->first();

            if (! $root || (int) $root->approval_status !== 1) {
                return response()->json([
                    'status' => [
                        'success' => false,
                        'httpStatus' => 422,
                    ],
                    'message' => 'Only approved rewards can be deactivated.',
                ]);
            }

            // Change activation only. Approval remains approved (1).
            LoyaltyReward::where('AgencyID', $AgencyID)
                ->where(function ($q) use ($rootId) {
                    $q->where('reward_id', $rootId)
                        ->orWhere('parent_id', $rootId);
                })
                ->update([
                    'is_active' => 0,
                ]);

            return response()->json([
                'status' => [
                    'success' => true,
                    'httpStatus' => 200,
                ],
                'message' => 'Reward deactivated successfully.',
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    /** POST: reward_id, reject_reason (required) */
    public function rejectReward(Request $request)
    {
        try {
            $user = $request->user();
            if (! LoyaltyReward::canApprove($user)) {
                return response()->json([
                    'status' => ['success' => false, 'httpStatus' => 403],
                    'message' => 'Only admin can reject rewards.',
                ]);
            }

            $validator = Validator::make($request->all(), [
                'reward_id' => 'required|integer',
                'reject_reason' => 'required|string|max:1000',
            ], [
                'reject_reason.required' => 'Please enter a reason for rejecting this reward.',
            ]);
            if ($validator->fails()) {
                return response()->json([
                    'status' => ['success' => false, 'httpStatus' => 422],
                    'message' => $validator->errors()->first(),
                ]);
            }

            [$ok, $message] = LoyaltyReward::setApprovalStatus($user, (int) $request->reward_id, false, trim($request->reject_reason));

            return response()->json([
                'status' => ['success' => $ok, 'httpStatus' => $ok ? 200 : 422],
                'message' => $message,
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => ['success' => false, 'httpStatus' => 500],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function assigncard(Request $request)
    {
        try {
            if ($request->isMethod('post')) {
                $user = $request->user();
                $validator = Validator::make($request->all(), [
                    'user_id' => 'required',
                    'card_id' => 'required',
                    'status' => 'required|max:191',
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

                    // print_r($errorArray);
                    return response()->json([
                        'status' => false,
                        'httpStatus' => 201,
                        'message' => implode(',', $errorArray),
                        'error' => $validator->messages(),
                    ]);
                } else {
                    $AgencyID = $request->user()->UserType == 1 ? $request->user()->id : $request->user()->AgencyID;
                    $cardDetails = LoyaltyCard::getcardDetails($user, $request->card_id);
                    $card_number = LoyaltyUserCard::createUniqueCardNumber($user);
                    $MasterCardNo = (str_replace(' ', '', ($cardDetails->card_number)));

                    $CreateData = [
                        'AgencyID' => $request->user()->UserType == 1 ? $request->user()->id : $request->user()->AgencyID,
                        'UserSysId' => $request->user()->id,
                        'user_id' => $request->user_id,
                        'card_id' => $request->card_id,
                        'points_balance' => (isset($request->points_balance) && ! empty($request->points_balance)) ? $request->points_balance : 0,
                        'status' => $request->status,
                        'card_number' => $MasterCardNo,
                        // 'card_number' => $MasterCardNo . $card_number['card_no'],
                        'card_no' => $card_number['card_no'],
                        'is_primary_card' => $request->is_primary_card,
                        'notes' => ! empty($request->notes) ? $request->notes : '',
                        'activation_date' => (isset($request->activation_date) && ! empty($request->activation_date) && $request->activation_date !== 'null') ? $request->activation_date : null,
                        'deactivation_date' => (isset($request->deactivation_date) && ! empty($request->deactivation_date) && $request->deactivation_date !== 'null') ? $request->deactivation_date.' 23:59:00' : null,
                    ];

                    $checkExist = LoyaltyUserCard::where('AgencyID', $AgencyID)->where('user_id', $request->user_id)->where('card_id', $request->card_id)->first();

                    if ($checkExist && $request->is_edit == 1) {
                        unset($CreateData['card_number']);
                        unset($CreateData['card_no']);
                        $AddCard = LoyaltyUserCard::where('AgencyID', $AgencyID)->where('user_id', $request->user_id)->where('card_id', $request->card_id)->update($CreateData);
                        $message = 'Update successfully!';
                    } elseif (empty($checkExist) && $request->is_edit == 0) {
                        $checkExistUser = LoyaltyUserCard::where('AgencyID', $AgencyID)->where('user_id', $request->user_id)->first();

                        $checkExistCard = LoyaltyUserCard::where('AgencyID', $AgencyID)->where('card_id', $request->card_id)->first();
                        if ($checkExistCard) {
                            return response()->json([
                                'status' => [
                                    'success' => false,
                                    'httpStatus' => 501,
                                ],
                                'message' => 'The selected card is already assigned to other customer.!',
                            ]);
                        }

                        if ($checkExistUser) {
                            // pr($CreateData);
                            // pr($checkExistUser);

                            // die;
                            $AddCard = LoyaltyUserCard::where('AgencyID', $AgencyID)->where('user_id', $request->user_id)->update($CreateData);
                            $message = 'Update successfully!';
                        } else {
                            $AddCard = LoyaltyUserCard::insertGetId($CreateData);
                            $message = 'Assign successfully!';
                        }
                    } else {
                        $checkExistCard = LoyaltyUserCard::where('card_id', $request->card_id)->first();
                        if ($checkExistCard) {
                            return response()->json([
                                'status' => [
                                    'success' => false,
                                    'httpStatus' => 501,
                                ],
                                'message' => 'The selected card is already assigned to other customer.!',
                            ]);
                        }
                        if ($checkExist) {
                            return response()->json([
                                'status' => [
                                    'success' => false,
                                    'httpStatus' => 501,
                                ],
                                'message' => 'The selected card is already assigned to the chosen customer.!',
                            ]);
                        } else {
                            $AddCard = LoyaltyUserCard::insertGetId($CreateData);
                            $message = 'Assign successfully!';
                        }
                    }

                    if ($user) {
                        return response()->json([
                            'status' => [
                                'success' => true,
                                'httpStatus' => 200,
                            ],
                            'message' => $message,
                            'data' => $AddCard,
                        ]);
                    } else {
                        return response()->json([
                            'status' => [
                                'success' => false,
                                'httpStatus' => 501,
                            ],
                            'message' => 'Oops something went wrong',
                        ]);
                    }
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function validateusercard(Request $request)
    {
        try {
            if ($request->isMethod('post')) {
                $user = $request->user();
                $validator = Validator::make($request->all(), [
                    'store_id' => 'required',
                    'card_number' => 'required',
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

                    // print_r($errorArray);
                    return response()->json([
                        'status' => false,
                        'httpStatus' => 201,
                        'message' => implode(',', $errorArray),
                        'error' => $validator->messages(),
                    ]);
                } else {

                    $cardDetails = LoyaltyUserCard::getloyaltyUserCardDetails($user, $request->all());
                    // pr($cardDetails);
                    // die;
                    if ($user && $cardDetails) {
                        return response()->json([
                            'status' => [
                                'success' => true,
                                'httpStatus' => 200,
                            ],
                            'message' => 'Success',
                            'data' => $cardDetails,
                        ]);
                    } else {
                        return response()->json([
                            'status' => [
                                'success' => false,
                                'httpStatus' => 500,
                            ],
                            'message' => 'This loyalty card is either inactive or has not been properly configured with an associated reward. Kindly verify the reward status in the reward list',
                        ]);
                    }
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function validateCustomer(Request $request)
    {
        try {
            if ($request->isMethod('post')) {
                $user = $request->user();
                if ($user instanceof Store && (int) $user->id !== (int) $request->store_id) {
                    return response()->json(['message' => 'Invalid store.'], 403);
                }
                $validator = Validator::make($request->all(), [
                    'store_id' => 'required',
                    'mobile' => 'required',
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

                    // print_r($errorArray);
                    return response()->json([
                        'status' => false,
                        'httpStatus' => 201,
                        'message' => implode(',', $errorArray),
                        'error' => $validator->messages(),
                    ]);
                } else {
                    $AgencyID = $user->UserType == 1 ? $user->id : $user->AgencyID;
                    $mobile = $request->mobile ?? '';
                    $otp_required = $request->otp_required ?? false;
                    $customer = User::without('details', 'agency', 'symbal')->where('GoerOne', 1)->where('AgencyID', $AgencyID)->where('mobile', $mobile)->first();
                    if ($customer) {
                        $request->merge([
                            'customer_id' => strtoupper($customer->id),
                        ]);
                        $cardDetails = LoyaltyUserCard::getvalidateCustomer($user, $request->all());

                        if ($user && $cardDetails) {
                            $requestId = null;
                            if ($otp_required) {
                                // OTP now generated/sent through OzilConnect (same as StoreAuthController).
                                // Old local OTP + email flow kept below, commented, to be used later.
                                // $user = User::where('id', $AgencyID)->where('active', 1)->first();
                                // $ipAddress = $request->ip();
                                // $OTPS = random_int(100000, 999999);
                                // $data = ['OTPS' => $OTPS, 'logo' => GetLogo($user)];
                                // $subject = 'OTP for User Account Verification';
                                // $body = view('emails.otp_send', $data)->render();
                                // $this->emailService->sendEmail($user, $customer->email, $subject, $body, $ipAddress);
                                // $message = "Dear User, your OTP for CRM access is " . $OTPS . ". DO NOT SHARE the OTP. If you did not request an OTP contact us on our support number. Team CRMOZC";
                                // $otpRequest = $this->otpService->generateOtpNew($user, $mobile, $message, $ipAddress, $OTPS);

                                $otpRequest = $this->ozilOtp->generate($mobile);
                                if (! $otpRequest['success']) {
                                    return response()->json([
                                        'status' => [
                                            'success' => false,
                                            'httpStatus' => 502,
                                        ],
                                        'message' => $otpRequest['message'],
                                    ]);
                                }
                                $requestId = $otpRequest['request_id'];
                                if ($user instanceof Store && config('category.enabled')) {
                                    $key = $this->cashSession($user);
                                    cache()->forget($key.':verified');
                                    cache()->put($key.':challenge', ['id' => (int) $customer->id,
                                        'phone' => hash('sha256', (string) $mobile), 'nonce' => bin2hex(random_bytes(16))], now()->addMinutes(5));
                                }
                            }

                            return response()->json([
                                'status' => [
                                    'success' => true,
                                    'httpStatus' => 200,
                                ],
                                'message' => 'Success',
                                'cash_challenge' => $user instanceof Store && config('category.enabled') && $otp_required,
                                'request_id' => $requestId,
                                'data' => $cardDetails,
                            ]);
                        } else {
                            return response()->json([
                                'status' => [
                                    'success' => false,
                                    'httpStatus' => 500,
                                ],
                                'message' => 'This loyalty card is either inactive or has not been properly configured with an associated reward. Kindly verify the reward status in the reward list',
                            ]);
                        }
                    } else {
                        return response()->json([
                            'status' => [
                                'success' => false,
                                'httpStatus' => 500,
                            ],
                            'message' => 'Customer not found',
                        ]);
                    }
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function getRedemptionReport(Request $request)
    {
        try {

            if ($request->isMethod('post')) {
                $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
                $post['stores_id'] = 0;
                $user = $request->user();
                $result = LoyaltyRedemption::getloyaltyRedemtionReport($user, $perPage, $post);
                // pr($result);
                // die('d');
                if ($user && $result) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'data' => $result,
                    ]);
                } else {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 500,
                        ],
                        'message' => 'Oops something went wrong',
                    ]);
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function getRedemptionReportCustomer(Request $request)
    {
        try {

            if ($request->isMethod('post')) {
                $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
                $user = $request->user();
                $result = LoyaltyRedemption::getlRedemtionReportCustomer($user, $perPage);
                // pr($result);
                // die('d');
                if ($user && $result) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'data' => $result,
                    ]);
                } else {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 500,
                        ],
                        'message' => 'Oops something went wrong',
                    ]);
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function getRedemptionReportReward(Request $request)
    {
        try {

            if ($request->isMethod('post')) {
                $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
                $user = $request->user();
                $result = LoyaltyRedemption::getlRedemtionReportReward($user, $perPage);
                // pr($result);
                // die('d');
                if ($user && $result) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'data' => $result,
                    ]);
                } else {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 500,
                        ],
                        'message' => 'Oops something went wrong',
                    ]);
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function getRedemptionReportApp(Request $request)
    {
        try {

            if ($request->isMethod('post')) {
                $validator = Validator::make($request->all(), [
                    'storeToken' => 'required',
                ], [
                    'storeToken' => "Token can't be null.",
                ]);
                if ($validator->fails()) {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 422,
                        ],
                        'message' => 'Validation failed',
                        'error' => $validator->errors(),
                    ]);
                }
                $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
                $user = $request->user();
                $accessToken = PersonalAccessToken::findToken($request->storeToken);
                if (! $accessToken) {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 401,
                        ],
                        'message' => 'Unauthorized Store',
                    ]);
                }
                $post['stores_id'] = $accessToken->tokenable_id;
                $AgencyID = ($user->UserType == 1) ? $user->id : $user->AgencyID;
                $post['AgencyID'] = $AgencyID;

                $result = LoyaltyRedemption::getloyaltyRedemtionReport($user, $perPage, $post);

                if ($user && $result) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'data' => $result,
                    ]);
                } else {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 500,
                        ],
                        'message' => 'Oops something went wrong',
                    ]);
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function getStoreRedemption(Request $request)
    {
        $store = $request->user();
        abort_unless($store instanceof Store && $store->is_active && $store->id > 0 && $store->AgencyID > 0
            && !\App\Models\StoreStaff::idFromRequest($request), 403);

        $filters = $request->validate([
            'per_page' => 'sometimes|integer|min:1|max:100',
            'page' => 'sometimes|integer|min:1',
            'customer_id' => 'nullable|integer|min:0',
            'referneceNo' => 'nullable|string|max:255',
            'FromDate' => 'nullable|date',
            'ToDate' => 'nullable|date',
        ]);

        return response()->json([
            'status' => ['success' => true, 'httpStatus' => 200],
            'message' => 'Success',
            'data' => LoyaltyRedemption::StoreRedeemLedger($store, $filters['per_page'] ?? 25, $filters, true),
        ]);
    }

    public function customerReward(Request $request)
    {
        try {
            if ($request->isMethod('post')) {
                $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
                $user = $request->user();

                $result = LoyaltyReward::getCustomerReward($user, $perPage);
                //  pr($result);
                //  pr($user);
                // die;
                if ($user && $result) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'data' => $result,
                    ]);
                } else {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 500,
                        ],
                        'message' => 'No record found',
                    ]);
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function printPass(Request $request, $redem_id)
    {
        $AgencyID = $request->user()->UserType == 1 ? $request->user()->id : $request->user()->AgencyID;
        $UserSysId = $request->user()->id;
        $DownloadData = LoyaltyRedemption::DownloadEventPass($request->user(), $redem_id);
        $action = isset($request->action) ? $request->action : 1;
        $data = $DownloadData;
        ini_set('memory_limit', '1G');
        $html = view('Event.printPass', $data)->render();
        // echo ($html);
        // pr($DownloadData);
        // die;
        $mpdf = new Mpdf([
            'tempDir' => __DIR__.'/tmp',
            'mode' => 'utf-8',
            'displayDefaultOrientation' => false,
            'format' => 'A4',
        ]);
        $mpdf->AddPageByArray([
            'margin_top' => 0,
            'margin_bottom' => 0,
            'margin_left' => 0,
            'margin_right' => 0,
        ]);
        $mpdf->defaultfooterline = false;
        // $mpdf->setFooter('{PAGENO}');
        // $mpdf->SetWatermarkText('CONFIRMED');
        $mpdf->showWatermarkText = false;
        // $mpdf->setFooter('{PAGENO} / {nb}');
        $mpdf->WriteHTML($html);

        $filename = $redem_id.'.pdf';

        $header = [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ];
        $destinationPath = public_path('storage/upload/hotel/');

        // Ensure the folder exists
        if (! file_exists($destinationPath)) {
            mkdir($destinationPath, 0777, true);
        }
        file_put_contents($destinationPath.$filename, $mpdf->Output($filename, 'S'));
        // Storage::disk('public')->put($destinationPath  . $filename, $mpdf->Output($filename, "S"));
        // Get file back from storage with the give header informations
        // $path = public_path('storage/' . $filename);
        $path = $destinationPath.$filename;

        if ($action == 1) {
            return response()->make($mpdf->Output($filename, 'S'), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$filename.'"',
            ]);
        } else {
            return response()->download($path, '', $header);
        }
        // pr($DownloadData);
        // die;
        pr($redemption_id);
        exit;
    }

    public function cityService(Request $request)
    {
        try {
            $city = trim($request->city ?? '');

            // `city` present -> auto-detect's exact serviceability check.
            // `city` empty   -> store-backed city search / top-N popular list.
            return $city !== ''
                ? $this->resolveCityServiceability($request)
                : $this->searchServiceableCities($request);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }

    private function resolveCityServiceability(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'city' => 'required|string|max:191',
            'state' => 'nullable|string|max:191',
            'country' => 'nullable|string|max:191',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 201,
                ],
                'message' => $validator->errors()->first(),
            ]);
        }

        $city = trim($request->city);
        $country = trim($request->country ?? '');
        $user = $request->user();
        $AgencyID = $user->UserType == 1 ? $user->id : $user->AgencyID;

        $query = Store::select(
            'stores.id',
            'stores.store_name',
            'stores.city',
            'static_cities.id as matched_city_id',
            'static_cities.cityName',
            'static_cities.fullRegionName'
        )
            ->join('static_cities', 'stores.city', '=', 'static_cities.id')
            ->whereRaw('LOWER(static_cities.cityName) = ?', [strtolower($city)])
            ->where('stores.AgencyID', $AgencyID);

        if ($country !== '') {
            $query->whereRaw('LOWER(static_cities.countryName) = ?', [strtolower($country)]);
        }

        $matchedRow = $query->first();

        $isServiceable = (bool) $matchedRow;
        $matchedStore = null;
        $matchedCity = null;

        if ($matchedRow) {
            $matchedStore = [
                'id' => $matchedRow->id,
                'store_name' => $matchedRow->store_name,
                'city' => $matchedRow->city,
            ];
            $matchedCity = [
                'id' => $matchedRow->matched_city_id,
                'cityName' => $matchedRow->cityName,
                'fullRegionName' => $matchedRow->fullRegionName,
            ];
        }

        return response()->json([
            'status' => [
                'success' => true,
                'httpStatus' => 200,
            ],
            'message' => $isServiceable
                ? 'We currently provide service in '.$city.'.'
                : 'Currently we are not providing service at your location, please wait for us!',
            'data' => [
                'serviceable' => $isServiceable,
                'city' => $city,
                'store' => $matchedStore,
                'matchedCity' => $matchedCity,
                'cities' => [],
            ],
        ]);
    }

    private function searchServiceableCities(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'keyword' => 'nullable|string|max:191',
            'limit' => 'nullable|integer|min:1|max:50',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 422,
                ],
                'message' => $validator->errors()->first(),
            ]);
        }

        $keyword = trim($request->keyword ?? '');
        $limit = (int) ($request->limit ?? 5);
        $user = $request->user();
        $AgencyID = $user->UserType == 1 ? $user->id : $user->AgencyID;

        $query = Store::select(
            'static_cities.id',
            'static_cities.cityName',
            'static_cities.fullRegionName',
            'stores.id as store_id',
            'stores.store_name',
            'stores.address'
        )
            ->join('static_cities', 'stores.city', '=', 'static_cities.id')
            ->where('stores.AgencyID', $AgencyID);

        if ($keyword !== '') {
            $like = '%'.strtolower($keyword).'%';

            $query->selectRaw(
                "CASE
                WHEN LOWER(static_cities.cityName) LIKE ? THEN 'city'
                WHEN LOWER(static_cities.fullRegionName) LIKE ? THEN 'region'
                WHEN LOWER(stores.store_name) LIKE ? THEN 'store_name'
                WHEN LOWER(stores.address) LIKE ? THEN 'address'
                ELSE NULL
            END as matched_on",
                [$like, $like, $like, $like]
            );

            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(static_cities.cityName) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(static_cities.fullRegionName) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(stores.store_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(stores.address) LIKE ?', [$like]);
            });
        }

        $rows = $query
            ->orderBy('static_cities.cityName')
            ->limit($limit * 5)
            ->get();

        $priority = ['city' => 0, 'region' => 1, 'store_name' => 2, 'address' => 3];

        $cities = $rows
            ->groupBy('id')
            ->map(function ($group) use ($priority, $keyword) {
                $best = $keyword !== ''
                    ? $group->sortBy(fn ($row) => $priority[$row->matched_on] ?? 99)->first()
                    : $group->first();

                return [
                    'id' => $best->id,
                    'cityName' => $best->cityName,
                    'fullRegionName' => $best->fullRegionName,
                    'matchedOn' => $best->matched_on ?? null,
                    'matchedStore' => in_array($best->matched_on ?? null, ['store_name', 'address'], true)
                        ? [
                            'id' => $best->store_id,
                            'store_name' => $best->store_name,
                            'address' => $best->address,
                        ]
                        : null,
                ];
            })
            ->values()
            ->take($limit);

        return response()->json([
            'status' => [
                'success' => true,
                'httpStatus' => 200,
            ],
            'message' => 'Serviceable cities fetched successfully.',
            'data' => [
                'serviceable' => null,
                'cities' => $cities,
            ],
        ]);
    }

    // To fetch Rewards ,vouchers and store details per store id
    public function storeRewardVouchers(Request $request)
    {
        try {
            if ($request->isMethod('post')) {

                $stores_id = (isset($request->stores_id) && $request->stores_id > 0) ? $request->stores_id : 0;

                $rewardPerPage = (isset($request->reward_per_page) && $request->reward_per_page > 0) ? $request->reward_per_page : 25;
                $rewardPage = (isset($request->reward_page) && $request->reward_page > 0) ? $request->reward_page : 1;

                $voucherPerPage = (isset($request->voucher_per_page) && $request->voucher_per_page > 0) ? $request->voucher_per_page : 25;
                $voucherPage = (isset($request->voucher_page) && $request->voucher_page > 0) ? $request->voucher_page : 1;

                $user = $request->user();

                $agencyId = (int) ($user->UserType ?? 0) === 1 ? $user->id : ($user->AgencyID ?? null);
                $userMembershipAmount = null;

                if ($user && $agencyId) {
                    $membershipAmount = DB::table('user_card')
                        ->join(
                            'loyalty_card',
                            'loyalty_card.card_id',
                            '=',
                            'user_card.card_id'
                        )
                        ->join(
                            'loyalty_program',
                            'loyalty_program.program_id',
                            '=',
                            'loyalty_card.program_id'
                        )
                        ->where('user_card.user_id', $user->id)
                        ->where('user_card.AgencyID', $agencyId)
                        ->where('user_card.status', 'active')
                        ->where('loyalty_card.status', 'active')
                        ->where(function ($query) {
                            $query->whereNull('loyalty_card.expiration_date')
                                ->orWhereDate(
                                    'loyalty_card.expiration_date',
                                    '>=',
                                    now()->toDateString()
                                );
                        })
                        ->orderByDesc('user_card.is_primary_card')
                        ->orderByDesc('user_card.created_at')
                        ->value('loyalty_program.membership_amount');

                    if ($membershipAmount !== null) {
                        $userMembershipAmount = (float) $membershipAmount;
                    }
                }

                if (! $stores_id) {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 422,
                        ],
                        'message' => 'stores_id is required',
                    ]);
                }

                $post['stores_id'] = $stores_id;

                $store = Store::select('stores.*', 'static_cities.cityName')
                    ->join('static_cities', 'stores.city', '=', 'static_cities.id')
                    ->with('images')
                    ->where('stores.id', $stores_id)
                    ->first();

                $rewards = LoyaltyReward::getStoreRewardForStoreDetail($user, $rewardPerPage, $rewardPage, $post, $userMembershipAmount);
                $vouchers = Vouchers::getActiveVouchersByStore($stores_id, $voucherPerPage, $voucherPage, $user, $userMembershipAmount);

                if ($user && $store) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'data' => [
                            'store' => $store,
                            'rewards' => $rewards,
                            'vouchers' => $vouchers,
                        ],
                    ]);
                } else {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 404,
                        ],
                        'message' => 'Store not found',
                    ]);
                }
            }
        } catch (\Throwable $th) {
            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        }
    }
}
