<?php

namespace Tests\Feature;

use App\Http\Controllers\Auth\GoerOneAuthController;
use App\Models\LoyaltyProgram;
use App\Models\User;
use App\Models\VoucherOrder;
use App\Services\OzilConnectOtpService;
use App\Services\ReferralService;
use App\Services\Voucher\VoucherPurchaseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MembershipReferralTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'referral_test', 'database.connections.referral_test' => [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]]);
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, AgencyID INTEGER, GoerOne INTEGER)');
        DB::statement('INSERT INTO users VALUES (1,7,1),(2,7,1),(3,7,1),(4,7,1),(5,7,1),(6,7,1),(8,9,1)');
        DB::statement('CREATE TABLE incorporation_details (AgencyID, UserSysId, referral_user_id)');
        DB::statement('INSERT INTO incorporation_details VALUES (7,1,NULL),(7,2,1),(7,3,1),(7,4,1),(7,5,5),(7,6,8),(9,8,NULL)');
        DB::statement('CREATE TABLE user_card (AgencyID, user_id, status)');
        DB::statement('CREATE TABLE reward_wallet (id INTEGER PRIMARY KEY, ReferenceNo TEXT UNIQUE,
            AgencyID, UserSysId, payer_id, payee_id, customer_id, type, points, balance_points,
            description, status, redemption_id, RewardMode, PlanType, latitude, longitude,
            device_id, ip_address, uploaded_bill, created_at, updated_at)');
        DB::statement('ALTER TABLE incorporation_details ADD COLUMN referral_code TEXT');
        (require database_path('migrations/2026_12_18_000001_create_referral_tracking.php'))->up();
    }

    public function test_direct_store_payment_verifies_net_debits_and_releases_once(): void
    {
        DB::statement('CREATE TABLE store_payments (reference TEXT)');
        DB::statement('CREATE TABLE wallet (id, AgencyID, customer_id, PlanType, RefrenceNo, PType, approved, amount)');
        DB::statement("INSERT INTO wallet VALUES (8,7,2,10,'DIRECT','DR',1,7.50)");
        DB::statement("INSERT INTO reward_wallet (id,AgencyID,customer_id,payer_id,payee_id,PlanType,ReferenceNo,type,status,points)
            VALUES (9,7,2,2,7,10,'DIRECT','DR','SUCCESS',40)");
        $sale = (object) ['AgencyID' => 7, 'user_id' => 2, 'referneceNo' => 'DIRECT',
            'status' => 'completed', 'order_amount' => '50.00', 'discountCust' => '2.50'];
        $this->assertFalse(ReferralService::directStorePaid($sale, 'DIRECT', null, 9));
        $this->assertTrue(ReferralService::directStorePaid($sale, 'DIRECT', 8, 9));
        DB::table('wallet')->update(['amount' => '47.50']);
        $this->assertTrue(ReferralService::directStorePaid($sale, 'DIRECT', 8, null));
        DB::table('wallet')->update(['approved' => 0]);
        $this->assertFalse(ReferralService::directStorePaid($sale, 'DIRECT', 8, null));
        DB::table('reward_wallet')->update(['points' => '47.50']);
        foreach (['AgencyID' => 9, 'user_id' => 3, 'status' => 'failed', 'order_amount' => '0'] as $key => $value) {
            $other = clone $sale;
            $other->$key = $value;
            $this->assertFalse(ReferralService::directStorePaid($other, 'DIRECT', null, 9));
        }
        $service = app(ReferralService::class);
        $plan = (new LoyaltyProgram)->forceFill(['program_id' => 1, 'referral_coin' => 70,
            'referral_earn_type' => 1, 'max_referral_account' => null]);
        DB::transaction(fn () => $service->activate(7, 2, $plan));
        for ($i = 0; $i < 2; $i++) {
            $this->assertTrue(ReferralService::directStorePaid($sale, 'DIRECT', null, 9));
            $service->qualify(7, 2, 2, 'store_bill', '151', '50.00');
        }
        $this->assertEquals([1 => 70], DB::table('reward_wallet')->where('PlanType', 11)->pluck('points', 'customer_id')->all());
        DB::table('store_payments')->insert(['reference' => 'DIRECT']);
        $this->assertFalse(ReferralService::directStorePaid($sale, 'DIRECT', null, 9));
    }

    private function purchase(int $buyer, int $mode = 1, ?int $limit = 1, int $program = 10): void
    {
        $membership = (new LoyaltyProgram)->forceFill([
            'program_id' => $program, 'referral_coin' => 37,
            'referral_earn_type' => $mode, 'max_referral_account' => $limit,
        ]);
        $service = app(ReferralService::class);
        $before = DB::table('reward_wallet')->count();
        DB::transaction(fn () => $service->activate(7, $buyer, $membership));
        $this->assertSame($before, DB::table('reward_wallet')->count());
        $service->qualify(7, $buyer, 7, 'voucher_purchase', "V-$buyer", '25.00');
        $service->qualify(7, $buyer, 7, 'store_bill', "B-$buyer", '100.00');
    }

    public function test_both_receive_full_amount_and_cap_blocks_both_on_next_purchase(): void
    {
        $this->purchase(2, 2);
        $this->purchase(3, 2);
        $this->assertSame([1, 2], DB::table('reward_wallet')->pluck('payee_id')->all());
        $this->assertSame([37, 37], DB::table('reward_wallet')->pluck('points')->all());
        $this->purchase(4, 1, 1, 11);
        $this->assertSame(74, DB::table('reward_wallet')->where('payee_id', 1)->sum('points'));
    }

    public function test_both_users_must_be_goerone_users_in_either_mode(): void
    {
        foreach ([[0, 1], [1, 0], [0, 0], [null, 1], [1, null]] as [$inviter, $friend]) {
            DB::table('users')->where('id', 1)->update(['GoerOne' => $inviter]);
            DB::table('users')->where('id', 2)->update(['GoerOne' => $friend]);
            $this->purchase(2, 1);
            $this->purchase(2, 2);
            $this->assertSame(0, DB::table('reward_wallet')->count());
        }
        $this->purchase(3, 2);
        $this->assertSame([1, 3], DB::table('reward_wallet')->pluck('payee_id')->all());
    }

    public function test_unlimited_referrer_only_and_repeat_purchase(): void
    {
        foreach ([2, 2, 3, 4] as $buyer) {
            $this->purchase($buyer, 1, null);
        }
        $this->assertSame([1, 1, 1], DB::table('reward_wallet')->pluck('payee_id')->all());
    }

    public function test_existing_card_self_referral_missing_and_foreign_referrer_are_ineligible(): void
    {
        DB::statement("INSERT INTO user_card VALUES (7,2,'inactive')");
        foreach ([1, 2, 5, 6] as $buyer) {
            $this->purchase($buyer, 2);
        }
        $this->assertSame(0, DB::table('reward_wallet')->count());
    }

    public function test_external_campaign_is_scoped_and_only_earned_once(): void
    {
        $admin = (new User)->forceFill(['id' => 7, 'UserType' => 1, 'AgencyID' => 7, 'active' => 1]);
        Sanctum::actingAs($admin);
        $url = '/api/referrals/admin';
        $admin->withAccessToken(new PersonalAccessToken(['name' => 'auth_token']));
        $this->getJson("$url?view=influencers")->assertForbidden();
        $admin->withAccessToken(new PersonalAccessToken(['name' => 'agency-admin']));
        $this->postJson("$url/influencers", ['name' => 'Partner', 'mobile' => '9876543210'])->assertNoContent();
        $data = ['type' => 'external', 'owner' => 1, 'recipient' => 'both', 'name' => 'Winter', 'code' => 'winter10',
            'starts' => '2025-01-01', 'max_rewards' => 1, 'reward' => '25.50', 'friend_points' => 10];
        $this->postJson("$url/campaigns", $data)->assertNoContent();
        $this->postJson("$url/campaigns", $data)->assertUnprocessable();
        [, $campaign] = ReferralService::resolve(7, 'Winter10', '1234567890');
        foreach ([2, 3] as $buyer) {
            ReferralService::register(7, $buyer, $campaign);
        }
        $service = app(ReferralService::class);
        $service->qualify(7, 2, 2, 'voucher_purchase', 'pre', '50');
        $this->assertSame('membership', DB::table('referral_events')->value('state'));
        $this->purchase(2);
        $this->purchase(3);
        $this->assertSame([2], DB::table('reward_wallet')->pluck('payee_id')->all());
        $this->assertSame(['rewarded', 'limit'], DB::table('referral_events')->orderBy('id')->pluck('state')->all());
        $this->getJson("$url?view=influencers")->assertOk()->assertJsonPath('data.0.earned', 2550);
        $this->patchJson("$url/campaigns/1", ['max_rewards' => 2])->assertNoContent();
        $this->patchJson("$url/campaigns/1", ['max_rewards' => 1])->assertUnprocessable();
        $this->patchJson("$url/campaigns/1", ['active' => false])->assertNoContent();
        $this->assertSame(2, DB::table('referral_campaign_changes')->count());
        $payment = ['influencer_id' => 1, 'reference' => 'ref1', 'method' => 'UPI', 'paid_on' => '2025-01-01', 'amount' => '10.00'];
        $this->postJson("$url/payments", $payment)->assertNoContent();
        $this->postJson("$url/payments", $payment)->assertUnprocessable();
        $this->postJson("$url/payments", ['reference' => 'ref2', 'amount' => '15.51'] + $payment)->assertUnprocessable();
        $this->getJson("$url?view=influencers")->assertJsonPath('data.0.paid', 1000);
        Sanctum::actingAs((new User)->forceFill(['id' => 2, 'UserType' => 0, 'AgencyID' => 7]));
        $this->getJson("$url?view=influencers")->assertForbidden();
        $this->postJson("$url/payments", $payment)->assertForbidden();
    }

    public function test_repeated_redemption_and_foreign_agency_do_not_release_twice(): void
    {
        $s = app(ReferralService::class);
        $plan = (new LoyaltyProgram)->forceFill(['program_id' => 9, 'referral_coin' => 12]);
        DB::transaction(fn () => $s->activate(7, 2, $plan));
        $s->qualify(8, 2, 2, 'voucher_redemption', '42', '90');
        $this->assertSame(0, DB::table('reward_wallet')->count());
        for ($i = 0; $i < 2; $i++) {
            $s->qualify(7, 2, 2, 'voucher_redemption', '42', '90');
        }
        $this->assertSame(1, DB::table('reward_wallet')->count());
        $this->assertSame('voucher_redemption', DB::table('referral_events')->value('kind'));
    }

    public function test_paid_voucher_releases_once_using_owned_order_amount_and_real_wallet_debit(): void
    {
        DB::statement('ALTER TABLE users ADD COLUMN WalletBalance NUMERIC');
        DB::statement('ALTER TABLE users ADD COLUMN updated_at TEXT');
        DB::statement('CREATE TABLE voucher_orders (id INTEGER PRIMARY KEY, customer_id, order_no, total_amount, status, expires_at, updated_at)');
        DB::statement('CREATE TABLE voucher_payments (id INTEGER PRIMARY KEY, voucher_order_id, merchant_txn_id, amount, status)');
        DB::statement('CREATE TABLE wallet (id INTEGER PRIMARY KEY, AgencyID, UserSysId, customer_id, PType, amount, RefrenceNo, PaymentMode, BalanceAmount, Remark, PlanType, approved, PaymentDate, created_at, updated_at, credit_refund DEFAULT 0, IsCreditPayment DEFAULT 0, is_profit DEFAULT 0)');
        DB::statement("INSERT INTO voucher_orders VALUES (10,2,'ORDER1',20.50,'pending','2099-01-01',NULL)");
        DB::statement("INSERT INTO voucher_payments VALUES (1,10,'PAY1',20.50,'initiated')");
        $service = app(ReferralService::class);
        $plan = (new LoyaltyProgram)->forceFill(['program_id' => 9, 'referral_coin' => 12]);
        DB::transaction(fn () => $service->activate(7, 2, $plan));
        $purchase = $this->mock(VoucherPurchaseService::class);
        $purchase->shouldReceive('handleGatewayResult')->once()->andReturnUsing(function ($result) {
            $this->assertSame('20.50', $result['amount']);
            $order = VoucherOrder::findOrFail(10);
            $order->update(['status' => 'paid']);

            return $order;
        });
        $url = '/api/voucher/voucher-purchase';
        $input = ['merchant_txn_id' => 'PAY1', 'amount' => 1, 'statusCode' => 'OTS0000'];
        foreach ([3, 2] as $id) {
            Sanctum::actingAs((new User)->forceFill(['id' => $id, 'UserType' => 0, 'AgencyID' => 7]));
            $this->postJson($url, $input)->assertStatus($id === 3 ? 404 : 422);
        }
        $this->assertSame(0, DB::table('reward_wallet')->count());
        DB::statement('INSERT INTO wallet (AgencyID,customer_id,BalanceAmount) VALUES (7,2,50)');
        $this->postJson($url, ['statusCode' => 'FAILED'] + $input)->assertUnprocessable();
        $this->postJson($url, $input)->assertOk();
        $this->postJson($url, $input)->assertOk();
        $this->assertEquals(29.50, DB::table('wallet')->where('PType', 'DR')->sole()->BalanceAmount);
        $this->assertSame(1, DB::table('reward_wallet')->count());
        $this->assertSame('ORDER1', DB::table('referral_events')->value('reference'));
    }

    public function test_new_customer_otp_response_preserves_the_original_json(): void
    {
        DB::statement('ALTER TABLE users ADD COLUMN mobile TEXT');
        DB::statement('ALTER TABLE users ADD COLUMN UserType INTEGER');
        $mobile = '9000000011';
        $otp = (string) random_int(100000, 999999);
        $this->mock(OzilConnectOtpService::class)
            ->shouldReceive('verify')->once()->with($mobile, $otp)->andReturnTrue();
        $request = Request::create('/api/GoerOne/otp-verify', 'POST', [
            'GoerOne' => true, 'mobile' => $mobile, 'otp' => $otp,
        ]);
        $request->setUserResolver(fn () => (new User)->forceFill(['id' => 7, 'UserType' => 1]));
        $response = app(GoerOneAuthController::class)->otpverify($request);
        $this->assertSame([
            'status' => ['success' => true, 'httpStatus' => 200],
            'loggedin' => false,
            'message' => 'OTP verified successfully',
        ], $response->getData(true));
        $this->assertSame([], $response->headers->getCookies());
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $this->assertFalse($response->headers->has('X-Signup-Proof'));
    }

    private function prepareCampaignRegistration(): void
    {
        foreach (['UserSysId', 'title', 'name', 'fname', 'lname', 'mobile', 'countrycode', 'UserType', 'email', 'active', 'WalletStatus', 'password', 'created_at', 'updated_at'] as $column) {
            DB::statement("ALTER TABLE users ADD COLUMN $column TEXT");
        }
        foreach (['mobile', 'agencyName', 'email', 'VIPAgency', 'IsMobileVerify', 'referral_earning', 'leadsource', 'onboarding_process', 'tax_number', 'logo', 'address', 'address1', 'country', 'city', 'pincode', 'addressproof', 'created_at', 'updated_at'] as $column) {
            DB::statement("ALTER TABLE incorporation_details ADD COLUMN $column TEXT");
        }
        DB::statement('CREATE TABLE mst_currency (id INTEGER)');
        DB::statement('CREATE TABLE personal_access_tokens (id INTEGER PRIMARY KEY, tokenable_type, tokenable_id, name, token, abilities, expires_at, created_at, updated_at)');
        DB::table('referral_codes')->insert(['agency' => 7, 'code' => 'PROMO']);
        DB::table('referral_campaigns')->insert([
            'agency' => 7, 'code' => 'PROMO', 'name' => 'Promo', 'inviter' => 1, 'inviter_points' => 20,
            'friend_points' => 10, 'commission_paise' => 0, 'starts' => '2020-01-01', 'created_by' => 7,
        ]);
    }

    public function test_referred_registration_accepts_original_payload_without_extra_signup_state(): void
    {
        $this->prepareCampaignRegistration();
        $mobile = '9000000011';
        $request = Request::create('/api/GoerOne/register', 'POST', [
            'GoerOne' => true, 'mobile' => $mobile, 'name' => 'Customer', 'title' => 'Mr',
            'email' => 'customer@example.com', 'referral_code' => 'PROMO',
        ]);
        $request->setUserResolver(fn () => (new User)->forceFill(['id' => 7, 'UserType' => 1]));
        $controller = app(GoerOneAuthController::class);
        $success = $controller->register($request);
        $this->assertTrue($success->getData(true)['loggedin']);
        $this->assertSame([], $success->headers->getCookies());
        $this->assertSame(1, DB::table('referral_events')->count());
    }

    public function test_unavailable_campaign_registers_without_any_referral_reward(): void
    {
        $this->prepareCampaignRegistration();
        $today = today('Asia/Kolkata');
        $controller = app(GoerOneAuthController::class);
        foreach (['UNKNOWN', 'BAD CODE', str_repeat('X', 33)] as $invalid) {
            $this->assertSame([null, null], ReferralService::resolve(7, $invalid, '9000000010'));
        }
        foreach ([
            ['ends' => $today->copy()->subDay()->toDateString()],
            ['active' => false],
            ['starts' => $today->copy()->addDay()->toDateString()],
            ['rewarded' => 1, 'max_rewards' => 1],
        ] as $index => $changes) {
            DB::table('referral_campaigns')->update($changes + ['starts' => '2020-01-01', 'ends' => null, 'active' => true]);
            $mobile = '900000001'.$index;
            $request = Request::create('/api/GoerOne/register', 'POST', [
                'GoerOne' => true, 'mobile' => $mobile, 'name' => 'Customer', 'title' => 'Mr',
                'email' => "test$index@example.com", 'referral_code' => 'PROMO',
            ]);
            $request->setUserResolver(fn () => (new User)->forceFill(['id' => 7, 'UserType' => 1]));
            $response = $controller->register($request);
            $this->assertTrue($response->getData(true)['loggedin']);
            $profile = DB::table('incorporation_details')->where('mobile', $mobile)->sole();
            $this->assertNull($profile->referral_user_id);
            $this->purchase($profile->UserSysId, 2);
        }
        $this->assertSame(0, DB::table('referral_events')->count());
        $this->assertSame(0, DB::table('reward_wallet')->count());
    }
}
