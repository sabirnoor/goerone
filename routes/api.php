<?php

use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\EarningController;
use App\Http\Controllers\API\LoyaltyController;
use App\Http\Controllers\API\MembershipController;
use App\Http\Controllers\API\NotificationMasterController;
use App\Http\Controllers\API\ProductController;
use App\Http\Controllers\API\PushController;
use App\Http\Controllers\API\ScratchCardController;
use App\Http\Controllers\API\ServiceMasterController;
use App\Http\Controllers\API\StaffController;
use App\Http\Controllers\API\StoreController;
use App\Http\Controllers\API\StoreOnboardingController;
use App\Http\Controllers\API\StoreRegistrationController;
use App\Http\Controllers\API\StoreStaffController;
use App\Http\Controllers\API\SupportConfigController;
use App\Http\Controllers\API\SupportTicketController;
use App\Http\Controllers\API\VendorMasterController;
use App\Http\Controllers\API\VouchersController;
use App\Http\Controllers\Auth\GoerOneAuthController;
use App\Http\Controllers\Auth\StoreAuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LegalPolicyController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\PanController;
use App\Http\Controllers\UtilityController;
use App\Http\Controllers\UtilityBenefitController;
use App\Http\Controllers\Payment\IndexController;
use App\Http\Controllers\Payment\ScanPayController;
use App\Http\Controllers\PerformanceReportController;
use App\Http\Controllers\ReferralCampaignController;
use App\Http\Controllers\ReferralReportController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\StoreSettlementController;
use App\Http\Controllers\VoucherCartController;
use App\Http\Controllers\VoucherCheckoutController;
use App\Http\Controllers\WalletController;
use App\Http\Controllers\WebhookController;
use App\Http\Middleware\EnsureStoreApproved;
use App\Http\Middleware\StoreStaffAccess;
use App\Models\Service;
use App\Models\StorePayment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('login', [AuthController::class, 'login']);
Route::get('/usertype', function (Request $request) {
    return print_r(UserType());
});

Route::get('utility/scrizapay/callback', [UtilityController::class, 'scrizaCallback'])
    ->middleware('throttle:120,1,scriza-callback');

Route::prefix('webhook')->group(function () {
    Route::match(['get', 'post'], '/secureservereasebuzz', [WebhookController::class, 'secureservereasebuzz']);
});

