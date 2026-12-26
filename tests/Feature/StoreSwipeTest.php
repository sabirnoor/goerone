<?php

namespace Tests\Feature;

use App\Http\Controllers\API\LoyaltyController;
use App\Models\Store;
use App\Models\User;
use App\Services\StoreSwipeService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StoreSwipeTest extends TestCase
{
    private StoreSwipeService $service;

    private Store $store;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['swipes.enforce_limits' => true, 'category.enabled' => false, 'category.online' => false]);
        config(['database.default' => 'swipe_fixture', 'database.connections.swipe_fixture' => [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]]);
        Carbon::setTestNow('2026-12-21 13:00:00');
        (require database_path('migrations/2026_12_21_000001_create_store_swipe_checkouts.php'))->up();
        DB::statement('CREATE TABLE redemption (redemption_id INTEGER PRIMARY KEY, AgencyID INTEGER, user_id INTEGER, stores_id INTEGER, status TEXT, redemption_date TEXT, discountCust NUMERIC, referneceNo TEXT)');
        DB::statement('CREATE TABLE reward_wallet_temp (redemption_id INTEGER, AgencyID INTEGER, status TEXT, points NUMERIC)');
        DB::statement('CREATE TABLE store_payments (id INTEGER PRIMARY KEY, reference TEXT, AgencyID INTEGER, customer_id INTEGER, store_id INTEGER, amount NUMERIC, status TEXT)');
        DB::statement('CREATE TABLE stores (id INTEGER, AgencyID INTEGER, swipelimit INTEGER, monthlyswipe INTEGER, swipeinyear INTEGER, vendortype INTEGER, registration_status TEXT, is_active INTEGER)');
        DB::statement('CREATE TABLE reward (reward_id INTEGER, AgencyID INTEGER, is_active INTEGER, isdefault INTEGER, dealtype INTEGER, dealvalue INTEGER, discount_enabled INTEGER, store_disc_type INTEGER, store_disc_value INTEGER)');
        DB::statement('CREATE TABLE stores_mapping (reward_id INTEGER, AgencyID INTEGER, stores_id INTEGER, isdelete INTEGER)');
        DB::statement("INSERT INTO stores VALUES (5,1,1,2,3,0,'approved',1)");
        DB::statement('INSERT INTO reward VALUES (7,1,1,0,0,5,1,0,10)');
        DB::statement('INSERT INTO stores_mapping VALUES (7,1,5,0)');
        $this->store = Store::findOrFail(5);
        $this->customer = (new User)->forceFill(['id' => 8, 'AgencyID' => 1, 'UserType' => 2, 'active' => 1]);
        $this->service = app(StoreSwipeService::class);
    }

    public function test_category_wire_limits_and_tampering(): void
    {
        $wire = '1';
        for ($i = 10; $i < 25; $i++) {
            $wire .= ";$i,10$i,1000000";
        }
        $wire .= ';25,1,100';
        $wire = str_pad($wire, 250, '0');
        $this->assertSame(250, strlen($wire));
        $this->assertCount(16, \App\Services\CategoryCashback::decode($wire));
        foreach ([$wire.'0', '0;1,2,0', '0;1,2,100;1,2,100', '1;11,101,100', '0;1,2,-1', '0;1,2,1.2', '0;1,2,100;'] as $bad) {
            try {
                \App\Services\CategoryCashback::decode($bad);
                $this->fail('Invalid payload accepted.');
            } catch (HttpException $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
        }
    }

    private function categoryFixtures(): void
    {
        config(['category.enabled' => true, 'category.online' => true]);
        DB::unprepared("
            ALTER TABLE store_swipe_checkouts ADD category_quote TEXT;
            ALTER TABLE reward ADD category_service_id INTEGER;
            ALTER TABLE reward ADD isMultipleReward INTEGER DEFAULT 0;
            ALTER TABLE reward ADD approval_status INTEGER DEFAULT 1;
            ALTER TABLE reward ADD program_id INTEGER DEFAULT 4;
            ALTER TABLE reward ADD stock_quantity INTEGER;
            ALTER TABLE reward ADD start_date TEXT;
            ALTER TABLE reward ADD end_date TEXT;
            ALTER TABLE reward ADD rewardtype INTEGER DEFAULT 0;
            ALTER TABLE reward ADD rewardvalue NUMERIC DEFAULT 5;
            ALTER TABLE reward ADD ordervalue INTEGER DEFAULT 0;
            ALTER TABLE reward ADD max_reward_value INTEGER DEFAULT 100;
            CREATE TABLE store_service_mapping (AgencyID INTEGER, store_id INTEGER, service_id INTEGER);
            INSERT INTO store_service_mapping VALUES (1,5,11),(1,5,12);
            CREATE TABLE service_masters (id INTEGER, AgencyID INTEGER, status INTEGER, service_name TEXT);
            INSERT INTO service_masters VALUES (11,1,1,'Mobile'),(12,1,1,'Appliances');
            CREATE TABLE user_card (AgencyID INTEGER,user_id INTEGER,card_id INTEGER,status TEXT,deactivation_date TEXT);
            INSERT INTO user_card VALUES (1,8,9,'active','2027-01-01');
            CREATE TABLE loyalty_card (card_id INTEGER,program_id INTEGER,AgencyID INTEGER);
            INSERT INTO loyalty_card VALUES (9,4,1);
            INSERT INTO reward (reward_id,AgencyID,is_active,isdefault,isMultipleReward,category_service_id,dealtype,dealvalue)
            VALUES (1,1,1,1,0,NULL,0,0),(2,1,1,0,1,NULL,0,0),(101,1,1,0,0,11,0,3),(102,1,1,0,0,12,0,4);
            INSERT INTO stores_mapping VALUES (101,1,5,0),(102,1,5,0);
        ");
    }

    public function test_catalog_permission_is_separate_from_billing_and_offer_management(): void
    {
        DB::statement('CREATE TABLE store_staff (id INTEGER, AgencyID INTEGER, store_id INTEGER, permissions TEXT, is_active INTEGER)');
        DB::table('store_staff')->insert(['id' => 20, 'AgencyID' => 1, 'store_id' => 5, 'is_active' => 1,
            'permissions' => json_encode(\App\Models\StoreStaff::DEFAULT_PERMISSIONS)]);
        $this->store->withAccessToken((object) ['abilities' => ['staff:20']]);
        $gate = new \App\Http\Middleware\StoreStaffAccess();
        $call = function ($path) use ($gate) {
            $req = Request::create('/api/'.$path, 'POST');
            $req->setUserResolver(fn () => $this->store);
            return $gate->handle($req, fn () => response()->noContent())->getStatusCode();
        };
        $this->assertSame(403, $call('service-master/save'));
        DB::table('store_staff')->update(['permissions' => json_encode(['manage_catalog'])]);
        foreach (['list', 'save', 'status'] as $action) {
            $this->assertSame(204, $call('service-master/'.$action));
        }
        $this->assertSame(403, $call('loyalty/addreward'));
        $this->assertSame(403, $call('voucher/add'));
        $this->assertSame(403, $call('store-pay/create'));
    }

    public function test_checkout_requires_category_assignment_in_the_same_store_and_agency(): void
    {
        $this->categoryFixtures();
        DB::table('store_service_mapping')->where('service_id', 11)->update(['store_id' => 6]);
        DB::table('store_service_mapping')->insert(['AgencyID' => 2, 'store_id' => 5, 'service_id' => 11]);
        $this->assertSame([12], \App\Services\CategoryCashback::available($this->store)->pluck('s.id')->all());
    }

    public function test_cash_offers_require_a_verified_customer_in_the_same_store_session(): void
    {
        $this->categoryFixtures();
        DB::unprepared("CREATE TABLE users (id INTEGER, AgencyID INTEGER, active INTEGER, UserType INTEGER, mobile TEXT);
            INSERT INTO users VALUES (8,1,1,2,'9999999999'),(9,1,1,2,'8888888888')");
        $this->store->withAccessToken((object) ['id' => 27]);
        $this->mock(\App\Services\OzilConnectOtpService::class)->shouldReceive('verify')->once()->andReturnTrue();
        $controller = app(LoyaltyController::class);
        $preview = function ($id) use ($controller) {
            $request = Request::create('/', 'POST', ['store_id' => 5, 'user_id' => $id]);
            $request->setUserResolver(fn () => $this->store);
            return $controller->swipeEligibility($request, $this->service)->getData(true)['data'];
        };
        $this->assertArrayNotHasKey('category_offers', $preview(8));
        cache()->put('cash:1:5:27:challenge', ['id' => 8, 'phone' => hash('sha256', '9999999999')], 300);
        $otp = Request::create('/', 'POST', ['otp' => '123456']);
        $otp->setUserResolver(fn () => $this->store);
        $controller->verifyCashCustomer($otp);
        $this->assertCount(2, $preview(8)['category_offers']);
        $this->assertArrayNotHasKey('category_offers', $preview(9));
        $this->store->withAccessToken((object) ['id' => 28]);
        $this->assertArrayNotHasKey('category_offers', $preview(8));
        $this->store->withAccessToken((object) ['id' => 27]);
        $this->expectException(HttpException::class);
        $controller->verifyCashCustomer($otp);
    }

    public function test_store_qr_routes_preserve_sanctum_staff_and_agency_checks(): void
    {
        DB::unprepared("
            CREATE TABLE users (id INTEGER, api_token TEXT, name TEXT, CreditLimitStatus, BNPLCreditStatus, UserType);
            CREATE TABLE mst_currency (id INTEGER);
            CREATE TABLE incorporation_details (UserSysId);
            CREATE TABLE personal_access_tokens (id INTEGER PRIMARY KEY, tokenable_type, tokenable_id, name, token, abilities, last_used_at, expires_at, created_at, updated_at);
            CREATE TABLE store_staff (id INTEGER, AgencyID, store_id, permissions, is_active);
            CREATE TABLE wallet (id, AgencyID, customer_id, IsCreditPayment, is_profit, PType, amount, BalanceAmount, RefrenceNo, Remark, PaymentDate, created_at);
            CREATE TABLE reward_wallet (AgencyID, customer_id, type, status, points);
            CREATE TABLE reward_earn_temp (AgencyID, rewardearn, order_amount, user_id);
            ALTER TABLE store_payments ADD service_id INTEGER;
            ALTER TABLE store_payments ADD UserSysId INTEGER;
            ALTER TABLE store_payments ADD qr_generated_at TEXT;
            ALTER TABLE store_payments ADD expires_at TEXT;
            ALTER TABLE store_payments ADD paid_at TEXT;
            ALTER TABLE store_payments ADD created_at TEXT;
            ALTER TABLE store_payments ADD updated_at TEXT;
        ");
        DB::table('users')->insert(['id' => 1, 'api_token' => hash('sha256', 'fixture-key')]);
        DB::table('store_staff')->insert(['id' => 20, 'AgencyID' => 1, 'store_id' => 5, 'permissions' => '[]', 'is_active' => 1]);
        $url = '/api/store-pay/create';
        $bill = ['store_id' => 5, 'amount' => 100, 'reference' => 'QR1'];
        $this->postJson($url, $bill)->assertUnauthorized();
        $this->withToken($this->store->createToken('staff', ['staff:20'])->plainTextToken);
        $this->withHeader('apiKey', 'wrong')->postJson($url, $bill)->assertUnauthorized();
        $this->withHeader('apiKey', 'fixture-key')->postJson($url, $bill)->assertForbidden();
        DB::table('store_staff')->update(['permissions' => json_encode(['create_bill'])]);
        $this->postJson($url, $bill)->assertOk()->assertJsonPath('qr.ref', 'QR1');
        $this->getJson('/api/store-pay/status/QR1')->assertOk()->assertJsonPath('status', 'pending');
        $this->postJson($url, $bill)->assertUnprocessable();
        $this->assertDatabaseCount('store_payments', 1);
        DB::table('store_staff')->update(['permissions' => '[]']);
        $this->getJson('/api/store-pay/status/QR1')->assertForbidden();
        auth()->forgetGuards();
        $this->withToken($this->store->createToken('owner')->plainTextToken);
        $bill['reference'] = 'QR2';
        $this->postJson($url, $bill)->assertOk()->assertJsonPath('qr.ref', 'QR2');
        $this->getJson('/api/store-pay/status/QR2')->assertOk()->assertJsonPath('status', 'pending');

        $this->categoryFixtures();
        DB::statement('ALTER TABLE store_payments ADD category_lines TEXT');
        $bill['reference'] = 'K7Q2XM9B';
        $bill['category_lines'] = [['service_id' => 11, 'amount_paise' => 10000]];
        $created = $this->postJson($url, $bill)->assertOk();
        $ref = $created->json('qr.ref');
        $this->assertSame($bill['reference'], $ref);
        $this->assertSame($ref, $created->json('payment.reference'));
        $this->getJson('/api/store-pay/status/'.$ref)->assertOk()->assertJsonPath('status', 'pending');
        $this->postJson($url, $bill)->assertUnprocessable();
        $bill['reference'] = 'K7Q2XM9C';
        DB::unprepared('CREATE TRIGGER shorten_reference AFTER INSERT ON store_payments
            BEGIN UPDATE store_payments SET reference = substr(NEW.reference,1,6) WHERE id = NEW.id; END');
        $this->postJson($url, $bill)->assertStatus(409);
        $this->assertDatabaseCount('store_payments', 3);
    }

    public function test_store_bill_is_locked_to_original_lines_and_member(): void
    {
        $this->categoryFixtures();
        DB::unprepared("
            ALTER TABLE store_payments ADD category_lines TEXT;
            ALTER TABLE store_payments ADD service_id INTEGER;
            ALTER TABLE store_payments ADD UserSysId INTEGER;
            ALTER TABLE store_payments ADD qr_generated_at TEXT;
            ALTER TABLE store_payments ADD initiated_at TEXT;
            ALTER TABLE store_payments ADD expires_at TEXT;
            ALTER TABLE store_payments ADD created_at TEXT;
            ALTER TABLE store_payments ADD updated_at TEXT;
        ");
        $controller = app(\App\Http\Controllers\API\StoreController::class);
        $request = Request::create('/', 'POST', ['store_id' => 5, 'reference' => 'R1', 'amount' => 300,
            'category_lines' => [['service_id' => 11, 'amount_paise' => 10000], ['service_id' => 12, 'amount_paise' => 20000]]]);
        $other = (clone $this->store)->forceFill(['id' => 99]);
        $request->setUserResolver(fn () => $other);
        try {
            $controller->createQr($request);
            $this->fail('Cross-store QR accepted');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $request->setUserResolver(fn () => $this->store);
        $ref = $controller->createQr($request)->getData(true)['qr']['ref'];
        $this->assertSame('R1', $ref);
        DB::table('store_payments')->update(['id' => 1]);
        $preview = Request::create('/', 'POST', ['store_id' => 5, 'bill_ref' => $ref]);
        $preview->setUserResolver(fn () => $this->customer);
        $data = app(LoyaltyController::class)->swipeEligibility($preview, $this->service)->getData(true)['data']['category_bill'];
        $this->assertSame('1;11,101,10000;12,102,20000', $data['payload']);
        $this->assertSame(1500, $data['cashback_paise']);
        $legacy = Request::create('/', 'POST', ['reference' => $ref]);
        $legacy->setUserResolver(fn () => $this->customer);
        try {
            $controller->initiate($legacy);
            $this->fail('Legacy checkout accepted an itemized bill.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $start = Request::create('/', 'POST', ['reference' => $ref, 'category_supported' => true]);
        $start->setUserResolver(fn () => $this->customer);
        $this->assertTrue($controller->initiate($start)->getData(true)['status']['success']);
        $input = ['ref' => $ref, 'order_amount' => 300];
        foreach ([null, '1;11,101,20000;12,102,10000'] as $bad) {
            try {
                $this->service->checkout($this->store, $this->customer, $input + ['category_payload' => $bad]);
                $this->fail('Altered bill accepted');
            } catch (HttpResponseException $e) {
                $this->assertSame(409, $e->getResponse()->getStatusCode());
            }
        }
        $quote = $this->service->checkout($this->store, $this->customer, $input + ['category_payload' => $data['payload']]);
        $this->assertSame('15.00', $quote['pricing']['cashback']);
        $this->assertSame('0.00', $quote['discount']);
    }

    private function voucherFixtures(): void
    {
        $this->categoryFixtures();
        DB::unprepared("
            ALTER TABLE stores ADD store_name TEXT;
            ALTER TABLE stores ADD address TEXT;
            ALTER TABLE stores ADD phone TEXT;
            ALTER TABLE store_payments ADD category_lines TEXT;
            ALTER TABLE store_payments ADD expires_at TEXT;
            CREATE TABLE vouchers (id INTEGER PRIMARY KEY, store_id INTEGER, is_welcome INTEGER, service_id INTEGER, redemption_type INTEGER);
            CREATE TABLE voucher_stores (voucher_id INTEGER, store_id INTEGER);
            CREATE TABLE customer_vouchers (id INTEGER PRIMARY KEY, AgencyID INTEGER, customer_id INTEGER, voucher_id INTEGER,
                voucher_code TEXT, status TEXT, face_value NUMERIC, used_ref TEXT, used_at TEXT, updated_at TEXT);
            INSERT INTO vouchers VALUES (2,5,0,11,3);
            INSERT INTO customer_vouchers VALUES (7,1,8,2,'ITEM50','active',50,NULL,NULL,NULL);
        ");
    }

    public function test_customer_categories_only_accept_general_vouchers(): void
    {
        $this->voucherFixtures();
        $input = ['ref' => 'DIRECT', 'order_amount' => 300, 'voucher_code' => 'ITEM50', 'category_payload' => '1;11,101,10000;12,102,20000'];
        try {
            $this->service->checkout($this->store, $this->customer, $input);
            $this->fail('Customer-entered category accepted for restricted voucher');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        DB::table('vouchers')->update(['service_id' => null]);
        DB::statement('CREATE TABLE users (id INTEGER, name TEXT)');
        $request = Request::create('/', 'POST', $input + ['store_id' => 5]);
        $request->setUserResolver(fn () => $this->customer);
        $preview = app(\App\Http\Controllers\API\VouchersController::class)->vouchervalidate($request);
        $this->assertSame(1250, $preview->getData(true)['data']['cashback_paise']);
        $quote = $this->service->checkout($this->store, $this->customer, $input + ['expected_cashback_paise' => 1250]);
        $this->assertSame([1666, 3334], $quote['allocation']['shares']);
        $this->assertSame('12.50', $quote['pricing']['cashback']);
        $result = app(\App\Services\Voucher\VoucherRedeemService::class)->redeem(
            $this->customer, 'ITEM50', 300, 'CustomerUsed', 'DIRECT', storeId: 5,
            expectedAllocation: $quote['allocation'], categoryLines: $quote['category']['lines']
        );
        $this->assertEquals(250, $result['payable']);
    }

    public function test_itemized_voucher_checkout_and_locked_redemption(): void
    {
        $this->voucherFixtures();
        $lines = [['service_id' => 11, 'amount_paise' => 10000], ['service_id' => 12, 'amount_paise' => 20000]];
        DB::table('store_payments')->insert(['AgencyID' => 1, 'store_id' => 5, 'customer_id' => 8, 'reference' => 'ITEM',
            'amount' => 300, 'status' => 'initiated', 'expires_at' => now()->addMinutes(10), 'category_lines' => json_encode($lines)]);
        $input = ['ref' => 'ITEM', 'order_amount' => 300, 'voucher_code' => 'ITEM50', 'category_payload' => '1;11,101,10000;12,102,20000'];
        $quote = $this->service->checkout($this->store, $this->customer, $input);
        $this->assertSame([5000, 0], $quote['category']['voucher']['shares']);
        $redeem = fn () => app(\App\Services\Voucher\VoucherRedeemService::class)->redeem(
            $this->customer, 'ITEM50', 300, 'CustomerUsed', 'ITEM', storeId: 5, expectedAllocation: $quote['allocation']
        );
        $this->assertEquals(250, $redeem()['payable']);
        $this->expectException(\App\Exceptions\VoucherException::class);
        $this->expectExceptionMessage('already been used');
        $redeem();
    }

    public function test_itemized_voucher_uses_purchased_service_and_net_cashback(): void
    {
        $voucher = new \App\Models\CustomerVoucher(['face_value' => '50.01']);
        $voucher->setRelation('voucher', (object) ['service_id' => 12, 'min_purchase_value' => 90, 'redemption_type' => 3]);
        $voucher->setRelation('orderItem', (object) ['voucher_snapshot' => ['service_id' => 11]]);
        $lines = [['service_id' => 11, 'amount_paise' => 10000], ['service_id' => 12, 'amount_paise' => 20000]];
        $shares = \App\Services\Voucher\ServiceBillRule::allocation($voucher, $lines)['shares'];
        $this->assertSame([5001, 0], $shares);
        $offers = array_map(fn ($id) => ['service_id' => $id, 'reward_id' => $id,
            'rewardtype' => 0, 'rewardvalue' => 10, 'max_reward_value' => 100, 'dealtype' => 0, 'dealvalue' => 2], [11, 12]);
        $result = \App\Services\CategoryCashback::calculate($lines, $offers, 30000, false, true, $shares);
        $this->assertSame([500, 2000], array_column($result, 'cashback_paise'));
        $this->assertSame([200, 400], array_column($result, 'commission_paise'));
        $voucher->orderItem->voucher_snapshot = ['service_id' => null];
        $voucher->face_value = '50.00';
        $this->assertSame([1666, 3334], \App\Services\Voucher\ServiceBillRule::allocation($voucher, $lines)['shares']);
        foreach ([13, 11] as $service) {
            $voucher->orderItem->voucher_snapshot = ['service_id' => $service];
            $voucher->voucher->min_purchase_value = 101;
            try {
                \App\Services\Voucher\ServiceBillRule::allocation($voucher, $lines);
                $this->fail('Missing service or insufficient matching amount accepted.');
            } catch (\App\Exceptions\VoucherException $e) {
                $this->assertStringContainsString('Matching purchases', $e->getMessage());
            }
        }
    }

    public function test_category_quote_is_bound_to_bill_and_keeps_one_swipe(): void
    {
        $this->categoryFixtures();
        $input = ['ref' => 'category1', 'order_amount' => 300, 'category_payload' => '1;11,101,10000;12,102,20000'];
        $quote = $this->service->checkout($this->store, $this->customer, $input, true);
        $this->assertEquals(2, $quote['reward']->reward_id);
        $this->assertSame('15.00', $quote['pricing']['cashback']);
        $this->assertSame('11.00', $quote['pricing']['commission']);
        $this->assertSame('0.00', $quote['discount']);
        $this->assertSame(1, DB::table('store_swipe_checkouts')->count());
        $this->service->checkout($this->store, $this->customer, $input + ['pg_fee' => true]);
        try {
            $this->service->checkout($this->store, $this->customer, ['ref' => 'category1', 'order_amount' => 300]);
            $this->fail('Missing breakdown accepted.');
        } catch (HttpResponseException $e) {
            $this->assertSame(409, $e->getResponse()->getStatusCode());
        }
        $this->expectException(HttpException::class);
        $input['category_payload'] = '1;11,101,20000;12,102,10000';
        $this->service->checkout($this->store, $this->customer, $input);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sale(int $id, ?string $reward = null, int $discount = 0, string $status = 'completed'): void
    {
        DB::table('redemption')->insert([
            'redemption_id' => $id, 'AgencyID' => 1, 'user_id' => 8, 'stores_id' => 5, 'status' => $status,
            'redemption_date' => now(), 'discountCust' => $discount, 'referneceNo' => 'sale'.$id,
        ]);
        if ($reward) {
            DB::table('reward_wallet_temp')->insert(['redemption_id' => $id, 'AgencyID' => 1, 'status' => $reward, 'points' => 10]);
        }
    }

    private function state(): array
    {
        return $this->service->eligibility($this->store, $this->customer);
    }

    private function quote(string $ref, bool $eligible = true, bool $reserve = false): array
    {
        return $this->service->checkout($this->store, $this->customer, [
            'ref' => $ref, 'order_amount' => 1000, 'reward_id' => 7,
            'expected_reward_eligible' => $eligible, 'expected_discount' => $eligible ? '100.00' : '0.00',
        ], $reserve);
    }

    public function test_scope_statuses_and_resets(): void
    {
        $this->sale(1, 'SUCCESS', 100);
        $this->sale(2, 'PENDING');
        $this->sale(3, 'FAILED', 100);
        $this->sale(4);
        $this->sale(5, null, 100, 'cancelled');
        DB::statement("INSERT INTO redemption VALUES (6,2,8,5,'completed','2026-12-21 11:00:00',1,'x'),(7,1,9,5,'completed','2026-12-21 11:00:00',1,'y'),(8,1,8,6,'completed','2026-12-21 11:00:00',1,'z')");
        $this->assertSame(2, $this->state()['daily_used']);
        $this->assertSame('DAILY_LIMIT_REACHED', $this->state()['reason_code']);
        $this->assertTrue($this->state()['payment_allowed']);
        $this->assertSame('2026-12-22T00:00:00+05:30', $this->state()['next_eligible_at']);
        DB::table('reward_wallet_temp')->where('redemption_id', 2)->update(['status' => 'FAILED']);
        $this->assertSame(1, $this->state()['daily_remaining']);
        $this->sale(9, null, 100);
        Carbon::setTestNow('2026-12-22 00:00:00');
        $this->assertTrue($this->state()['reward_eligible']);
        $this->sale(10, null, 100);
        $this->assertSame('YEARLY_LIMIT_REACHED', $this->state()['reason_code']);
        Carbon::setTestNow('2027-01-01 00:00:00');
        $this->assertSame(3, $this->state()['yearly_remaining']);
        $this->store->swipelimit = 0;
        $this->assertSame('UNLIMITED', $this->state()['reason_code']);
        $this->assertNull($this->state()['daily_remaining']);
    }

    public function test_last_slot_retry_and_expiry(): void
    {
        $this->sale(1, 'PENDING');
        $first = $this->quote('one', true, true);
        $this->assertSame('100.00', $first['discount']);
        $this->quote('one', true, true);
        $this->assertSame(1, $this->state()['reserved']);
        $this->assertSame('SWIPE_RESERVED', $this->state()['reason_code']);
        $other = $this->quote('two', false, true);
        $this->assertSame('0.00', $other['discount']);
        $this->assertEquals(50, $other['pricing']['commission']);
        $this->assertSame(0, $other['pricing']['store_discount']);
        $this->assertTrue($this->quote('one')['state']['reward_eligible']);
        Carbon::setTestNow(now()->addMinutes(16));
        $this->assertSame(1, $this->state()['daily_remaining']);
    }

    public function test_consumed_reservation_and_duplicate(): void
    {
        $quote = $this->quote('sale1', true, true);
        $this->sale(1, 'PENDING', 100);
        $this->service->record($this->store, $this->customer, 'sale1', 1000, 7, $quote, 1, true);
        $this->assertTrue($this->service->result($this->customer, 5, 'sale1', 1)['reward_applied']);
        $other = (clone $this->customer)->forceFill(['id' => 9]);
        $this->assertNull($this->service->result($other, 5, 'sale1', 1));
        $this->assertSame(0, $this->state()['reserved']);
        $this->assertSame(1, $this->state()['daily_used']);
        $this->expectException(HttpResponseException::class);
        $this->quote('sale1');
    }

    public function test_stale_price_is_rejected_before_debit(): void
    {
        $this->sale(1, 'PENDING');
        $this->sale(2, 'SUCCESS');
        $this->assertFalse($this->quote('full', false)['state']['reward_eligible']);
        $this->expectException(HttpResponseException::class);
        $this->quote('stale');
    }

    public function test_customer_endpoint(): void
    {
        $request = Request::create('/', 'POST', ['store_id' => 5]);
        $request->setUserResolver(fn () => $this->customer);
        $controller = app(LoyaltyController::class);
        $response = $controller->swipeEligibility($request, $this->service);
        $this->assertSame(2, $response->getData(true)['data']['daily_remaining']);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function test_store_cannot_query_another_store(): void
    {
        $request = Request::create('/', 'POST', ['store_id' => 6, 'user_id' => 8]);
        $request->setUserResolver(fn () => $this->store);
        $this->expectException(HttpException::class);
        app(LoyaltyController::class)->swipeEligibility($request, $this->service);
    }

    public function test_reservation_endpoint_can_retry_but_cannot_change_the_bill(): void
    {
        $input = ['store_id' => 5, 'reserve' => true, 'ref' => 'orderA', 'reward_id' => 7, 'order_amount' => 1000,
            'expected_discount' => '100.00', 'expected_reward_eligible' => true];
        $controller = app(LoyaltyController::class);
        foreach ([1000, 1000, 1001] as $amount) {
            $input['order_amount'] = $amount;
            $request = Request::create('/', 'POST', $input);
            $request->setUserResolver(fn () => $this->customer);
            if ($amount !== 1000) {
                $this->expectException(HttpResponseException::class);
            }
            $response = $controller->swipeEligibility($request, $this->service);
            $this->assertSame('2026-12-21T13:15:00+05:30', $response->getData(true)['data']['reserved_until']);
            $this->assertSame(1, $this->state()['reserved']);
        }
    }

    public function test_reject_another_customers_bill(): void
    {
        DB::statement("INSERT INTO store_payments VALUES (1,'bill',1,9,5,1000,'initiated')");
        $this->expectException(HttpResponseException::class);
        $this->quote('bill');
    }

    public function test_zero_benefit_does_not_hold_the_last_slot(): void
    {
        DB::table('reward')->update(['store_disc_value' => 0]);
        $this->service->checkout($this->store, $this->customer, ['ref' => 'plain', 'order_amount' => 1000, 'reward_id' => 7], true);
        $this->assertSame(0, $this->state()['reserved']);
    }

    public function test_mismatched_agency_fails_closed(): void
    {
        $this->customer->AgencyID = 2;
        $this->expectException(HttpException::class);
        $this->state();
    }

    public function test_customer_cannot_select_a_different_identity(): void
    {
        $request = Request::create('/', 'POST', ['store_id' => 5, 'user_id' => 9]);
        $request->setUserResolver(fn () => $this->customer);
        $this->expectException(ValidationException::class);
        app(LoyaltyController::class)->swipeEligibility($request,$this->service);
    }

    public function test_redeem_rejects_legacy_discount_at_limit_before_writing_money(): void
    {
        DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY)');
        DB::statement('CREATE TABLE user_card (AgencyID INTEGER, user_id INTEGER, status TEXT, deactivation_date TEXT)');
        DB::statement("INSERT INTO user_card VALUES (1,8,'active','2027-01-10')");
        $this->sale(1, 'PENDING');
        $this->sale(2, 'SUCCESS');
        $request = Request::create('/', 'POST', [
            'store_id' => 5, 'user_id' => 9, 'ref' => 'unconfirmed', 'order_amount' => 1000, 'reward_id' => 7,
        ]);
        $request->setUserResolver(fn () => $this->customer);
        try {
            app(LoyaltyController::class)->redeemReward($request);
            $this->fail('Expected a price review.');
        } catch (HttpResponseException $error) {
            $this->assertSame(409, $error->getResponse()->getStatusCode());
            $this->assertSame('SWIPE_REVIEW_REQUIRED', $error->getResponse()->getData()->code);
        }
        $this->assertSame(0, DB::table('store_swipe_checkouts')->count());
        $this->assertSame(2, DB::table('redemption')->count());
    }

    public function test_full_price_checkout_records_the_reason_without_consuming_another_swipe(): void
    {
        $this->sale(1, 'PENDING');
        $this->sale(2, 'SUCCESS');
        $this->quote('sale3', false, true);
        $quote = $this->quote('sale3', false);
        $this->sale(3);
        $this->service->record($this->store, $this->customer, 'sale3', 1000, 7, $quote, 3, false);
        $this->assertSame([
            'reason_code' => 'DAILY_LIMIT_REACHED', 'reward_applied' => false, 'offer_discount' => '0.00',
        ], $this->service->result($this->customer, 5, 'sale3', 3));
        $this->assertSame(2, $this->state()['daily_used']);
    }

    private function gatewayInput(string $ref): array
    {
        return ['ref' => $ref, 'store_id' => 5, 'order_amount' => 1000, 'reward_id' => 7,
            'ur' => 0, 'membershipId' => null, 'mep' => 0, 'rdm' => 1];
    }

    public function test_disabled_limits_allow_legacy_checkout_even_after_exhaustion(): void
    {
        $this->sale(1, 'PENDING');
        $this->sale(2, 'SUCCESS');
        $this->assertFalse($this->service->eligibility($this->store, $this->customer)['reward_eligible']);
        config(['swipes.enforce_limits' => false]);
        $quote = $this->service->checkout($this->store, $this->customer, $this->gatewayInput('legacy'));
        $this->assertFalse($quote['state']['swipe_limit_enabled']);
        $this->assertTrue($quote['state']['reward_eligible']);
        $this->assertSame('100.00', $quote['discount']);
        $this->assertNull($quote['expires']);
    }

    public function test_existing_mobile_payload_without_preflight(): void
    {
        $input = $this->gatewayInput('mobile');
        $this->assertSame('100.00', $this->service->checkout($this->store, $this->customer, $input)['discount']);
        $this->store->swipelimit = 0;
        $this->assertSame('100.00', $this->service->checkout($this->store, $this->customer, $input)['discount']);
    }

    public function test_exhausted_gateway_bill_uses_confirmed_reference_without_extra_fields(): void
    {
        $this->sale(1, 'PENDING');
        $this->sale(2, 'SUCCESS');
        $this->quote('bill', false, true);
        $input = $this->gatewayInput('bill');
        $quote = $this->service->checkout($this->store, $this->customer, $input);
        $this->assertSame('0.00', $quote['discount']);
        $this->assertFalse($quote['state']['reward_eligible']);
        $this->service->record($this->store, $this->customer, 'bill', 1000, 7, $quote, 3, false);
        $this->expectException(HttpResponseException::class);
        $this->service->checkout($this->store, $this->customer, $input);
    }

    public function test_reference_cannot_be_used_by_another_customer(): void
    {
        $this->quote('bill', true, true);
        $other = (clone $this->customer)->forceFill(['id' => 9]);
        $this->expectException(HttpResponseException::class);
        $this->service->checkout($this->store, $other, $this->gatewayInput('bill'));
    }

    public function test_late_callback_cannot_debit_a_higher_amount(): void
    {
        $this->quote('delayed', true, true);
        Carbon::setTestNow(now()->addMinutes(16));
        $this->sale(1, 'PENDING');
        $this->sale(2, 'SUCCESS');
        $this->expectException(HttpResponseException::class);
        $this->service->checkout($this->store, $this->customer, $this->gatewayInput('delayed'));
    }

    public function test_admin_preview_switch_separates_fifteen_historical_swipes(): void
    {
        DB::table('stores')->where('id', 5)->update(['monthlyswipe' => 1, 'swipeinyear' => 2]);
        Carbon::setTestNow('2026-03-01 12:00:00');
        for ($i = 1; $i <= 15; $i++) {
            $this->sale($i, 'SUCCESS', 10);
        }
        Carbon::setTestNow('2026-12-21 13:00:00');
        foreach ([8, 9] as $id) {
            $actor = (clone $this->customer)->forceFill(['id' => $id]);
            $request = Request::create('/', 'POST', ['store_id' => 5]);
            $request->setUserResolver(fn () => $actor);
            $state = app(LoyaltyController::class)->swipeEligibility($request, $this->service)->getData(true)['data'];
            $this->assertSame(0, $state['daily_used']);
            $this->assertSame($id === 8 ? 15 : 0, $state['yearly_used']);
            $this->assertSame($id === 8 ? '2026-03-01' : null, $state['last_offer_date']);
            $storeView = $this->service->storeView($state);
            $this->assertArrayNotHasKey('last_offer_date', $storeView);
            $this->assertStringNotContainsString('March', (string) $storeView['message']);
            $this->assertSame($id === 8 ? 0 : 2, $state['yearly_remaining']);
            $this->assertSame($id === 9, $state['reward_eligible']);
        }
    }

    public function test_mismatched_preview_does_not_return_usage_or_create_a_hold(): void
    {
        foreach ([false, true] as $reserve) {
            $request = Request::create('/', 'POST', ['store_id' => 5, 'expected_customer_id' => 9, 'reserve' => $reserve]);
            $request->setUserResolver(fn () => $this->customer);
            $response = app(LoyaltyController::class)->swipeEligibility($request, $this->service);
            $this->assertSame(409, $response->getStatusCode());
            $this->assertSame('CUSTOMER_SESSION_MISMATCH', $response->getData()->code);
            $this->assertArrayNotHasKey('data', $response->getData(true));
        }
        $this->assertSame(0, DB::table('store_swipe_checkouts')->count());
    }
}
