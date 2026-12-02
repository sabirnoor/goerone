<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Support\Str;
use App\Models\LoyaltyUserCard;
use App\Models\LoyaltyReward;
use App\Models\Store;
use App\Models\StoreImage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use App\Http\Controllers\API\AuthController;
use App\Helpers\Helper;
use App\Models\StorePayment;
use App\Models\User;
use App\Models\VendorCategory;
use App\Services\VendorMasterService;

class StoreController extends Controller
{


    public $APP_URL;
    public $APP_NAME;
    public $API_URL;
    protected $otpService;

    public function __construct()
    {
        $this->APP_NAME = env('APP_NAME');
        $this->APP_URL = env('APP_URL');
        $this->API_URL = env('API_URL');
    }

    /**
     * Remove a single gallery image from a store (multi-image upload, up to 5).
     * Route suggestion: POST /store/remove-image/{imageId}
     */
    public function removeStoreImage(Request $request, $imageId)
    {
        try {
            $user = $request->user();
            $image = StoreImage::with('store')->find($imageId);

            if (!$image || !$image->store) {
                return response()->json([
                    'status' => ['success' => false, 'httpStatus' => 404],
                    'message' => 'Image not found.',
                ]);
            }

            $isOwner = $user->UserType == 1
                ? $image->store->AgencyID == $user->id
                : ($image->store->UserSysId == $user->id || $image->store->id == $user->id);

            if (!$isOwner) {
                return response()->json([
                    'status' => ['success' => false, 'httpStatus' => 403],
                    'message' => 'You are not allowed to remove this image.',
                ]);
            }

            $image->delete();

            return response()->json([
                'status' => ['success' => true, 'httpStatus' => 200],
                'message' => 'Image removed successfully.',
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'status' => ['success' => false, 'httpStatus' => 500],
                'message' => $th->getMessage(),
            ]);
        }
    }