// Route::prefix('store-settlement')->group(function () {
//     Route::get('/generate', [StoreSettlementController::class, 'generate']);
// });
// EnsureStoreApproved: a Store token that is draft / pending / rejected gets a 403 on everything in this group.
// Admin / staff / customer tokens (User model) pass straight through.
Route::middleware(['auth:sanctum', EnsureStoreApproved::class, StoreStaffAccess::class])->group(function () {
    Route::post('logout', [AuthController::class, 'logout']);
    Route::prefix('utility')->controller(UtilityController::class)
        ->middleware('throttle:20,1')->group(function () {
            Route::get('access', 'access');
            Route::get('providers', 'providers');
            Route::post('bill/validate', 'validateBiller')->middleware('throttle:6,1,biller');
            Route::post('bill/verify', 'verifyBill')->middleware('throttle:6,1,bill');
            Route::post('plans', 'plans');
            Route::post('confirm', 'submit')->middleware('throttle:5,1,utility-confirm');
            Route::post('verify', 'verify')->middleware('throttle:10,1,utility-verify');
            Route::get('history', 'history');
        });

    Route::prefix('customer')->group(function () {
        Route::post('create', [AuthController::class, 'createcustomer']);
        Route::post('fetch', [AuthController::class, 'fetchcustomer']);
        Route::post('importcustomer', [AuthController::class, 'importcustomer']);
        Route::post('updateprofile', [AuthController::class, 'updateprofile']);
        Route::post('devices-verify', [AuthController::class, 'devicesVerify']);
    });

    Route::prefix('store')->group(function () {
        Route::post('create', [StoreController::class, 'createStore']);
        Route::post('fetch', [StoreController::class, 'fetchStore']);
        Route::post('remove-image/{imageId}', [StoreController::class, 'removeStoreImage']);
        Route::post('/toggle-status', [StoreController::class, 'toggleStatus']);
    });

    Route::post('/get-staff', [StoreController::class, 'getActiveStaffForRM']);

    // GoerOne staff master (UserType 1 is enforced inside the controller)
    Route::prefix('goerone-staff')->group(function () {
        Route::post('/', [StaffController::class, 'index']);
        Route::post('/save', [StaffController::class, 'save']);
        Route::post('/status', [StaffController::class, 'setStatus']);
    });

    Route::prefix('loyalty')->group(function () {
        Route::post('program', [LoyaltyController::class, 'getLoyaltyProgram']);
        Route::post('loyalty_card', [LoyaltyController::class, 'loyaltyCard']);
        Route::post('loyalty_card_unassign', [LoyaltyController::class, 'loyaltyCardUnAssign']);
        Route::post('user_card', [LoyaltyController::class, 'loyaltyUserCard']);
        Route::post('reward', [LoyaltyController::class, 'loyaltyReward']);
        Route::post('rewardparent/{parent_id}', [LoyaltyController::class, 'loyaltyRewardPrent']);
        Route::post('swipe-eligibility', [LoyaltyController::class, 'swipeEligibility'])->middleware('throttle:60,1');
        Route::post('redeem', [LoyaltyController::class, 'redeemReward']);
        Route::post('redeem-details', [LoyaltyController::class, 'redeemRewardDetails']);
        Route::post('redemptionhistory', [LoyaltyController::class, 'getRedemptionHistoryAll']);
        Route::post('redemptionreport', [LoyaltyController::class, 'getRedemptionReport']);
        Route::post('storeredemptionledger', [LoyaltyController::class, 'getStoreRedemption']);
        Route::post('redemptionreportcustomer', [LoyaltyController::class, 'getRedemptionReportCustomer']);
        Route::post('redemptionreportreward', [LoyaltyController::class, 'getRedemptionReportReward']);
        Route::post('earningbycustomer', [EarningController::class, 'earningbycustomer']);
        Route::post('addcard', [LoyaltyController::class, 'addcard']);
        Route::post('addreward', [LoyaltyController::class, 'addreward']);
        Route::post('assign', [LoyaltyController::class, 'assigncard']);

        // reward approvals (store-created rewards) - admin only, enforced in the controller
        Route::post('reward-approval-list', [LoyaltyController::class, 'rewardApprovalList']);
        Route::post('reward-approve', [LoyaltyController::class, 'approveReward']);
        Route::post('reward-reject', [LoyaltyController::class, 'rejectReward']);
        Route::post('/rewards/deactivate', [LoyaltyController::class, 'deactivateReward']);

        Route::post('validate-customer', [LoyaltyController::class, 'validateCustomer'])->middleware('throttle:10,1,cash-customer:');
        Route::post('verify-cash-customer', [LoyaltyController::class, 'verifyCashCustomer'])->middleware('throttle:6,1,cash-verify:');
        Route::post('membership', [MembershipController::class, 'membershipList']);
        Route::prefix('utility-benefits')->controller(UtilityBenefitController::class)
            ->middleware('throttle:60,1')->group(function () {
                Route::get('/', 'index');
                Route::get('programs', 'programs');
                Route::get('balance', 'balance')->middleware('throttle:10,1,scriza-balance');
                Route::post('/', 'store');
                Route::put('{id}', 'store')->whereNumber('id');
                Route::patch('{id}/status', 'toggle')->whereNumber('id');
            });
        Route::post('membership/{program_id}/details', [MembershipController::class, 'membershipDetails']);
        Route::post('savemembership', [MembershipController::class, 'addMembership']);
        Route::post('membership/{program_id}/togglestatus', [MembershipController::class, 'toggleMembershipStatus']);
        // customer
        Route::post('/membership-invite/request', [MembershipController::class, 'requestConsideration']);
        Route::get('/membership-invite/status/{program_id}', [MembershipController::class, 'myInviteStatus']);

        // admin
        Route::post('/membership-invites', [MembershipController::class, 'inviteList']);
        Route::post('/membership-invites/{id}/review', [MembershipController::class, 'reviewInvite']);
    });

    Route::prefix('service-master')->group(function () {
        Route::post('list', [ServiceMasterController::class, 'index']);
        Route::post('save', [ServiceMasterController::class, 'save']);
        Route::post('status', [ServiceMasterController::class, 'status']);
        Route::get('active', [ServiceMasterController::class, 'active']);
    });

    Route::prefix('voucher')->group(function () {
        Route::any('/', [VouchersController::class, 'index']);
        Route::any('/add', [VouchersController::class, 'addnew']);
        Route::any('/voucher-list', [VouchersController::class, 'voucherList']);
        Route::any('/getvoucher', [VouchersController::class, 'voucherListAPI']);

        Route::get('voucher-cart', [VoucherCartController::class, 'index']);
        Route::post('voucher-cart', [VoucherCartController::class, 'store']);
        Route::put('voucher-cart/{voucherId}', [VoucherCartController::class, 'update'])->whereNumber('voucherId');
        Route::delete('voucher-cart/{voucherId}', [VoucherCartController::class, 'destroy'])->whereNumber('voucherId');
        Route::delete('voucher-cart', [VoucherCartController::class, 'clear']);

        Route::post('voucher-checkout', [VoucherCheckoutController::class, 'checkout']);
        Route::post('voucher-purchase', [VoucherCheckoutController::class, 'purchase']);
        Route::get('voucher-orders', [VouchersController::class, 'orders']);
        Route::get('voucher-orders/{orderNo}', [VouchersController::class, 'order']);
        Route::get('my-vouchers', [VouchersController::class, 'vouchers']);

        Route::post('voucher-validate', [VouchersController::class, 'vouchervalidate']);

        Route::post('/review', [VouchersController::class, 'review']);
        Route::post('/approvals', [VouchersController::class, 'approvalList']);
    });

    Route::prefix('products')->group(function () {
        Route::any('/fetch', [ProductController::class, 'fetchproducts'])->name('products.fetch');
        Route::post('/create', [ProductController::class, 'createproducts'])->name('products.create');
        Route::post('/deleteproducts/{id}', [ProductController::class, 'deleteproducts'])->name('products.deleteproducts');
        Route::post('/fetchproductinfo/{id}', [ProductController::class, 'fetchproductinfo'])->name('products.info');
        Route::post('/fetchproductdetails/{id}', [ProductController::class, 'fetchproductdetails'])->name('products.details');
        Route::post('/createproductdetails/{id}', [ProductController::class, 'createproductdetails'])->name('products.detailscreate');
        Route::get('/fetchimages/{id}', [ProductController::class, 'fetchimages'])->name('products.fetchimages');
        Route::post('/saveimages/{id}', [ProductController::class, 'uploadimages'])->name('products.uploadimages');
        Route::get('/fetchaddresses/{id}', [ProductController::class, 'fetchaddresses'])->name('products.fetchaddresses');
        Route::post('/saveaddresses/{id}', [ProductController::class, 'saveaddresses'])->name('products.saveaddresses');
        Route::post('/getproduct', [ProductController::class, 'getproductAPI'])->name('products.getproduct');
        Route::post('/orders_place', [ProductController::class, 'placeOrder'])->name('products.orders_place');
        Route::post('/orders_history', [ProductController::class, 'ordersHistory'])->name('products.orders_history');
        Route::post('/create_order_status', [ProductController::class, 'createLogs'])->name('products.create_order_status');
        Route::post('/orders_status_log/{order_id}', [ProductController::class, 'ordersStatusLog'])->name('products.orders_status_log');
    });

    Route::post('/reward/scratch-cards', [ScratchCardController::class, 'index']);
    Route::post('/reward/scratch-cards/count', [ScratchCardController::class, 'count']);
    Route::post('/reward/scratch-cards/{id}', [ScratchCardController::class, 'show'])->whereNumber('id');
    Route::post('/reward/scratch-cards/{id}/scratch', [ScratchCardController::class, 'scratch'])->whereNumber('id');

    Route::prefix('tickets')->group(function () {
        Route::post('/services', fn () => Service::where('status', 1)->get());
    });

    Route::prefix('sms')->group(function () {
        Route::post('/sendotp', [MessageController::class, 'sendOTP']);
        Route::post('/verifyotp', [MessageController::class, 'verifyOtp']);
    });

    Route::post('wallet/history', [WalletController::class, 'getWalletHistory']);
    Route::post('/wallet/balance', [WalletController::class, 'getWalletBalance']);
    Route::post('/pan-verify', [PanController::class, 'panverify']);

    Route::prefix('referrals/admin')->middleware('throttle:60,1')->group(function () {
        Route::get('/', [ReferralCampaignController::class, 'listing']);
        Route::post('campaigns', [ReferralCampaignController::class, 'create']);
        Route::patch('campaigns/{id}', [ReferralCampaignController::class, 'toggle'])->whereNumber('id');
        Route::post('influencers', [ReferralCampaignController::class, 'influencer']);
        Route::post('payments', [ReferralCampaignController::class, 'pay']);
    });
    Route::post('GoerOne/test-login', [GoerOneAuthController::class, 'testLogin'])->middleware('throttle:goerone-signup');
    Route::post('referrals/summary', [ReferralReportController::class, 'summary']);
    Route::prefix('report')->group(function () {
        Route::post('referrals', [ReferralReportController::class, 'report']);
        Route::post('vouchers', [\App\Http\Controllers\VoucherReportController::class, 'report'])->middleware('throttle:60,1');
        // Paid members by tier
        Route::post('paid-members-tier', [ReportController::class, 'paidMembersByTier']);
        Route::post('paid-members-tier/members', [ReportController::class, 'paidMembersList']);
        Route::post('paid-members-tier/export', [ReportController::class, 'paidMembersExport']);

        // Registered members (users.GoerOne = 1)
        Route::post('registered-members', [ReportController::class, 'registeredMembers']);
        Route::post('registered-members/export', [ReportController::class, 'registeredMembersExport']);
        // Performance reports (redemption based)
        Route::post('activation', [PerformanceReportController::class, 'activation']);
        Route::post('activation/members', [PerformanceReportController::class, 'activationMembersList']);
        Route::post('activation/export', [PerformanceReportController::class, 'activationExport']);

        Route::post('active-transactors', [PerformanceReportController::class, 'activeTransactors']);
        Route::post('active-transactors/members', [PerformanceReportController::class, 'transactorsList']);
        Route::post('active-transactors/export', [PerformanceReportController::class, 'transactorsExport']);

        Route::post('commission', [PerformanceReportController::class, 'commission']);
        Route::post('commission/ledger', [PerformanceReportController::class, 'commissionLedger']);
        Route::post('commission/export', [PerformanceReportController::class, 'commissionExport']);
    });

    Route::post('/legal/policy', [LegalPolicyController::class, 'fetch']);
    Route::post('/legal/save', [LegalPolicyController::class, 'save']);

    Route::post('store-settlements/my-list', [StoreSettlementController::class, 'storeIndex']); // NEW
    Route::post('store-settlements/my-due', [StoreSettlementController::class, 'storeDueTransactions']);
    Route::post('store-settlements/my-expected', [StoreSettlementController::class, 'storeExpectedTransactions']);
    Route::post('store-settlements/my-show/{id}', [StoreSettlementController::class, 'storeShow'])->whereNumber('id');

    Route::prefix('store-staff')->group(function () {
        Route::post('/', [StoreStaffController::class, 'index']);        // admin
        Route::post('/save', [StoreStaffController::class, 'save']);     // admin
        Route::post('/status', [StoreStaffController::class, 'setStatus']); // admin
        Route::post('/logs', [StoreStaffController::class, 'logs']);     // admin
        Route::post('/me', [StoreStaffController::class, 'me']);         // admin + staff
        Route::post('/payments', [StoreStaffController::class, 'payments']); // staff dashboard feed
    });

    // push notifications (customer app + partner app devices; admin -> stores)
    Route::prefix('push')->group(function () {
        Route::post('/register', [PushController::class, 'register'])->middleware('throttle:30,1');
        Route::post('/unregister', [PushController::class, 'unregister']);
        Route::post('/test', [PushController::class, 'test'])->middleware('throttle:5,1');
        Route::post('/admin/broadcast', [PushController::class, 'adminBroadcast'])->middleware('throttle:10,1');
    });

    Route::prefix('notifications')->group(function () {
        Route::post('/', [NotificationMasterController::class, 'index']);
        Route::get('/unread-count', [NotificationMasterController::class, 'unreadCount']);
        Route::post('/read-all', [NotificationMasterController::class, 'markAllRead']);
        Route::post('/{id}/read', [NotificationMasterController::class, 'markRead'])->whereNumber('id');
    });

    // admin-only configuration (UserType 1 enforced inside the controller)
    Route::prefix('support/config')->group(function () {
        Route::post('/departments', [SupportConfigController::class, 'departments']);
        Route::post('/departments/save', [SupportConfigController::class, 'saveDepartment']);
        Route::post('/department-staff', [SupportConfigController::class, 'departmentStaff']);
        Route::post('/department-staff/save', [SupportConfigController::class, 'saveDepartmentStaff']);
        Route::post('/categories', [SupportConfigController::class, 'categories']);
        Route::post('/categories/save', [SupportConfigController::class, 'saveCategory']);
        Route::post('/sla', [SupportConfigController::class, 'sla']);
        Route::post('/sla/save', [SupportConfigController::class, 'saveSla']);
    });

    // tickets: admin + staff + store + customer (role resolved from the token inside SupportActor)
    Route::prefix('support')->group(function () {
        Route::post('/options', [SupportTicketController::class, 'options']);
        Route::post('/rm', [SupportTicketController::class, 'rm']);
        Route::post('/dashboard', [SupportTicketController::class, 'dashboard']);
        Route::post('/tickets', [SupportTicketController::class, 'index']);
        Route::post('/tickets/show', [SupportTicketController::class, 'show']);
        Route::post('/tickets/create', [SupportTicketController::class, 'create'])->middleware('throttle:10,1');
        Route::post('/tickets/message', [SupportTicketController::class, 'message'])->middleware('throttle:30,1');
        Route::post('/tickets/claim', [SupportTicketController::class, 'claim']);
        Route::post('/tickets/assign', [SupportTicketController::class, 'assign']);
        Route::post('/tickets/status', [SupportTicketController::class, 'status']);
        Route::post('/tickets/priority', [SupportTicketController::class, 'priority']);
        Route::post('/tickets/convert', [SupportTicketController::class, 'convert']);
        Route::post('/tickets/resolve', [SupportTicketController::class, 'resolve']);
        Route::post('/tickets/approve', [SupportTicketController::class, 'approve']);
        Route::post('/tickets/reject', [SupportTicketController::class, 'reject']);
        Route::post('/tickets/close', [SupportTicketController::class, 'close']);
        Route::post('/tickets/reopen', [SupportTicketController::class, 'reopen']);
        Route::post('/tickets/escalate', [SupportTicketController::class, 'escalate']);
    });

    Route::post('/store/logout', [StoreAuthController::class, 'logout']);
    Route::get('/store/profile', [StoreAuthController::class, 'profile']);

});

