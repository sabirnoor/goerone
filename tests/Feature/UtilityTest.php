<?php

namespace Tests\Feature;

use App\Http\Controllers\WebhookController;
use App\Models\User;
use App\Services\NotifyMasterBellIcon;
use App\Services\Utility\UtilityCashback;
use App\Services\Utility\UtilityEnvironment;
use App\Services\Utility\UtilityFunding;
use App\Services\Utility\UtilityOrders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class UtilityTest extends TestCase
{
    public function test_regular_plans_survive_empty_or_unavailable_special_offers(): void
    {
        config(['utility.enabled' => true, 'utility.environment' => 'UAT', 'utility.token' => 'fake']);
        Http::preventStrayRequests();
        $sequence = Http::fakeSequence();
        foreach ([200, 503] as $status) {
            $sequence->push(['status' => 'success', 'details' => ['provider_name' => 'Test', 'provider_id' => 1,
                'state_id' => 2, 'state_name' => 'Test']])
                ->push(['status' => 'success', 'internet' => [['rs' => '25']]])
                ->push(['status' => 'success', 'plans' => []], $status);
            $quote = app(UtilityOrders::class)->provider->plans('9000000000');
            $this->assertSame([2500], array_column($quote['plans'], 'amount'));
            $this->assertSame($status === 200, $quote['offers_available']);
        }
    }

    public function test_balance_is_private_to_allowed_agency_admins(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'utility.enabled' => true, 'utility.environment' => 'UAT',
            'utility.token' => 'fake', 'utility.balance_agency_ids' => '']);
        DB::purge('sqlite');
        DB::statement('create table incorporation_details (UserSysId integer, IsProd integer)');
        DB::table('incorporation_details')->insert([['UserSysId' => 42, 'IsProd' => 0], ['UserSysId' => 97, 'IsProd' => 0]]);
        Http::preventStrayRequests();
        Http::fakeSequence()->push(['status' => 'success', 'balance' => ['normal_balance' => '45,904.7']])
            ->push(['status' => 'success', 'balance' => ['normal_balance' => '0']])
            ->push(['status' => 'success', 'balance' => ['normal_balance' => '4,5']])
            ->push(['status' => 'failure', 'balance' => ['normal_balance' => '0']]);
        $url = '/api/loyalty/utility-benefits/balance';
        $this->getJson($url)->assertUnauthorized();
        $owner = (new User)->forceFill(['id' => 42, 'UserType' => 1]);
        $this->actingAs($owner, 'sanctum')->getJson($url)->assertForbidden();
        config(['utility.balance_agency_ids' => '42, 97']);
        foreach ([[4, 1], [420, 1], [42, 0], [97, 2]] as [$id, $type]) {
            $this->actingAs((new User)->forceFill(['id' => $id, 'UserType' => $type]), 'sanctum')
                ->getJson($url.'?AgencyID=42')->assertForbidden();
        }
        $this->actingAs($owner, 'sanctum');
        DB::table('incorporation_details')->update(['IsProd' => 1]);
        $this->getJson($url)->assertStatus(503);
        Http::assertNothingSent();
        DB::table('incorporation_details')->update(['IsProd' => 0]);
        $this->getJson($url)->assertOk()->assertJsonPath('balance_paise', 4590470)
            ->assertJsonStructure(['checked_at'])->assertJsonCount(2);
        Http::assertSent(fn ($r) => $r->method() === 'GET' && $r->url() === 'https://auth.scrizapay.in/api/telecom/v1/check-balance?api_token=fake');
        $this->actingAs((new User)->forceFill(['id' => 97, 'UserType' => 1]), 'sanctum');
        $this->getJson($url)->assertOk()->assertJsonPath('balance_paise', 0);
        $this->getJson($url)->assertStatus(503);
        $this->getJson($url)->assertStatus(503);
    }

    public function test_group_upgrade_keeps_latest_rule_and_does_not_reactivate_disabled_ones(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        (require database_path('migrations/2026_12_29_000004_create_utility_cashback_tables.php'))->up();
        $base = ['AgencyID' => 4, 'service' => 'mobile_prepaid', 'period' => 'monthly', 'kind' => 'fixed', 'value' => 5000, 'cap' => 5000, 'threshold' => 100000, 'created_by' => 4, 'created_at' => now()];
        DB::table('membership_utility_benefits')->insert([
            ['program_id' => 1, 'enabled' => 1] + $base,
            ['program_id' => 1, 'enabled' => 0] + $base,
            ['program_id' => 2, 'enabled' => 1] + $base,
        ]);
        (require database_path('migrations/2026_12_29_000005_group_utility_benefits.php'))->up();
        $this->assertNull(UtilityCashback::active(4, 1));
        $this->assertSame(3, UtilityCashback::active(4, 2)['id']);
        $this->assertSame(2, DB::table('utility_benefits')->count());
        $this->assertSame(3, DB::table('membership_utility_benefits')->count());
    }

    public function test_transaction_eligibility_uses_only_qualifying_successes_and_clips_the_last_award(): void
    {
        $offer = ['period' => 'transaction', 'kind' => 'fixed', 'value' => 1000, 'threshold' => 2000, 'cap' => 1000,
            'occurrences' => 3, 'claimed' => false, 'spent' => 0];
        $cases = [
            'every' => [1, 2, 3, 4, 5, 6],
            'first' => [1, 2, 3],
            'nth' => [3],
            'every_nth' => [3, 6],
        ];
        foreach ($cases as $eligibility => $positions) {
            for ($i = 1; $i <= 6; $i++) {
                $rule = $offer + ['eligibility' => $eligibility, 'transaction_count' => $i - 1];
                $this->assertSame(0, UtilityCashback::estimate($rule, 1999));
                $this->assertSame(in_array($i, $positions, true) ? 1000 : 0, UtilityCashback::estimate($rule, 2000));
            }
        }
        $this->assertSame(350, UtilityCashback::estimate($offer + ['remaining_limit' => 350], 2000));
        $this->assertSame(0, UtilityCashback::estimate($offer + ['remaining_limit' => 0], 2000));
    }

    public function test_estimates_apply_spending_targets_caps_and_rounding(): void
    {
        $rule = ['kind' => 'percent', 'value' => 250, 'threshold' => 10000, 'cap' => 1000,
            'spent' => 0, 'claimed' => false, 'period' => 'transaction'];
        $this->assertSame(0, UtilityCashback::estimate(null, 50000));
        $this->assertSame(0, UtilityCashback::estimate($rule, 9999));
        $this->assertSame(251, UtilityCashback::estimate($rule, 10020));
        $this->assertSame(1000, UtilityCashback::estimate($rule, 100000));
        $rule['period'] = 'yearly';
        $rule['spent'] = 7000;
        $this->assertSame(0, UtilityCashback::estimate($rule, 2999));
        $this->assertSame(250, UtilityCashback::estimate($rule, 5000));
        $rule['claimed'] = true;
        $this->assertSame(0, UtilityCashback::estimate($rule, 5000));
    }

    public function test_upgrade_preserves_cashback_and_removes_deployment_column(): void
    {
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::statement('create table utility_transactions (environment text, test_cashback_paise integer, status text, updated_at text)');
        DB::statement('create index utility_pending on utility_transactions (environment, status, updated_at)');
        DB::table('utility_transactions')->insert(['environment' => 'UAT', 'test_cashback_paise' => 729]);
        $upgrade = require database_path('migrations/2026_12_29_000003_normalize_utility_transactions.php');
        $upgrade->up();
        $upgrade->up();
        $this->assertSame(729, DB::table('utility_transactions')->value('cashback_paise'));
        $this->assertFalse(DB::getSchemaBuilder()->hasColumn('utility_transactions', 'environment'));
        $this->assertTrue(DB::getSchemaBuilder()->hasIndex('utility_transactions', ['status', 'updated_at']));
    }

    #[TestWith(['UAT', 0])]
    #[TestWith(['LIVE', 1])]
    public function test_member_order_is_bound_to_owner_and_verified_once(string $mode, int $prod): void
    {
        config(['broadcasting.default' => 'null', 'logging.channels.recharge.path' => storage_path('framework/testing/recharge.log')]);
        Http::preventStrayRequests();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array', 'utility.enabled' => true, 'utility.environment' => $mode, 'utility.token' => 'fake']);
        $this->app['env'] = $prod ? 'testing' : 'production';
        $this->assertFalse(UtilityEnvironment::enabled());
        $this->app['env'] = $prod ? 'production' : 'testing';
        DB::purge('sqlite');
        DB::statement('create table users (id integer, AgencyID integer, UserType integer default 0)');
        DB::statement('create table incorporation_details (UserSysId integer, IsProd integer)');
        DB::table('incorporation_details')->insert(['UserSysId' => 4, 'IsProd' => 1 - $prod]);
        $this->assertFalse(UtilityEnvironment::allows(4));
        DB::table('incorporation_details')->update(['IsProd' => $prod]);
        $this->assertTrue(UtilityEnvironment::allows(4));
        DB::table('incorporation_details')->insert(['UserSysId' => 5, 'IsProd' => 1 - $prod]);
        $this->assertSame([4], UtilityEnvironment::matchingAgencies()->pluck('UserSysId')->all());
        DB::statement('create table mst_payments_setting (AgencyID integer, isdefault integer, ActivePG integer, KeyID text, KeySecret text)');
        DB::table('mst_payments_setting')->insert(['AgencyID' => 4, 'isdefault' => 1, 'ActivePG' => 2, 'KeyID' => 'test', 'KeySecret' => 'test']);
        DB::statement('create table payment_transactions (id integer primary key, agency_id, customer_id, txnid, easepayid, amount, status, productinfo, payment_source, udf1, udf2, udf3, udf6, udf10, firstname, email, phone, addedon, created_at, updated_at)');
        DB::statement('create table user_card (AgencyID integer,user_id integer,card_id integer,status text,activation_date text,deactivation_date text)');
        DB::statement('create table loyalty_card (AgencyID integer,card_id integer,program_id integer)');
        DB::table('users')->insert(['id' => 7, 'AgencyID' => 4]);
        DB::table('loyalty_card')->insert(['AgencyID' => 4, 'card_id' => 1, 'program_id' => 3]);
        DB::table('user_card')->insert(['AgencyID' => 4, 'user_id' => 7, 'card_id' => 1, 'status' => 'active', 'activation_date' => today()->subDay(), 'deactivation_date' => today()->addDay()]);
        (require database_path('migrations/2026_12_29_000001_create_utility_transactions.php'))->up();
        (require database_path('migrations/2026_12_29_000002_link_utility_online_payments.php'))->up();
        (require database_path('migrations/2026_12_30_000001_utility_funding.php'))->up();
        (require database_path('migrations/2026_12_29_000004_create_utility_cashback_tables.php'))->up();
        (require database_path('migrations/2026_12_30_000002_utility_wallet_entries.php'))->up();
        DB::statement('alter table users add column WalletBalance decimal(12,2)');
        DB::statement('create table wallet (id integer primary key, AgencyID integer, UserSysId, customer_id integer, PType, amount, BalanceAmount decimal(12,2), RefrenceNo, PaymentMode, Remark, PlanType, approved, PaymentDate, is_profit integer default 0, credit_refund integer default 0, IsCreditPayment integer default 0, created_at, updated_at)');
        DB::statement('create table reward_wallet (id integer primary key, AgencyID, UserSysId, customer_id, payer_id, payee_id, ReferenceNo, type, points decimal(18,2), balance_points decimal(18,2), description, status, RewardMode, PlanType, created_at, updated_at)');
        (require database_path('migrations/2026_12_29_000005_group_utility_benefits.php'))->up();
        DB::statement('create table loyalty_program (program_id integer primary key, program_name text)');
        DB::statement('create table notification_master (id integer primary key, AgencyID, recipient_type, recipient_id, type, title, message, data, action_url, dedupe_key, read_at, created_at, updated_at, unique(recipient_type,recipient_id,dedupe_key))');
        DB::table('loyalty_program')->insert([['program_id' => 3, 'program_name' => 'Gold'], ['program_id' => 8, 'program_name' => 'Silver']]);
        DB::table('users')->insert(['id' => 4, 'AgencyID' => 4, 'UserType' => 1]);
        $this->app['env'] = 'testing';
        $admin = (new User)->forceFill(['id' => 4, 'UserType' => 1]);
        $url = '/api/loyalty/utility-benefits';
        $input = ['enabled' => true, 'name' => 'Gold and Silver', 'programs' => [3, 8], 'services' => ['mobile_prepaid', 'dth'], 'starts_on' => today()->toDateString(), 'period' => 'monthly', 'kind' => 'fixed', 'value' => '0.50', 'threshold' => '10', 'cap' => '1'];
        $this->actingAs($admin, 'sanctum');
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'items');
        $this->postJson($url, ['kind' => 'percent', 'value' => '101'] + $input)->assertStatus(422);
        $this->postJson($url, $input)->assertOk()->assertJsonPath('id', 1);
        $this->assertSame(4, DB::table('membership_utility_benefits')->count());
        $this->getJson($url.'?program=8&service=dth&status=active')->assertOk()->assertJsonPath('items.0.value', 50);
        $this->postJson($url, $input)->assertStatus(422);
        $this->actingAs((new User)->forceFill(['id' => 5, 'UserType' => 1]), 'sanctum');
        $this->getJson($url)->assertOk()->assertJsonCount(0, 'items');
        $this->app['env'] = $prod ? 'production' : 'testing';
        $user = (new User)->forceFill(['id' => 7, 'AgencyID' => 4, 'UserType' => 0, 'email' => 'member@example.org', 'mobile' => '9000000000']);
        $service = app(UtilityOrders::class);
        $ref = 'UT'.str_repeat('A', 20);
        $t = ['client_id' => $ref, 'amount' => '10.00', 'id' => 123, 'number' => '9000000000', 'provider' => 'Test', 'status' => 'Success'];
        Http::preventStrayRequests();
        $sequence = Http::fakeSequence()->push(['status' => 'success', 'details' => ['provider_name' => 'Test', 'provider_id' => 1, 'state_id' => 2, 'state_name' => 'Test']])
            ->push(['status' => 'success', 'combo' => [['rs' => '10'], ['rs' => '-1']]])
            ->push(['status' => 'success', 'plans' => [['rs' => '49', 'desc' => 'Extra data'], ['amount' => '1.50']]])
            ->pushResponse(fn ($r) => Http::response(['order_id' => $r['order_id'], 'payment_session_id' => 'session']));
        $data = $service->provider->plans($t['number']);
        $data['cashback'] = UtilityCashback::active(4, 3);
        Http::assertSent(fn ($r) => $r->url() === 'https://auth.scrizapay.in/api/plan/v1/r-offer'
            && $r->method() === 'POST' && $r->hasHeader('Authorization', 'Bearer fake')
            && $r->hasHeader('Content-Type', 'application/json')
            && $r->data() === ['provider_id' => 1, 'mobile_number' => $t['number']]);
        $this->assertSame([1000, 4900], array_column($data['plans'], 'amount'));
        $this->assertSame('Special Offers', $data['plans'][1]['category']);
        cache()->put(UtilityEnvironment::quoteKey($ref), $data + ['subscriber' => encrypt($t['number'], false), 'owner' => [4, 7, 3]]);
        foreach ([['AgencyID' => 5], ['status' => 'inactive'], ['deactivation_date' => today()->subDay()]] as $change) {
            DB::table('user_card')->update($change);
            try {
                $service->submit($user, $ref, 0);
                $this->fail('Ineligible membership accepted');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
            DB::table('user_card')->update(['AgencyID' => 4, 'status' => 'active', 'deactivation_date' => today()->addDay()]);
        }
        $checkout = $service->submit($user, $ref, 0);
        $this->assertSame('session', $checkout['session']);
        $this->assertSame($prod ? 'production' : 'sandbox', $checkout['mode']);
        try {
            $service->submit($user, $ref, 0);
            $this->fail('Duplicate checkout');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        Http::assertSentCount(4);
        $waiting = $service->scope($user)->first();
        $hook = '/api/utility/scrizapay/callback';
        $this->getJson($hook.'?client_id=bad')->assertStatus(422);
        $params = ['client_id' => $ref, 'payid' => '123', 'status' => 'success', 'operator_ref' => 'ABC',
            'number' => $t['number'], 'provider_id' => '1', 'wallet_type' => '1'];
        $callbackUrl = fn (array $changes = []) => $hook.'?'.http_build_query($changes + $params);
        $this->postJson($hook, $params)->assertStatus(405);
        foreach (array_keys($params) as $key) {
            $this->getJson($callbackUrl([$key => null]))->assertStatus(422);
        }
        foreach (['wallet_type' => '2', 'status' => 'pending', 'operator_ref' => ['bad'], 'payid' => '-1',
            'number' => '123', 'provider_id' => '0', 'client_id' => 'bad'] as $key => $value) {
            $this->getJson($callbackUrl([$key => $value]))->assertStatus(422);
        }
        $this->getJson($callbackUrl())->assertOk();
        Http::assertSentCount(4);
        $callback = Request::create('/api/webhook/secureservereasebuzz', 'POST', [
            'txnid' => $waiting->gateway_txnid, 'status' => 'success', 'productinfo' => 'Mobile Recharge',
        ]);
        $ack = app(WebhookController::class)->secureservereasebuzz($callback);
        $this->assertSame('accepted', $ack->getData()->status);
        $this->assertSame(0, DB::table('payment_transactions')->count());
        $payment = ['order_id' => $waiting->gateway_txnid, 'payment_status' => 'SUCCESS', 'payment_currency' => 'INR', 'cf_payment_id' => '999', 'payment_amount' => '10.00'];
        $sequence->push([['payment_amount' => '11.00'] + $payment])->push([$payment])
            ->push(['status' => 'pending', 'payid' => '123'])
            ->push(['status' => 'success', 'transaction' => ['amount' => '12'] + $t])
            ->push(['status' => 'success', 'transaction' => $t])
            ->push(['status' => 'success', 'transaction' => ['status' => 'Failure'] + $t])
            ->push([$payment]);
        $service->verifyPayment($waiting);
        $this->assertSame(0, DB::table('payment_transactions')->count());
        $service->verifyPayment($waiting);
        $order = $service->scope($user)->first();
        $this->assertSame('Mobile Recharge', DB::table('payment_transactions')->value('productinfo'));
        $this->assertNull(DB::table('payment_transactions')->value('udf10'));
        $this->assertSame(0, $service->scope((new User)->forceFill(['id' => 8, 'AgencyID' => 4]))->count());
        foreach (['payid' => '124', 'provider_id' => '2', 'number' => '9000000001'] as $key => $value) {
            $this->getJson($callbackUrl([$key => $value]))->assertOk();
        }
        Http::assertSentCount(7);
        $this->getJson($callbackUrl())->assertExactJson(['status' => 'accepted']);
        $this->getJson($callbackUrl())->assertOk();
        Http::assertSentCount(8);
        $this->assertSame('pending', $service->scope($user)->first()->status);
        $this->assertSame(0, DB::table('notification_master')->count());
        $this->travel(31)->seconds();
        $this->getJson($callbackUrl(['status' => 'failure', 'operator_ref' => '']))->assertOk();
        $this->travelBack();
        $this->getJson($callbackUrl())->assertOk();
        $notice = DB::table('notification_master')->sole();
        $this->assertSame('mobile_recharge_success', $notice->type);
        $this->assertSame('Recharge successful', $notice->title);
        $this->assertStringContainsString('₹10.00', $notice->message);
        $this->assertSame('/web/prepaid', $notice->action_url);
        $this->assertStringContainsString($ref, $notice->message);
        $this->assertStringNotContainsString($t['number'], $notice->data);
        $bell = app(NotifyMasterBellIcon::class);
        $this->assertSame(1, $bell->unreadCount($user));
        $this->assertSame(0, $bell->unreadCount((new User)->forceFill(['id' => 7, 'AgencyID' => 5, 'UserType' => 0])));
        $this->assertSame(0, $bell->markRead((new User)->forceFill(['id' => 8, 'AgencyID' => 4, 'UserType' => 0]), $notice->id));
        $service->reconcile($service->scope($user)->first());
        $this->assertSame(1, DB::table('notification_master')->count());
        $this->assertSame(50, $service->scope($user)->first()->cashback_paise);
        $this->assertSame(1, DB::table('reward_wallet')->count());
        $this->assertSame('0.5', (string) DB::table('reward_wallet')->value('points'));
        $this->assertTrue(UtilityCashback::preview(4, 7, 3, $data['cashback'])['claimed']);
        $this->assertSame(0, UtilityCashback::estimate(UtilityCashback::preview(4, 7, 3, $data['cashback']), 5000));
        $this->assertSame(0, UtilityCashback::preview(5, 7, 3, $data['cashback'])['spent']);
        $copy = clone $order;
        $copy->id = 999;
        $copy->client_id = 'UT'.str_repeat('Z', 20);
        $this->assertSame(0, DB::transaction(fn () => UtilityCashback::settle($copy)));
        $this->assertSame(1, DB::table('reward_wallet')->count());
        $this->assertSame(2000, UtilityCashback::preview(4, 7, 3, $data['cashback'])['spent']);
        $this->assertSame('failed', $service->provider->verify($order, $t['number'])['status']);
        $service->verifyPayment($waiting);
        $this->assertSame(1, DB::table('payment_transactions')->count());
        Http::assertSentCount(11);
        $this->assertSame(['CR', 'DR'], DB::table('wallet')->orderBy('id')->pluck('PType')->all());
        $this->assertEquals([10, 0], DB::table('wallet')->orderBy('id')->pluck('BalanceAmount')->all());

        DB::table('mst_payments_setting')->update(['ActivePG' => 4]);
        $second = 'UT'.str_repeat('B', 20);
        cache()->put(UtilityEnvironment::quoteKey($second), cache()->get(UtilityEnvironment::quoteKey($ref)));
        $sequence->push(['status' => 1, 'data' => 'ease-session']);
        $ease = $service->submit($user, $second, 0);
        $this->assertSame('ease-session', $ease['session']);
        $this->assertSame($prod ? 'prod' : 'test', $ease['mode']);
        $waiting = $service->scope($user)->where('client_id', $second)->first();
        DB::table('user_card')->update(['status' => 'inactive']);
        $sequence->push(['status' => 1, 'msg' => [[
            'txnid' => $waiting->gateway_txnid, 'productinfo' => 'Mobile Recharge',
            'udf1' => $second, 'udf6' => 'INR', 'status' => 'success', 'amount' => '10.00', 'easepayid' => 'test999',
        ]]]);
        $service->verifyPayment($waiting);
        $this->assertSame('review', $service->scope($user)->where('client_id', $second)->value('status'));
        $this->assertEquals(10, DB::table('users')->where('id', 7)->value('WalletBalance'));
        $this->assertSame(2, DB::table('payment_transactions')->count());
        Http::assertSentCount(13);
        $cashfree = $prod ? 'https://api.cashfree.com/pg/orders' : 'https://sandbox.cashfree.com/pg/orders';
        Http::assertSent(fn ($r) => $r->url() === $cashfree);
        Http::assertSent(fn ($r) => str_starts_with($r->url(), $cashfree.'/') && str_ends_with($r->url(), '/payments'));
        Http::assertSent(fn ($r) => $r->url() === ($prod ? 'https://pay.easebuzz.in' : 'https://testpay.easebuzz.in').'/payment/initiateLink');
        Http::assertSent(fn ($r) => $r->url() === ($prod ? 'https://dashboard.easebuzz.in' : 'https://testdashboard.easebuzz.in').'/transaction/v2/retrieve');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'environment='.$mode));
        config(['utility.enabled' => false, 'utility.token' => null]);
        $this->app['env'] = 'testing';
        $this->actingAs($user, 'sanctum');
        $this->postJson($url, $input)->assertForbidden();
        $this->actingAs($admin, 'sanctum');
        $this->patchJson($url.'/1/status', ['enabled' => false])->assertOk();
        $this->putJson($url.'/1', $input)->assertStatus(409);
        $this->assertNull(UtilityCashback::active(4, 3));
        $txn = ['period' => 'transaction', 'eligibility' => 'every_nth', 'occurrences' => 2, 'period_limit' => '0.75', 'reset_period' => 'monthly'] + $input;
        $this->postJson($url, ['occurrences' => 0] + $txn)->assertUnprocessable();
        $this->postJson($url, ['services' => ['invalid']] + $txn)->assertUnprocessable();
        $this->postJson($url, ['ends_on' => today()->subDay()->toDateString()] + $txn)->assertUnprocessable();
        $benefit = $this->postJson($url, $txn)->assertOk()->json('id');
        $this->patchJson($url.'/2/status', ['enabled' => true])->assertUnprocessable();
        $this->assertCount(4, DB::table('membership_utility_benefits')->where('reserved', 1)->get());
        $rule = UtilityCashback::active(4, 3);
        $charge = clone $order;
        $charge->benefit = json_encode($rule);
        foreach ([999, 1000, 1000, 1000, 1000, 1000, 1000] as $i => $amount) {
            $charge->id = 300 + $i;
            $charge->client_id = 'UTTEST'.$i;
            $charge->amount_paise = $amount;
            $this->assertSame([0, 0, 50, 0, 25, 0, 0][$i], DB::transaction(fn () => UtilityCashback::settle($charge)));
        }
        $this->assertSame(0, UtilityCashback::preview(4, 7, 3, UtilityCashback::active(4, 3, 'dth'))['transaction_count']);
        $this->assertSame(0, UtilityCashback::preview(4, 7, 8, UtilityCashback::active(4, 8))['transaction_count']);
        $this->putJson($url.'/'.$benefit, ['name' => 'Renamed'] + $txn)->assertOk();
        $progress = UtilityCashback::preview(4, 7, 3, UtilityCashback::active(4, 3));
        $this->assertSame(6, $progress['transaction_count']);
        $this->assertSame(0, $progress['remaining_limit']);
        $this->travelTo(now()->addMonthNoOverflow());
        $this->assertSame(0, UtilityCashback::preview(4, 7, 3, UtilityCashback::active(4, 3))['transaction_count']);
        $this->travelBack();
        $scheduled = ['services' => ['gas'], 'programs' => [3], 'starts_on' => today()->addDay()->toDateString(),
            'ends_on' => today()->addDays(2)->toDateString()] + $txn;
        $this->postJson($url, $scheduled)->assertOk();
        $this->assertNull(UtilityCashback::active(4, 3, 'gas'));
        $this->travelTo(now()->addDays(2));
        $this->assertNotNull(UtilityCashback::active(4, 3, 'gas'));
        $this->travelTo(now()->addDay());
        $this->assertNull(UtilityCashback::active(4, 3, 'gas'));
        $this->postJson($url, ['services' => ['gas'], 'programs' => [3]] + $txn)->assertOk();
        $this->travelBack();
        DB::table('user_card')->update(['status' => 'active']);
        $currentId = DB::table('utility_benefits')->where('name', 'Renamed')->value('id');
        $this->putJson($url.'/'.$currentId, ['reset_period' => 'membership'] + $txn)->assertOk();
        $this->assertSame(6, UtilityCashback::preview(4, 7, 3, UtilityCashback::forMember($user, 3))['transaction_count']);
        $this->travelTo(now()->addDays(2));
        DB::table('user_card')->update(['activation_date' => today(), 'deactivation_date' => today()->addDays(10)]);
        $this->assertSame(0, UtilityCashback::preview(4, 7, 3, UtilityCashback::forMember($user, 3))['transaction_count']);
        $this->travelBack();
        $this->actingAs($user, 'sanctum');
        $this->getJson('/api/utility/history')->assertOk()->assertJsonCount(2, 'orders');
        $this->postJson('/api/utility/confirm')->assertStatus(503);
        $this->actingAs((new User)->forceFill(['id' => 8, 'AgencyID' => 4, 'UserType' => 0]), 'sanctum');
        $this->getJson('/api/utility/history')->assertOk()->assertJsonCount(0, 'orders');
        Http::assertSentCount(13);

        $this->actingAs($user, 'sanctum');
        $this->app['env'] = $prod ? 'production' : 'testing';
        DB::table('users')->insert(['id' => 4, 'AgencyID' => 4, 'UserType' => 1]);
        config(['utility.enabled' => true, 'utility.token' => 'fake']);
        DB::table('user_card')->update(['activation_date' => today()->subDay()]);
        DB::statement('alter table loyalty_program add column max_coin_usage_percent integer default 50');
        DB::table('wallet')->insert(['AgencyID' => 4, 'customer_id' => 7, 'BalanceAmount' => 30]);
        DB::table('reward_wallet')->insert(['AgencyID' => 4, 'customer_id' => 7, 'payee_id' => 7, 'type' => 'CR', 'status' => 'SUCCESS', 'points' => 30]);
        cache()->store('array')->flush();
        $quote = ['owner' => [4, 7, 3], 'cashback' => UtilityCashback::forMember($user, 3), 'operator' => 'Test',
            'provider_id' => 1, 'subscriber' => encrypt($t['number'], false), 'plans' => [['amount' => 1000]]];
        $confirm = '/api/utility/confirm';
        $request = ['reference' => 'UT'.str_repeat('C', 20), 'index' => 0];
        cache()->put(UtilityEnvironment::quoteKey($request['reference']), $quote);
        $this->postJson($confirm, $request + ['reward_paise' => 501])->assertStatus(409);
        $this->postJson($confirm, $request + ['wallet_paise' => 1001])->assertUnprocessable();
        $this->postJson($confirm, $request + ['wallet_paise' => -1])->assertUnprocessable();
        $sequence->push(['status' => 'pending', 'payid' => 123]);
        $this->postJson($confirm, $request + ['wallet_paise' => 500, 'reward_paise' => 500])->assertOk()->assertJsonPath('gateway', null);
        $this->postJson($confirm, $request + ['wallet_paise' => 1000])->assertStatus(409);
        $this->assertEquals(25, DB::table('users')->where('id', 7)->value('WalletBalance'));
        $this->assertSame(2, DB::table('payment_transactions')->count());
        $sequence->push(['status' => 'success', 'transaction' => ['client_id' => $request['reference']] + $t]);
        $this->getJson($callbackUrl(['client_id' => $request['reference']]))->assertOk();
        $this->assertSame('success', $service->scope($user)->latest('id')->value('status'));

        DB::table('mst_payments_setting')->update(['ActivePG' => 2]);
        foreach (['D', 'E'] as $letter) {
            $ref = 'UT'.str_repeat($letter, 20);
            cache()->put(UtilityEnvironment::quoteKey($ref), $quote);
            $sequence->pushResponse(fn ($r) => Http::response(['order_id' => $r['order_id'], 'payment_session_id' => 'session']));
            $service->submit($user, $ref, 0, 225, 250);
            $pending = $service->scope($user)->where('client_id', $ref)->first();
            $before = DB::table('wallet')->count();
            if ($letter === 'E') {
                DB::table('wallet')->insert(['AgencyID' => 4, 'customer_id' => 7, 'BalanceAmount' => 0]);
            }
            $sequence->push([['order_id' => $pending->gateway_txnid, 'payment_amount' => '5.25', 'cf_payment_id' => 'paid'.$letter] + $payment]);
            if ($letter === 'D') {
                $sequence->push(['status' => 'success', 'payid' => 123, 'amount' => '11.00']);
            }
            $service->verifyPayment($pending);
            $this->assertSame($letter === 'D' ? 'pending' : 'review', $service->scope($user)->where('id', $pending->id)->value('status'));
            $this->assertSame('5.25', DB::table('payment_transactions')->latest('id')->value('amount'));
            $this->assertSame($before + 2, DB::table('wallet')->count());
            if ($letter === 'E') {
                $this->postJson('/api/utility/verify', ['reference' => $ref])->assertOk()
                    ->assertJsonPath('unused_topup_paise', 525)->assertJsonPath('wallet_refund_paise', 0);
            }
            if ($letter === 'D') {
                $this->assertNull($service->scope($user)->where('id', $pending->id)->value('payid'));
                $sequence->push(['status' => 'success', 'transaction' => ['client_id' => $ref] + $t]);
                $this->getJson($callbackUrl(['client_id' => $ref, 'payid' => '999']))->assertOk();
                $this->assertSame('pending', $service->scope($user)->where('id', $pending->id)->value('status'));
                $sequence->push(['status' => 'success', 'transaction' => ['client_id' => $ref] + $t]);
                $this->postJson('/api/utility/verify', ['reference' => $ref])->assertOk()->assertJsonPath('status', 'success');
            }
        }
        Http::assertSent(fn ($r) => $r->url() === $cashfree && $r['order_amount'] === 5.25);
        $this->assertSame(2, DB::table('reward_wallet')->where('type', 'DR')->count());
        DB::table('loyalty_program')->update(['max_coin_usage_percent' => 100]);
        DB::table('wallet')->insert(['AgencyID' => 4, 'customer_id' => 7, 'BalanceAmount' => 10]);
        foreach (['F' => [1000, 0], 'G' => [0, 1000]] as $letter => [$wallet, $coins]) {
            $ref = 'UT'.str_repeat($letter, 20);
            cache()->put(UtilityEnvironment::quoteKey($ref), $quote);
            $final = $letter === 'F' ? 'success' : 'failure';
            $calls = Http::recorded()->count();
            $sequence->push(['status' => $final, 'payid' => 123, 'operator_ref' => 'TESTREF']);
            $notices = DB::table('notification_master')->count();
            $result = $service->submit($user, $ref, 0, $wallet, $coins);
            $this->assertNull($result['gateway']);
            $this->assertSame($letter === 'F' ? 'success' : 'failed', $result['status']);
            $this->postJson('/api/utility/verify', ['reference' => $ref])->assertOk()->assertJsonPath('operator_ref', 'TESTREF');
            $this->getJson($callbackUrl(['client_id' => $ref]))->assertOk();
            Http::assertSentCount($calls + 1);
            $this->assertSame($notices + ($letter === 'F' ? 1 : 0), DB::table('notification_master')->count());
        }
        $this->assertEquals(0, DB::table('users')->where('id', 7)->value('WalletBalance'));
        $this->assertSame(3, DB::table('reward_wallet')->where('type', 'DR')->where('customer_id', 7)->count());
        $this->assertSame(4, DB::table('payment_transactions')->count());
        $this->assertSame(0, UtilityFunding::coins(4, 8));
        $this->assertSame(0, UtilityFunding::coins(5, 7));
        $this->assertSame(750, UtilityFunding::coins(4, 4));

        // Pending split order, verified failure and replay of the same result.
        $ref = 'UT'.str_repeat('H', 20);
        DB::table('wallet')->insert(['AgencyID' => 4, 'customer_id' => 7, 'BalanceAmount' => 3]);
        $coinsBefore = UtilityFunding::coins(4, 7);
        $notices = DB::table('notification_master')->count();
        cache()->put(UtilityEnvironment::quoteKey($ref), $quote);
        $sequence->pushResponse(fn ($r) => Http::response(['order_id' => $r['order_id'], 'payment_session_id' => 'session']));
        $service->submit($user, $ref, 0, 225, 250);
        $orderQuery = $service->scope($user)->where('client_id', $ref);
        $waiting = $orderQuery->first();
        $sequence->push([['order_id' => $waiting->gateway_txnid, 'payment_amount' => '5.25', 'cf_payment_id' => 'paidH'] + $payment])
            ->push(['status' => 'pending', 'payid' => 123]);
        $service->verifyPayment($waiting);
        $pending = $orderQuery->first();
        $this->assertNull($pending->refunded_at);
        $this->assertEquals(0.75, DB::table('users')->where('id', 7)->value('WalletBalance'));
        $this->assertSame($coinsBefore - 250, UtilityFunding::coins(4, 7));
        $failure = ['status' => 'success', 'transaction' => ['client_id' => $ref, 'status' => 'Failure'] + $t];
        $sequence->push($failure)->push($failure);
        $failedUrl = $callbackUrl(['client_id' => $ref, 'status' => 'failure', 'operator_ref' => '']);
        $this->getJson($failedUrl)->assertOk();
        $this->assertNotNull($orderQuery->first()->refunded_at);
        $this->getJson($failedUrl)->assertOk();
        $service->reconcile($pending);
        $this->assertNotNull($orderQuery->first()->refunded_at);
        $this->assertEquals(8.25, DB::table('users')->where('id', 7)->value('WalletBalance'));
        $this->assertSame($coinsBefore, UtilityFunding::coins(4, 7));
        $this->assertSame(1, DB::table('wallet')->where('RefrenceNo', 'RF'.$ref)->count());
        $this->assertSame(2, DB::table('reward_wallet')->where('ReferenceNo', 'RF'.$ref)->count());
        $this->assertSame($notices, DB::table('notification_master')->count());
        $this->getJson('/api/utility/history')->assertOk()->assertJsonPath('orders.0.wallet_refund_paise', 750)
            ->assertJsonPath('orders.0.reward_refund_paise', 250)->assertJsonMissingPath('orders.0.wallet_topup_id');

        // A gateway-only failure returns the verified payment to the wallet once.
        $ref = 'UT'.str_repeat('I', 20);
        cache()->put(UtilityEnvironment::quoteKey($ref), $quote);
        $sequence->pushResponse(fn ($r) => Http::response(['order_id' => $r['order_id'], 'payment_session_id' => 'session']));
        $service->submit($user, $ref, 0);
        $waiting = $service->scope($user)->where('client_id', $ref)->first();
        $paid = ['order_id' => $waiting->gateway_txnid, 'cf_payment_id' => 'paidI'] + $payment;
        $sequence->push([$paid])->push(['status' => 'failure', 'payid' => 987])->push([$paid]);
        $service->verifyPayment($waiting);
        $service->verifyPayment($waiting);
        $this->assertEquals(18.25, DB::table('users')->where('id', 7)->value('WalletBalance'));
        $this->assertSame(1, DB::table('wallet')->where('RefrenceNo', $waiting->gateway_txnid)->count());
        $this->assertSame(1, DB::table('wallet')->where('RefrenceNo', 'RF'.$ref)->count());
        $this->assertSame($coinsBefore, UtilityFunding::coins(4, 7));
        $this->assertSame(0, DB::table('utility_cashbacks')->where('utility_transaction_id', $waiting->id)->count());
    }

    public function test_recharge_log_filters_credentials_and_customer_data(): void
    {
        $logger = \Mockery::mock();
        $events = [];
        $logger->shouldReceive('info')->andReturnUsing(function ($name, $details) use (&$events) {
            $events[$name] = $details;
        });
        \Illuminate\Support\Facades\Log::shouldReceive('channel')->with('recharge')->andReturn($logger);
        $order = (object) ['client_id' => 'UT123', 'AgencyID' => 4, 'customer_id' => 7, 'gateway_txnid' => 'MR123',
            'gateway' => 2, 'amount_paise' => 1000, 'reward_paise' => 0, 'wallet_paise' => 0];
        $private = array_fill_keys(['api_token', 'hash', 'number', 'message', 'data', 'customer_email', 'payment_session_id'], 'PRIVATE');
        $response = new \Illuminate\Http\Client\Response(new \GuzzleHttp\Psr7\Response(200, [], json_encode(
            $private + ['transaction' => $private + ['id' => 81, 'status' => 'success']]
        )));
        \App\Services\Utility\RechargeLog::exchange($order, 'payment', $private + ['amount' => '10'], fn () => $response);
        $this->assertSame('10', $events['payment.request']['payload']['amount']);
        $this->assertSame(81, $events['payment.response']['transactions'][0]['id']);
        $this->assertSame($events['payment.request']['attempt'], $events['payment.response']['attempt']);
        $this->assertStringNotContainsString('PRIVATE', json_encode($events));
    }
}