    public function fetchStore(Request $request)
    {
        try {
            if ($request->isMethod('post')) {
                $keyword = (isset($request->keyword) && !empty($request->keyword)) ? $request->keyword : '';
                $perPage = (isset($request->per_page) && $request->per_page > 0) ? $request->per_page : 25;
                $user = $request->user();
                // Admin tabs: draft (incomplete) / pending / approved / rejected. Empty or 'all' = no filter.
                $statusFilter = in_array($request->registration_status, [
                    Store::STATUS_DRAFT,
                    Store::STATUS_PENDING,
                    Store::STATUS_APPROVED,
                    Store::STATUS_REJECTED,
                ], true) ? $request->registration_status : null;
                $result = Store::select('stores.*', 'stores.lat as latitude', 'stores.lon as longitude', 'mst_country.name as name', 'static_cities.fullRegionName')
                    ->with(['images', 'relationshipManager:id,name,mobile,countrycode'])
                    ->leftjoin('static_cities', 'stores.city', '=', 'static_cities.id')
                    ->leftjoin('mst_country', 'stores.country', '=', 'mst_country.id')
                    ->where(function ($query) use ($user) {
                        if ($user->UserType == 1) {
                            $query->where('stores.AgencyID', $user->id);
                        } elseif ((int) $user->UserType === 4) {
                        $query->where('stores.AgencyID', $user->AgencyID)
                            ->where('stores.relation_manager', $user->id);
                        }
                         else {
                            $query->where(function ($q) use ($user) {
                                $q->where('stores.UserSysId', $user->id)
                                    ->orWhere('stores.id', $user->id);
                            });
                        }
                    })->where(function ($query) use ($keyword) {
                        if ($keyword !== "null" && !empty(trim($keyword))) {
                            $query->where('stores.store_name', "like", "%" . $keyword . "%");
                            $query->orWhere('stores.address', "like", "%" . $keyword . "%");
                            $query->orWhere('stores.email', "like", "%" . $keyword . "%");
                            $query->orWhere('stores.phone', "like", "%" . $keyword . "%");
                            $query->orWhere('stores.contact_name', "like", "%" . $keyword . "%");
                        }
                    })->when($statusFilter, function ($query) use ($statusFilter) {
                        $query->where('stores.registration_status', $statusFilter);
                    })->orderBy('created_at', 'desc')->paginate($perPage);

                // Tab badges (admin only). Not affected by the keyword / tab filter.
                $statusCounts = null;
                if ($user && $user->UserType == 1) {
                    $statusCounts = Store::where('AgencyID', $user->id)
                        ->select('registration_status', DB::raw('COUNT(*) as total'))
                        ->groupBy('registration_status')
                        ->pluck('total', 'registration_status');
                    $statusCounts = [
                        'all' => (int) $statusCounts->sum(),
                        'draft' => (int) ($statusCounts[Store::STATUS_DRAFT] ?? 0),
                        'pending' => (int) ($statusCounts[Store::STATUS_PENDING] ?? 0),
                        'approved' => (int) ($statusCounts[Store::STATUS_APPROVED] ?? 0),
                        'rejected' => (int) ($statusCounts[Store::STATUS_REJECTED] ?? 0),
                    ];
                }

                if ($user && $result) {
                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => 'Success',
                        'data' => $result,
                        'status_counts' => $statusCounts,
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

    /**
     * Returns the list of vendor categories. Kept generic (no user/agency
     * scoping) since this is consumed by every user to populate
     * dropdowns/filters.
     */
    public function fetchStoreCategories(Request $request)
    {
        try {
            // $categories = collect(self::VENDOR_CATEGORIES)->values();
            $rows = VendorCategory::active()->orderBy('sort_order')->orderBy('name')->get(['name', 'icon']);

            return response()->json([
                'status' => ['success' => true, 'httpStatus' => 200],
                'message' => 'Success',
                'data'  => $rows->pluck('name')->values(),
                'icons' => $rows->filter(fn($r) => $r->icon)->pluck('icon', 'name'),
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

    public function createStore(Request $request)
    {
        $lock = null;

        try {
            if ($request->isMethod('post')) {
                $storeId = isset($request->id) ? $request->id : "";

                // Prevent duplicate submissions.
                $lock = Cache::lock(
                    'store-save:' . $request->user()->id . ':' . ($storeId ?: $request->phone),
                    30
                );

                if (!$lock->get()) {
                    $lock = null;

                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 429,
                        ],
                        'message' => 'Your previous save is still in progress. Please wait a moment.',
                    ]);
                }

                $sharedRules = [
                    'store_logo' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp,svg|max:2048',
                    'vendor_category' => 'nullable|string|max:255',
                    'vendor_category_id' => 'nullable|integer|exists:vendor_categories,id',
                    'vendor_type_id' => 'nullable|integer|exists:vendor_types,id',
                    'store_images' => 'nullable|array|max:5',
                    'store_images.*' => 'image|mimes:jpeg,png,jpg,gif,webp|max:4096',
                    'store_timings' => 'nullable|string',
                    'product_types' => 'nullable|string',
                    'enquiry_enabled' => 'nullable|boolean',
                    'payment_enabled' => 'nullable|boolean',
                    'is_halal' => 'nullable|boolean',
                    'alcohol_allowed' => 'nullable|boolean',
                    'relation_manager' => 'nullable|integer|exists:users,id',
                    'food_type' => ['nullable', Rule::in(['veg', 'non_veg', 'both'])],
                    'platform_fee' => 'nullable|numeric|min:0|max:100',
                    'platform_fee_payer' => ['nullable', Rule::in(['store', 'goerone'])],
                    'gst_number' => [
                        'nullable',
                        'regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/'
                    ],
                ];

                if ($request->filled('gst_number')) {
                    $request->merge([
                        'gst_number' => strtoupper(trim($request->gst_number))
                    ]);
                }

                // Bank details.
                $hasBankInput = $request->user()->UserType != 1
                    && $request->has('bank_account_number');

                $bankAttributes = [];

                if ($hasBankInput) {
                    if ($request->filled('bank_ifsc')) {
                        $request->merge([
                            'bank_ifsc' => strtoupper(trim($request->bank_ifsc))
                        ]);
                    }

                    $existingCheque = !empty($storeId)
                        ? Store::where('id', $storeId)->value('bank_cancelled_cheque')
                        : null;

                    $sharedRules = array_merge($sharedRules, [
                        'bank_account_number' => [
                            'nullable',
                            'digits_between:9,18',
                            'confirmed'
                        ],
                        'bank_account_number_confirmation' => [
                            'required_with:bank_account_number'
                        ],
                        'bank_account_holder_name' => [
                            'required_with:bank_account_number',
                            'nullable',
                            'string',
                            'max:150'
                        ],
                        'bank_ifsc' => [
                            'required_with:bank_account_number',
                            'nullable',
                            'regex:/^[A-Z]{4}0[A-Z0-9]{6}$/'
                        ],
                        'bank_name' => [
                            'required_with:bank_account_number',
                            'nullable',
                            'string',
                            'max:150'
                        ],
                        'bank_branch' => [
                            'nullable',
                            'string',
                            'max:150'
                        ],
                        'bank_account_type' => [
                            'required_with:bank_account_number',
                            'nullable',
                            Rule::in(Store::BANK_ACCOUNT_TYPES)
                        ],
                        'bank_cancelled_cheque' => [
                            Rule::requiredIf(
                                fn() => $request->filled('bank_account_number')
                                    && empty($existingCheque)
                            ),
                            'nullable',
                            'file',
                            'mimes:jpeg,png,jpg,webp,pdf',
                            'max:4096',
                        ],
                    ]);

                    $bankAttributes = [
                        'bank_account_number' => 'account number',
                        'bank_account_number_confirmation' => 'confirm account number',
                        'bank_account_holder_name' => 'account holder name',
                        'bank_ifsc' => 'IFSC code',
                        'bank_name' => 'bank name',
                        'bank_branch' => 'branch name',
                        'bank_account_type' => 'account type',
                        'bank_cancelled_cheque' => 'cancelled cheque',
                    ];
                }

                // Validation for store update/create.
                if (!empty($storeId)) {
                    $existingStore = Store::find($storeId);

                    $isStoreUser = $request->user()->UserType != 1;

                    if ($isStoreUser) {
                        $emailRules = ['prohibited'];
                    } else {
                        $emailRules = [
                            'required',
                            'string',
                            'lowercase',
                            'email',
                            'max:255',
                            Rule::unique('stores', 'email')->ignore($storeId, 'id'),
                        ];
                    }

                    $validator = Validator::make(
                        $request->all(),
                        array_merge($sharedRules, [
                            'store_name' => 'required|string|max:255',
                            'phone' => [
                                'required',
                                'digits_between:9,12',
                                Rule::unique('stores', 'phone')->ignore($storeId, 'id'),
                            ],
                            'email' => $emailRules,
                        ])
                    );
                } else {
                    $validator = Validator::make(
                        $request->all(),
                        array_merge($sharedRules, [
                            'store_name' => 'required|string|max:255',
                            'phone' => [
                                'required',
                                'digits_between:9,12',
                                Rule::unique('stores', 'phone')->ignore($storeId, 'id')
                            ],
                            'email' => [
                                'required',
                                'string',
                                'lowercase',
                                'email',
                                'max:255',
                                Rule::unique('stores', 'email')->ignore($storeId)
                            ],
                        ])
                    );
                }

                if (
                    !$request->boolean('enquiry_enabled')
                    && !$request->boolean('payment_enabled')
                ) {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 2001,
                        ],
                        'message' => 'Please enable Enquiry, Payment, or both.',
                    ]);
                }

                if ($bankAttributes) {
                    $validator->setAttributeNames($bankAttributes);
                }

                if ($validator->fails()) {
                    $errors = json_encode($validator->messages());
                    $errorArray = [];

                    if (json_decode($errors, 1)) {
                        foreach (json_decode($errors, 1) as $err) {
                            foreach ($err as $errs) {
                                $errorArray[] = $errs;
                            }
                        }
                    }

                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 2001,
                        ],
                        'message' => implode(',', $errorArray),
                        'error' => $validator->messages(),
                    ]);
                }

                // Prepare registration data.
                $cleanDate = preg_replace(
                    '/GMT[\+\-]\d{4}.*$/',
                    '',
                    $request->event_date
                );

                $carbonDate = Carbon::parse($cleanDate);
                $formattedDate = $carbonDate->format('Y-m-d');

                $namesss = explode(' ', $request->contact_name);

                $userRegister = [
                    'agencyName' => $request->store_name,
                    'fname' => isset($namesss[0]) ? $namesss[0] : '',
                    'lname' => isset($namesss[1]) ? $namesss[1] : $namesss[0],
                    'UserType' => 2,
                    'countrycode' => isset($request->country_code)
                        ? $request->country_code
                        : 91,
                    'mobile' => $request->phone,
                    'email' => $request->email,
                    'password' => !empty($request->password)
                        ? $request->password
                        : 'SGNHA@123229875hgsreg097',
                    'password_confirmation' => !empty($request->password)
                        ? $request->password
                        : 'SGNHA@123229875hgsreg097',
                ];

                // Find existing user by mobile number within the agency.
                // Email is intentionally not part of this lookup.
                $AgencyID = $request->user()->UserType == 1
                    ? $request->user()->id
                    : $request->user()->AgencyID;

                // $userCheck = User::where('AgencyID', $AgencyID)
                //     ->where('mobile', $request->phone)
                //     ->first();
                $userCheck = User::where('AgencyID', $AgencyID)
                ->where(function ($query) use ($request) {
                    $query->where('mobile', $request->phone)
                        ->orWhere('email', strtolower($request->email));
                })
                ->first();

                $storeData = [
                    'AgencyID' => $AgencyID,
                    'store_name' => $request->store_name,
                    'store_id' => $request->store_id,
                    'settlement_day' => $request->settlement_day ?? 7,
                    'email' => $request->email,
                    'contact_name' => $request->contact_name,
                    'phone' => $request->phone,
                    'alt_mobile' => $request->alt_mobile,
                    'website_url' => $request->website_url,
                    'description' => $request->description,
                    'address' => $request->address,
                    'country' => $request->country,
                    'state' => $request->state,
                    'city' => $request->city,
                    'type' => $request->type,
                    'pincode' => $request->pincode,
                    'noOfPass' => isset($request->noOfPass)
                        ? (int) $request->noOfPass
                        : 0,
                    'gatenumber' => isset($request->gatenumber)
                        ? $request->gatenumber
                        : '',
                    'event_time' => isset($request->event_time)
                        ? $request->event_time
                        : '',
                    'entry_time' => isset($request->entry_time)
                        ? $request->entry_time
                        : '',
                    'rewardrequired' => isset($request->rewardrequired)
                        ? (int) $request->rewardrequired
                        : 0,
                    'swipelimit' => isset($request->swipelimit)
                        ? (int) $request->swipelimit
                        : 0,
                    'swipeinyear' => isset($request->swipeinyear)
                        ? (int) $request->swipeinyear
                        : 0,
                    'monthlyswipe' => isset($request->monthlyswipe)
                        ? (int) $request->monthlyswipe
                        : 0,
                    'OTPAllowed' => isset($request->OTPAllowed)
                        ? (int) $request->OTPAllowed
                        : 0,
                    'vendortype' => isset($request->vendortype)
                        ? (int) $request->vendortype
                        : 0,
                    'vendor_category' => isset($request->vendor_category)
                        ? $request->vendor_category
                        : '',
                    'FaceRecognition' => isset($request->FaceRecognition)
                        ? (int) $request->FaceRecognition
                        : 0,
                    'event_date' => (
                        isset($request->event_date)
                        && !empty($request->event_date)
                    ) ? $formattedDate : now(),
                    'lat' => isset($request->latitude)
                        ? $request->latitude
                        : '',
                    'lon' => isset($request->longitude)
                        ? $request->longitude
                        : '',
                    'placeId' => isset($request->placeId)
                        ? $request->placeId
                        : '',
                    'store_timings' => $request->filled('store_timings')
                        ? $request->store_timings
                        : null,
                    'product_types' => $request->filled('product_types')
                        ? $request->product_types
                        : null,
                    'enquiry_enabled' => $request->boolean('enquiry_enabled'),
                    'payment_enabled' => $request->boolean('payment_enabled'),
                    'is_halal' => $request->boolean('is_halal'),
                    'food_type' => $request->filled('food_type')
                        ? $request->food_type
                        : null,
                    'alcohol_allowed' => $request->boolean('alcohol_allowed'),
                    'updated_at' => now(),
                ];

                // Vendor master.
                $current = !empty($storeId)
                    ? Store::find($storeId)
                    : null;

                $vm = VendorMasterService::resolve(
                    $request->vendor_category_id,
                    $request->vendor_type_id,
                    $current
                );

                if ($vm['error']) {
                    return response()->json([
                        'status' => [
                            'success' => false,
                            'httpStatus' => 201
                        ],
                        'message' => $vm['error'],
                    ]);
                }

                $storeData = array_merge($storeData, $vm['fields']);

                // GST number.
                if ($request->has('gst_number')) {
                    $storeData['gst_number'] = $request->filled('gst_number')
                        ? $request->gst_number
                        : null;
                }

                // Platform fee and relationship manager: admin only.
                if ($request->user()->UserType == 1) {
                    $fee = $request->filled('platform_fee')
                        ? (float) $request->platform_fee
                        : 0;

                    $storeData['platform_fee'] = $fee;

                    $storeData['platform_fee_payer'] = $request->filled('platform_fee_payer')
                        ? $request->platform_fee_payer
                        : 'store';

                    $storeData['relation_manager'] = $request->filled('relation_manager')
                        ? (int) $request->relation_manager
                        : null;
                }

                // Bank details.
                if ($hasBankInput) {
                    $bankFilled = $request->filled('bank_account_number');

                    $storeData['bank_account_number'] = $bankFilled
                        ? $request->bank_account_number
                        : null;

                    $storeData['bank_account_holder_name'] = $bankFilled
                        ? trim($request->bank_account_holder_name)
                        : null;

                    $storeData['bank_ifsc'] = $bankFilled
                        ? $request->bank_ifsc
                        : null;

                    $storeData['bank_name'] = $bankFilled
                        ? trim($request->bank_name)
                        : null;

                    $storeData['bank_branch'] = (
                        $bankFilled && $request->filled('bank_branch')
                    ) ? trim($request->bank_branch) : null;

                    $storeData['bank_account_type'] = $bankFilled
                        ? $request->bank_account_type
                        : null;

                    if (!$bankFilled) {
                        $storeData['bank_cancelled_cheque'] = null;
                    } elseif ($request->hasFile('bank_cancelled_cheque')) {
                        $cheque = $request->file('bank_cancelled_cheque');

                        $chequeName = 'cheque_' . time() . '_' . uniqid()
                            . '.' . $cheque->extension();

                        $cheque->move(
                            public_path('uploads/store/cheques'),
                            $chequeName
                        );

                        $storeData['bank_cancelled_cheque'] =
                            $this->APP_URL . '/uploads/store/cheques/' . $chequeName;
                    }
                }

                // Store logo.
                $imagePath = null;

                if ($request->hasFile('store_logo')) {
                    $image = $request->file('store_logo');

                    $imageName = time() . '_' . uniqid()
                        . '.' . $image->getClientOriginalExtension();

                    $image->move(public_path('uploads/store'), $imageName);

                    $imagePath = 'uploads/store/' . $imageName;
                }

                if ($imagePath) {
                    $storeData['store_logo'] = $this->APP_URL . '/' . $imagePath;
                }

                if ($request->password) {
                    $storeData['password'] = Hash::make($request->password);
                }

                // Start transaction.
                DB::beginTransaction();

                /*
                * USER REGISTRATION LOGIC
                *
                * If mobile exists for this agency:
                *     Reuse existing user ID.
                *
                * If mobile does not exist:
                *     Register the user and use the newly created user ID.
                */
                if ($userCheck) {
                    // Existing user found. Do not call register().
                    $UserData = $userCheck->id;
                } else {
                    // No user found. Register a new user.
                    $request->merge($userRegister);

                    $authController = app(AuthController::class);
                    $response = $authController->register($request);
                    $data = $response->getData(true);

                    $registrationStatus = $data['status'] ?? false;

                    $registrationSucceeded =
                        $registrationStatus === true
                        || $registrationStatus === 1
                        || (
                            is_array($registrationStatus)
                            && ($registrationStatus['success'] ?? false) === true
                        );

                    if (!$registrationSucceeded) {
                        DB::rollBack();

                        return response()->json([
                            'status' => [
                                'success' => false,
                                'httpStatus' => 201,
                            ],
                            'message' => $data['message'] ?? 'User registration failed.',
                        ]);
                    }

                    $UserData = $data['UserData']['id'] ?? null;

                    if (!$UserData) {
                        DB::rollBack();

                        return response()->json([
                            'status' => [
                                'success' => false,
                                'httpStatus' => 201,
                            ],
                            'message' => 'Unable to retrieve registered user ID.',
                        ]);
                    }
                }

                // Update existing store.
                if ($storeId) {
                    $user = $request->user();

                    $existingStore = Store::with('images')->find($storeId);

                    $isAgency = isset($user->UserType)
                        && $user->UserType == 1;

                    $AgencyID = $isAgency
                        ? $user->id
                        : $user->AgencyID;

                    $UserSysId = $isAgency
                        ? $user->id
                        : $user->AgencyID;

                    if (!$existingStore) {
                        DB::rollBack();

                        return response()->json([
                            'status' => [
                                'success' => false,
                                'httpStatus' => 404,
                            ],
                            'message' => 'Store not found.',
                        ], 404);
                    }

                    $isOwner = $user->UserType == 1
                        ? $existingStore->AgencyID == $user->id
                        : (
                            $existingStore->UserSysId == $user->id
                            || $existingStore->id == $user->id
                        );

                    if (!$isOwner) {
                        DB::rollBack();

                        return response()->json([
                            'status' => [
                                'success' => false,
                                'httpStatus' => 403
                            ],
                            'message' => 'You are not authorized to update this store.',
                        ], 403);
                    }

                    if (!empty($existingStore->email)) {
                        unset($storeData['email']);
                    }

                    $storeData['UserSysId'] = $UserSysId;
                    $storeData['updated_by_store'] = $isAgency
                        ? null
                        : $user->id;

                    Store::where('id', $storeId)->update($storeData);

                    $store = Store::with('images')->find($storeId);

                    $message = "Store Updated Successfully!";
                } else {
                    // Create new store using existing/new user ID.
                    $storeData['UserSysId'] = $UserData;
                    $storeData['created_at'] = now();

                    $insertGetId = Store::insertGetId($storeData);

                    $store = Store::find($insertGetId);

                    $message = "Store Created Successfully!";
                }

                // Permanent QR handle.
                if ($store && empty($store->qr_handle)) {
                    $handle = Store::makeQrHandle($store->id);

                    Store::where('id', $store->id)->update([
                        'qr_handle' => $handle
                    ]);

                    $store->qr_handle = $handle;
                }

                // Gallery images.
                if ($store && $request->hasFile('store_images')) {
                    $existingCount = $store->images()->count();

                    $incoming = collect($request->file('store_images'))
                        ->take(max(0, 5 - $existingCount));

                    foreach ($incoming as $index => $galleryImage) {
                        $galleryImageName = time() . '_' . uniqid()
                            . '.' . $galleryImage->getClientOriginalExtension();

                        $galleryImage->move(
                            public_path('uploads/store/gallery'),
                            $galleryImageName
                        );

                        StoreImage::create([
                            'store_id' => $store->id,
                            'image_path' => $this->APP_URL
                                . '/uploads/store/gallery/'
                                . $galleryImageName,
                            'sort_order' => $existingCount + $index,
                        ]);
                    }

                    $store->load('images');
                }

                if ($store) {
                    DB::commit();

                    return response()->json([
                        'status' => [
                            'success' => true,
                            'httpStatus' => 200,
                        ],
                        'message' => $message,
                        'result' => $store,
                    ]);
                } else {
                    DB::rollBack();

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
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }

            return response()->json([
                'status' => [
                    'success' => false,
                    'httpStatus' => 500,
                ],
                'message' => $th->getMessage(),
            ]);
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
    }

    private const NO_SERVICE_MESSAGE = "Sorry, we don't currently provide our service in this area.";
    private const NO_CATEGORY_MESSAGE = "Sorry, we currently don't have any stores available in this category in your area.";
    /**
     * Location-based store search.
     *
     * - Latitude and longitude are mandatory.
     * - Radius is optional and defaults to 50 KM.
     * - Category is optional.
     * - Results are sorted by nearest distance.
     * - Uses bounding box + Haversine for performance and accuracy.
     */
    public function search(Request $request)
    {
        try {
            $rules = [
                'lat'      => 'required|numeric|between:-90,90',
                'lon'      => 'required|numeric|between:-180,180',
                'radius'   => 'nullable|numeric|min:0.1|max:100',
                'category' => 'nullable|string|max:191',
                'limit'    => 'nullable|integer|min:1|max:50',
                'offset'   => 'nullable|integer|min:0',
            ];

            $validator = Validator::make($request->all(), $rules);

            if ($validator->fails()) {
                return $this->jsonError($validator->errors()->first(), 422);
            }

            $lat = (float) $request->lat;
            $lon = (float) $request->lon;

            // If radius is not passed, default to 50 KM.
            $radius = $request->filled('radius') ? (float) $request->radius : 50;
            $category = trim($request->category ?? '');
            $limit = (int) ($request->limit ?? 15);
            $offset = (int) ($request->offset ?? 0);
            $user = $request->user();
            $AgencyID = $user->UserType == 1 ? $user->id : $user->AgencyID;

            $membershipProgramId = null;

            if ((int) $user->UserType !== 1) {
                $membershipProgramId = DB::table('user_card')
                    ->join('loyalty_card', 'loyalty_card.card_id', '=', 'user_card.card_id')
                    ->where('user_card.user_id', $user->id)
                    ->where('user_card.AgencyID', $AgencyID)
                    ->where('user_card.status', 'active')
                    ->value('loyalty_card.program_id');
            }

            /*
         * ---------------------------------------------------------
         * Bounding Box
         * ---------------------------------------------------------
         *
         * This is only a performance optimization.
         * The actual radius is still checked using Haversine below.
         */

            $latDelta = $radius / 111.0;
            $cosLat = max(abs(cos(deg2rad($lat))), 0.000001);
            $lonDelta = $radius / (111.0 * $cosLat);
            $minLat = max(-90, $lat - $latDelta);
            $maxLat = min(90, $lat + $latDelta);
            $minLon = $lon - $lonDelta;
            $maxLon = $lon + $lonDelta;

            /*
         * ---------------------------------------------------------
         * Base Query
         * ---------------------------------------------------------
         */

            $query = Store::query()
                ->select([
                    'stores.id',
                    'stores.store_name',
                    'stores.store_logo',
                    'stores.address',
                    'stores.description',
                    'stores.vendor_category',
                    'stores.lat',
                    'stores.lon',
                    'stores.placeId',
                    'stores.city',
                    'stores.is_halal',
                    'stores.food_type',
                    'stores.alcohol_allowed',
                ])
                ->whereNotNull('stores.lat')
                ->whereNotNull('stores.lon')
                ->where('stores.is_active', 1) // inactive stores are never shown in search
                ->where('stores.registration_status', Store::STATUS_APPROVED) // draft / pending / rejected never shown
                ->where('stores.AgencyID', $AgencyID)
                ->whereBetween('stores.lat', [$minLat, $maxLat])
                ->whereBetween('stores.lon', [$minLon, $maxLon]);

            /*
         * ---------------------------------------------------------
         * Category Filter
         * ---------------------------------------------------------
         */

            if ($category !== '') {
                $query->where('stores.vendor_category', $category);
            }

            /*
         * ---------------------------------------------------------
         * Exact Haversine Distance
         * ---------------------------------------------------------
         *
         * Distance is returned as distance_km.
         */
            $query->selectRaw($this->haversineExpression('stores.lat', 'stores.lon'), [$lat, $lon, $lat]);
            /*
         * ---------------------------------------------------------
         * Exact Radius Filter
         * ---------------------------------------------------------
         *
         * Bounding box alone is not enough.
         * This ensures stores are actually within
         * the requested radius.
         */
            $query->having('distance_km', '<=', $radius);
            /*
         * ---------------------------------------------------------
         * Sorting
         * ---------------------------------------------------------
         *
         * Nearest store first.
         * ID provides stable ordering when distances are equal.
         */

            $query->orderBy('distance_km', 'asc')->orderBy('stores.id', 'asc');
            /*
         * ---------------------------------------------------------
         * Pagination
         * ---------------------------------------------------------
         */

            $rows = $query->offset($offset)->limit($limit + 1)->get();
            $hasMore = $rows->count() > $limit;

            if ($hasMore) {
                $rows = $rows->take($limit);
            }

            /*
         * ---------------------------------------------------------
         * Categories
         * ---------------------------------------------------------
         */

            // $categories = collect(self::VENDOR_CATEGORIES)->values();
            // $categories = VendorCategory::active()->orderBy('sort_order')->orderBy('name')->pluck('name')->values();
            $catRows = VendorCategory::active()->orderBy('sort_order')->orderBy('name')->get(['name', 'icon']);
            $categories = $catRows->pluck('name')->values();
            // name => icon url (only categories that have an icon); (object) so an empty map is {} in JSON, not []
            $categoryIcons = (object) $catRows->filter(fn($r) => $r->icon)->pluck('icon', 'name')->all();
            /*
        * ---------------------------------------------------------
        * No Stores Found
        * ---------------------------------------------------------
        *
        * If a category was selected, return a category-specific
        * message. Otherwise, return the general service-area message.
        *
        * Only show the message on the first page.
        */

            if ($rows->isEmpty() && $offset === 0) {
                $message = $category !== '' ? self::NO_CATEGORY_MESSAGE : self::NO_SERVICE_MESSAGE;

                return $this->jsonSuccess(
                    $message,
                    [
                        'items' => [],
                        'nextOffset' => null,
                        'radiusKm' => $radius,
                        'categories' => $categories,
                        'categoryIcons' => $categoryIcons,
                    ]
                );
            }

            /*
         * ---------------------------------------------------------
         * Rewards
         * ---------------------------------------------------------
         */

            $rewardMap = LoyaltyReward::getBestRewardsForStores(
                $rows->pluck('id')->toArray(),
                $AgencyID,
                $membershipProgramId
            );

            /*
         * ---------------------------------------------------------
         * Format Stores
         * ---------------------------------------------------------
         */

            $items = $rows->map(fn($store) => $this->formatStore($store, false, $rewardMap))->values();

            return $this->jsonSuccess(
                'Stores fetched successfully.',
                [
                    'items' => $items,
                    'nextOffset' => $hasMore ? $offset + $limit : null,
                    'radiusKm' => $radius,
                    'categories' => $categories,
                    'categoryIcons' => $categoryIcons,
                ]
            );
        } catch (\Throwable $th) {
            return $this->jsonError($th->getMessage());
        }
    }

    /**
     * Shared Haversine SQL fragment (used by both discover's optional distance
     * calc and nearby's radius filter). Bindings order is always [lat, lon, lat].
     */
    private function haversineExpression(string $latColumn = 'lat', string $lonColumn = 'lon'): string
    {
        return "(6371 * acos(
        LEAST(1, GREATEST(-1,
            cos(radians(?)) * cos(radians({$latColumn})) * cos(radians({$lonColumn}) - radians(?))
            + sin(radians(?)) * sin(radians({$latColumn}))
        ))
    )) AS distance_km";
    }

    private function jsonSuccess(string $message, array $data, int $status = 200)
    {
        return response()->json([
            'status'  => ['success' => true, 'httpStatus' => $status],
            'message' => $message,
            'data'    => $data,
        ]);
    }

    private function jsonError(string $message, int $status = 500)
    {
        return response()->json([
            'status'  => ['success' => false, 'httpStatus' => $status],
            'message' => $message,
        ]);
    }
    /**
     * Common store response formatter.
     */
    private function formatStore($store, bool $discover = false, $rewardMap = null): array
    {
        $address = $store->address;
        /*
    |--------------------------------------------------------------------------
    | Discover address fallback
    |--------------------------------------------------------------------------
    */
        if ($discover) {

            $trimmedAddress = trim((string) $address);
            if ($address === null || $trimmedAddress === '' || strtolower($trimmedAddress) === 'null') {
                $address = $store->cityName;
            }
        }

        /*
    |--------------------------------------------------------------------------
    | Best reward for this store (if any)
    |--------------------------------------------------------------------------
    */

        $reward = $rewardMap ? $rewardMap->get($store->id) : null;
        $discount = null;

        if ($reward) {
            $slabs = $reward->maxdiscount_slabs ?? null;
            if (is_string($slabs)) {
                $slabs = json_decode($slabs, true); // raw DB row → JSON string; model with $casts → already an array
            }
            // Store discount slabs (same decoding as the GoerOne slabs)
            $storeSlabs = $reward->store_maxdiscount_slabs;
            if (is_string($storeSlabs)) {
                $storeSlabs = json_decode($storeSlabs, true);
            }

            $hasGoeroneSlabs = is_array($slabs) && !empty($slabs);
            $hasStoreSlabs   = is_array($storeSlabs) && !empty($storeSlabs);

            // A reward without slabs is incomplete → no discount is shown for it
            if (is_array($slabs) && !empty($slabs)) {
                $discount = [
                    'rewardId'          => $reward->reward_id,
                    'dealType'          => (int) $reward->dealtype,   // 0 = percentage, 1 = fixed amount
                    'dealValue'         => (float) $reward->dealvalue,
                    'rewardType'        => (int) $reward->rewardtype, // 0 = percentage, 1 = fixed amount
                    'rewardValue'       => (float) $reward->rewardvalue,
                    'minOrderValue'     => (float) $reward->ordervalue,
                    'startDate'         => $reward->start_date,
                    'endDate'           => $reward->end_date,
                    'maxdiscount_slabs' => $hasGoeroneSlabs ? array_values($slabs) : [],      // [{from, to, max_discount}, ...]
                    'custvalue'         => (float) $reward->custvalue,
                    'ownervalue'        => (float) $reward->ownervalue,
                    'max_reward_value'  => (float) $reward->max_reward_value,
                    // 0 = GoerOne, 1 = Store, 2 = Both, null = no customer discount
                    'discountEnabled'   => $reward->discount_enabled === null ? null : (int) $reward->discount_enabled,
                    // GoerOne discount
                    'goeroneDiscountType' => (int) $reward->goerone_discount_type, // 0 = percentage, 1 = fixed amount
                    // Store discount
                    'storeDiscType'     => (int) $reward->store_disc_type,   // 0 = percentage, 1 = fixed amount
                    'storeDiscValue'    => (float) $reward->store_disc_value,
                    'store_maxdiscount_slabs' => $hasStoreSlabs ? array_values($storeSlabs) : [],
                ];
            }
        }

        return [
            'id'          => $store->id,
            'name'        => $store->store_name,
            'logo'        => $store->store_logo,
            'address'     => $address,
            'description' => $store->description,
            'category'    => $store->vendor_category,
            'lat'         => $store->lat,
            'lon'         => $store->lon,
            'placeId'     => $store->placeId,
            'distanceKm' => isset($store->distance_km)
                && $store->distance_km !== null
                ? round((float) $store->distance_km, 2) : null,
            'rating'      => null,
            'reviewCount' => 0,
            'discount'    => $discount,
            'is_halal'        => (bool) ($store->is_halal ?? false),
            'food_type'       => $store->food_type ?? null,
            'alcohol_allowed' => (bool) ($store->alcohol_allowed ?? false),
            'platform_fee'       => (float) ($store->platform_fee ?? 0),
            'platform_fee_payer' => $store->platform_fee_payer ?? 'store',
        ];
    }

    public function createQr(Request $request)
    {
        $data = $request->validate([
            'store_id' => 'required|exists:stores,id',
            'amount'   => 'required|numeric|min:1',
            'reference'   => 'required',
        ]);

        $now = now();

        $payment = StorePayment::create([
            'AgencyID'        => $request->user()->AgencyID,
            'UserSysId'        => $request->user()->id,
            'store_id'        => $data['store_id'],
            'reference'       => $data['reference'] ?? strtoupper(Str::random(8)),
            'amount'          => $data['amount'],
            'status'          => 'pending',
            'qr_generated_at' => $now,
            'expires_at'      => $now->copy()->addMinutes(5),
        ]);

        $qrPayload = [
            'sid' => $payment->store_id,
            'amt' => (float) $payment->amount,
            'tm'  => $now->getTimestampMs(),
            'ref' => $payment->reference,
        ];

        // generate QR from $qrPayload exactly as you do now
        return response()->json(['payment' => $payment, 'qr' => $qrPayload]);
    }
    public function initiate(Request $request)
    {

        $request->validate(['reference' => 'required|string']);

        return DB::transaction(function () use ($request) {
            $AgencyID = $request->user()->UserType == 1 ? $request->user()->id : $request->user()->AgencyID;
            $payment = StorePayment::where('reference', $request->reference)->where('AgencyID', $AgencyID)
                ->lockForUpdate()->firstOrFail();

            if ($payment->status === 'success') {
                return response()->json(
                    [
                        'status'  => ['success' => false, 'httpStatus' => 409],
                        'message' => 'Already paid'
                    ],
                );
            }

            if ($payment->expires_at && $payment->expires_at->isPast()) {
                $payment->update(['status' => 'expired']);
                return response()->json(
                    [
                        'status'  => ['success' => false, 'httpStatus' => 410],
                        'message' => 'QR expired'
                    ],

                );
            }

            $payment->update([
                'status'       => 'initiated',
                'customer_id'       => $request->user()->id,
                'initiated_at' => now(),
            ]);

            // Call your gateway here using $payment->amount (from DB, not from QR).
            // Pass $payment->reference as your merchant transaction ID so the
            // callback can map back to this row.
            // $gatewayUrl = $this->gateway->createOrder($payment);

            return response()->json([
                'status'  => ['success' => true, 'httpStatus' => 200],
                'reference' => $payment->reference,
                'amount'    => $payment->amount,
                // 'redirect_url' => $gatewayUrl,
            ]);
        });
    }

    /**
     * Public: turn a scanned QR handle into the store it belongs to.
     * Route: Route::get('/store-pay/resolve/{handle}', [StoreController::class, 'resolveByHandle'])->middleware('throttle:60,1');
     */
    public function resolveByHandle(Request $request, string $handle)
    {
        if (!preg_match('/^[A-Za-z0-9._-]{1,80}@[A-Za-z0-9._-]{1,40}$/', $handle)) {
            return $this->jsonError('Invalid QR', 422);
        }

        $store = Store::where('qr_handle', $handle)->first();
        if (!$store) {
            return $this->jsonError('Store not found', 404);
        }
        if (!$store->isApproved() || !$store->is_active || !$store->payment_enabled) {
            return $this->jsonError('This store is not accepting payments right now', 403);
        }

        return $this->jsonSuccess('OK', [
            'store_id'   => $store->id,
            'store_name' => $store->store_name,
            'qr_handle'  => $store->qr_handle,
        ]);
    }

    /**
     * Admin: switch a store between active and inactive.
     * Route: Route::post('/store/toggle-status', [StoreController::class, 'toggleStatus']);   (inside auth:sanctum)
     */
    public function toggleStatus(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), ['id' => 'required|integer']);
            if ($validator->fails()) {
                return $this->jsonError($validator->errors()->first(), 422);
            }

            $user = $request->user();
            if ($user->UserType != 1) {
                return $this->jsonError('Only an admin can change a store\'s status.', 403);
            }

            $store = Store::where('id', $request->id)->where('AgencyID', $user->id)->first();
            if (!$store) {
                return $this->jsonError('Store not found.', 404);
            }

            // A store that is not approved yet is activated only by approving it
            // (StoreRegistrationController::approve), never by this toggle.
            if (!$store->isApproved()) {
                return $this->jsonError('Approve this store first. Pending, rejected and incomplete stores cannot be activated here.', 409);
            }

            $newStatus = $store->is_active ? 0 : 1;
            Store::where('id', $store->id)->update(['is_active' => $newStatus, 'updated_at' => now()]);

            return $this->jsonSuccess(
                $newStatus ? 'Store is now active.' : 'Store is now inactive.',
                ['id' => $store->id, 'is_active' => (bool) $newStatus]
            );
        } catch (\Throwable $th) {
            return $this->jsonError($th->getMessage());
        }
    }

    public function getActiveStaffForRM(Request $request)
    {
        $user = $request->user();
        return User::select('users.id', 'users.name', 'users.mobile', 'users.email', 'users.UserType')
            ->where('users.active', 1)
            ->where('users.UserType', 4)
            ->where('users.GoerOne', 1)
            ->where(function ($query) use ($user) {
                if ($user->UserType == 1) {
                    $query->where('users.AgencyID', $user->id);
                } else {
                    $query->where('users.UserSysId', $user->id);
                }
            })
            ->orderBy('users.created_at', 'DESC')
            ->get()
            ->toArray();
    }
}