// Store onboarding (draft -> pending). Store token, deliberately NOT behind EnsureStoreApproved.
Route::middleware('auth:sanctum')->prefix('store/onboarding')->group(function () {
    Route::get('/', [StoreOnboardingController::class, 'show']);
    Route::post('/step/{step}', [StoreOnboardingController::class, 'saveStep'])->whereNumber('step');
    Route::post('/remove-image/{imageId}', [StoreOnboardingController::class, 'removeImage']);
    Route::post('/submit', [StoreOnboardingController::class, 'submit']);
});

// Admin review of store registrations (UserType 1 is enforced inside the controller)
Route::middleware('auth:sanctum')->prefix('store/registration')->group(function () {
    Route::post('/approve', [StoreRegistrationController::class, 'approve']);
    Route::post('/reject', [StoreRegistrationController::class, 'reject']);
    Route::post('/history', [StoreRegistrationController::class, 'history']);
});

// Vendor category / vendor type master. Deliberately NOT behind EnsureStoreApproved: draft stores load the
// category + type dropdowns during onboarding. Admin-only actions are enforced inside the controller (UserType 1).
Route::middleware('auth:sanctum')->prefix('vendor-master')->group(function () {
    Route::post('/options', [VendorMasterController::class, 'options']);              // dropdowns (active only)
    Route::post('/', [VendorMasterController::class, 'index']);                       // admin: full list
    Route::post('/category/save', [VendorMasterController::class, 'saveCategory']);
    Route::post('/type/save', [VendorMasterController::class, 'saveType']);
    Route::post('/status', [VendorMasterController::class, 'setStatus']);
    Route::post('/category/delete', [VendorMasterController::class, 'deleteCategory']);
    Route::post('/type/delete', [VendorMasterController::class, 'deleteType']);
});

