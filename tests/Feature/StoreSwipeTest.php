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
        config(['swipes.enforce_limits' => true]);
        config(['database.default' => 'swipe_fixture', 'database.connections.swipe_fixture' => [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]]);
        Carbon::setTestNow('2026-12-21 13:00:00');
        (require database_path('migrations/2026_12_21_000001_create_store_swipe_checkouts.php'))->up();
        DB::statement('CREATE TABLE redemption (redemption_id INTEGER PRIMARY KEY, AgencyID INTEGER, user_id INTEGER, stores_id INTEGER, status TEXT, redemption_date TEXT, discountCust NUMERIC, referneceNo TEXT)');
        DB::statement('CREATE TABLE reward_wallet_temp (redemption_id INTEGER, AgencyID INTEGER, status TEXT, points NUMERIC)');
        DB::statement('CREATE TABLE store_payments (reference TEXT, AgencyID INTEGER, customer_id INTEGER, store_id INTEGER, amount NUMERIC, status TEXT)');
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
        DB::statement("INSERT INTO store_payments VALUES ('bill',1,9,5,1000,'initiated')");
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