Route::get('/store-pay/resolve/{handle}', [StoreController::class, 'resolveByHandle'])->middleware('throttle:60,1');

// Route::middleware('auth:store')->group(function () {
//     Route::post('/store/logout', [StoreAuthController::class, 'logout']);
//     Route::get('/store/profile', [StoreAuthController::class, 'profile']);
// });

Route::middleware('apiKey')->group(function () {

    Route::any('/store/login', [StoreAuthController::class, 'login']);
    Route::any('/verify-otp-store', [StoreAuthController::class, 'verifyOtpStore']);
    Route::post('/store/start-registration', [StoreAuthController::class, 'startRegistration'])->middleware('throttle:10,1');

    Route::get('/legal/public/{type}', [LegalPolicyController::class, 'publicShow']);

    Route::prefix('sms')->group(function () {
        Route::post('/sendotp', [MessageController::class, 'sendOTP']);
        Route::post('/verifyotp', [MessageController::class, 'verifyOtp']);
    });

    Route::prefix('payment')->group(function () {
        Route::any('/scan-qrcode', [ScanPayController::class, 'scanQrcode'])->name('scan-qrcode');
        Route::any('/scan-pay', [ScanPayController::class, 'scanPay'])->name('scan-pay');
        Route::any('/payment-history', [ScanPayController::class, 'getPaymentHistory'])->name('payment-history');
        Route::any('/user-balance', [ScanPayController::class, 'getUserBalance'])->name('user-balance');
    });

    Route::prefix('GoerOne')->group(function () {
        Route::post('login', [GoerOneAuthController::class, 'login'])->middleware('throttle:goerone-signup');
        Route::post('register', [GoerOneAuthController::class, 'register'])->middleware('throttle:goerone-signup');
        Route::post('otp-verify', [GoerOneAuthController::class, 'otpverify'])->middleware('throttle:goerone-signup');
        Route::post('/users/deactivate', [GoerOneAuthController::class, 'deactivate']);
    });

    Route::post('/loyalty/program', [LoyaltyController::class, 'getLoyaltyProgram']);
    Route::post('/loyalty/city-service', [LoyaltyController::class, 'cityService']);

    Route::post('/store/fetch-store-categories', [StoreController::class, 'fetchStoreCategories']);
    Route::post('/store/search', [StoreController::class, 'search']);
    Route::post('payment/verify', [IndexController::class, 'verifyPayment']);
    Route::post('/initiate_payment', [IndexController::class, 'initiate_payment']);
    Route::any('/payment/response', [IndexController::class, 'atomresponse']);

    Route::post('/loyalty/store-reward-vouchers', [LoyaltyController::class, 'storeRewardVouchers']);

    Route::post('/reward/reward-ledger', [WalletController::class, 'RewardLedger']);
    Route::post('/reward/reward-ledger-temp', [WalletController::class, 'RewardLedgerTemp']);
    Route::post('/reward/temp-reward-processed', [WalletController::class, 'TempRewardProcessed']);

    Route::post('/store-pay/create', [StoreController::class, 'createQr'])->middleware(['auth:sanctum', EnsureStoreApproved::class, StoreStaffAccess::class]);
    Route::post('/store-pay/initiate', [StoreController::class, 'initiate']);

    Route::get('/store-pay/status/{ref}', function (Request $request, $ref) {
        $store = $request->user();
        abort_unless($store instanceof App\Models\Store, 403);
        $p = StorePayment::where('AgencyID', $store->AgencyID)->where('store_id', $store->id)->where('reference', $ref)->firstOrFail();

        return ['status' => $p->status, 'paid_at' => $p->paid_at];
    })->middleware(['auth:sanctum', EnsureStoreApproved::class, StoreStaffAccess::class]);

    Route::prefix('store-settlements')->group(function () {
        // fixed paths FIRST, so they can never be read as an {id}
        Route::post('/list', [StoreSettlementController::class, 'index']);
        Route::post('/summary', [StoreSettlementController::class, 'summary']);
        Route::post('/due', [StoreSettlementController::class, 'dueTransactions']);
        Route::post('/expected', [StoreSettlementController::class, 'expectedTransactions']);
        Route::post('/generate', [StoreSettlementController::class, 'generate']);
        Route::post('/bulk-paid', [StoreSettlementController::class, 'bulkPaid']);
        // id routes after, numeric only
        Route::post('/show/{id}', [StoreSettlementController::class, 'show'])->whereNumber('id');
        Route::post('/{id}/mark-paid', [StoreSettlementController::class, 'markPaid'])->whereNumber('id');
        Route::post('/{id}/partial-payment', [StoreSettlementController::class, 'partialPayment'])->whereNumber('id');
        Route::post('/{id}/payout-bank', [StoreSettlementController::class, 'payoutBank'])->whereNumber('id');
    });

});

Route::post('/country', [DashboardController::class, 'country'])->name('country');
Route::post('/states', [DashboardController::class, 'states'])->name('states');
Route::post('/cities', [DashboardController::class, 'cities'])->name('cities');
Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');
