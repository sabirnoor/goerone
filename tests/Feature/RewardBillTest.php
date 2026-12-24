<?php

namespace Tests\Feature;

use App\Http\Controllers\WalletController;
use App\Models\Store;
use App\Models\User;
use App\Services\NotifyMasterBellIcon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class RewardBillTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'app.url' => 'https://example.test/app/']);
        DB::purge('sqlite');
        $this->app->usePublicPath(storage_path('framework/testing/'.bin2hex(random_bytes(12))));
        $this->mock(NotifyMasterBellIcon::class)->shouldReceive('send')->andReturnNull();
        DB::unprepared("
            CREATE TABLE redemption_categories (agency_id integer, redemption_id integer, service_id integer, cashback_paise integer,
                commission_paise integer, reward_id integer, amount_paise integer, review text, reviewed_at, reviewed_by, reviewer_store);
            CREATE TABLE store_swipe_checkouts (agency_id integer, redemption_id integer, customer_id integer, store_id integer, reference, category_quote);
            CREATE TABLE users (id integer, name text, email, mobile, UserType, countrycode);
            CREATE TABLE reward_wallet (AgencyID, customer_id, payer_id, payee_id, ReferenceNo, PlanType, type, status, points);
            CREATE TABLE customer_vouchers (AgencyID, customer_id, used_ref, status, face_value, voucher_order_item_id);
            CREATE TABLE voucher_order_items (id, unit_price);
            CREATE TABLE stores (id integer, AgencyID integer, store_name, address, phone, gst_number);
            INSERT INTO stores VALUES (7,1,'Mart & Co','Main Road','123456','GST123');
            CREATE TABLE redemption (redemption_id integer, AgencyID integer, stores_id integer, user_id integer, order_amount, discountCust, status, is_cash integer, referneceNo);
            INSERT INTO redemption VALUES (3,1,7,8,'125.25','5.50','completed',1,'sale3');
            CREATE TABLE wallet (AgencyID, customer_id, RefrenceNo, PlanType integer, PType, PaymentMode, approved integer, amount);
            CREATE TABLE reward_wallet_temp (id integer, AgencyID integer, UserSysId, payee_id, redemption_id, status, points, ReferenceNo,
                uploaded_bill, is_store_approved, approved_by, approved_at, updated_at, description, payer_id, customer_id, type, balance_points, RewardMode, PlanType, created_at);
            INSERT INTO reward_wallet_temp (id, AgencyID, payee_id, redemption_id, status, points) VALUES (4,1,8,3,'PENDING',10);
            CREATE TABLE reward_scratch_cards (id INTEGER PRIMARY KEY, reward_wallet_temp_id UNIQUE, AgencyID, UserSysId, customer_id,
                redemption_id, ReferenceNo, amount, status, available_at, expires_at, created_at, updated_at);
        ");
    }

    protected function tearDown(): void
    {
        if (str_starts_with(public_path(), storage_path('framework/testing/'))) {
            File::deleteDirectory(public_path());
        }
        parent::tearDown();
    }

    private function process($actor, array $files = [], array $extra = [])
    {
        $request = Request::create('/', 'POST', ['ledger_id' => 4] + $extra, [], $files);
        $request->setUserResolver(fn () => $actor);

        return app(WalletController::class)->TempRewardProcessed($request)->getData(true);
    }

    public function test_temp_ledger_matches_only_the_exact_category_reference(): void
    {
        $ledger = fn () => app(\App\Services\RewardService::class)
            ->getCustomerLedgerTemp(null, 1, 15, ['store_id' => 7])->items()[0]->toArray();
        $snapshot = json_encode(['lines' => [['service_id' => 11, 'commission_paise' => 500]], 'offers' => []]);
        DB::statement("INSERT INTO store_swipe_checkouts VALUES (1,3,8,7,'SALE3',?)", [$snapshot]);
        $this->assertArrayNotHasKey('categories', $ledger());
        DB::statement("INSERT INTO store_swipe_checkouts VALUES (1,3,8,7,'sale3',?)", [$snapshot]);
        $row = $ledger();
        $this->assertSame([['service_id' => 11]], $row['categories']['lines']);
        $this->assertArrayNotHasKey('category_snapshot', $row);
    }

    public function test_ledger_uses_scoped_final_payment_and_handles_zero(): void
    {
        $row = fn () => app(\App\Services\RewardService::class)
            ->getCustomerLedgerTemp(null, 1, 15, ['store_id' => 7])->items()[0]->toArray();
        $this->assertSame('119.75', $row()['paid_amount']);
        DB::table('redemption')->update(['is_cash' => 0]);
        DB::statement("INSERT INTO wallet VALUES (2,8,'sale3',10,'DR','Redeem',1,'18.50')");
        $this->assertNull($row()['paid_amount']);
        DB::statement("INSERT INTO customer_vouchers VALUES (1,8,'sale3','used',35,NULL)");
        $this->assertNull($row()['paid_amount']);
        DB::table('customer_vouchers')->update(['face_value' => '119.75']);
        $this->assertSame('0.00', $row()['paid_amount']);
        DB::table('customer_vouchers')->update(['face_value' => 34]);
        DB::statement("INSERT INTO wallet VALUES (1,8,'sale3',10,'DR','Redeem',1,'85.75')");
        $this->assertSame('85.75', $row()['paid_amount']);
        $this->assertArrayNotHasKey('wallet_debit', $row());
        DB::statement("INSERT INTO wallet VALUES (1,8,'sale3',10,'DR','Redeem',1,'5.00')");
        $this->assertNull($row()['paid_amount']);
    }

    public function test_wallet_and_coin_payments_count_once_for_the_same_reference(): void
    {
        DB::table('redemption')->update(['order_amount' => '50.00', 'discountCust' => '2.50', 'is_cash' => 0]);
        DB::statement("INSERT INTO wallet VALUES (1,8,'sale3',10,'DR','Redeem',1,'28.50')");
        DB::statement("INSERT INTO reward_wallet VALUES (1,8,8,1,'sale3',10,'DR','SUCCESS','19.00'),
            (1,8,8,1,'SALE3',10,'DR','SUCCESS','19.00'), (1,8,8,1,'sale3',10,'DR','FAILED','19.00')");
        $row = app(\App\Services\RewardService::class)->getCustomerLedgerTemp(null, 1, 15, ['store_id' => 7])->items()[0]->toArray();
        $this->assertSame('47.50', $row['paid_amount']);
        $this->assertArrayNotHasKey('coin_debit', $row);
        $this->assertArrayNotHasKey('voucher_value', $row);
        $store = (new Store)->forceFill(['id' => 7, 'AgencyID' => 1]);
        $this->assertTrue($this->process($store)['status']['success']);
    }

    public function test_category_review_recalculates_once_before_scratch_card(): void
    {
        $store = (new Store)->forceFill(['id' => 7, 'AgencyID' => 1]);
        DB::statement("UPDATE redemption SET order_amount = 100, discountCust = 0");
        DB::statement("INSERT INTO redemption_categories (agency_id,redemption_id,service_id,cashback_paise,commission_paise,reward_id,amount_paise) VALUES (1,3,11,1000,800,101,10000)");
        $offer = ['rewardtype' => 0, 'max_reward_value' => 100, 'dealtype' => 0];
        $quote = ['offers' => [
            $offer + ['service_id' => 11, 'reward_id' => 101, 'rewardvalue' => 10, 'dealvalue' => 8],
            $offer + ['service_id' => 12, 'reward_id' => 102, 'rewardvalue' => 5, 'dealvalue' => 12],
        ], 'lines' => [['service_id' => 11, 'amount_paise' => 10000, 'reward_id' => 101, 'cashback_paise' => 1000, 'commission_paise' => 800]]];
        DB::statement("INSERT INTO store_swipe_checkouts VALUES (1,3,8,7,'sale3',?)", [json_encode($quote)]);
        foreach (['amount_paise' => 1, 'reject' => 1] as $field => $value) {
            $response = $this->process($store, [], ['category_review' => [11 => ['service_id' => 12, $field => $value]]]);
            $this->assertSame(422, $response['status']['httpStatus']);
            $this->assertSame(0, DB::table('reward_scratch_cards')->count());
        }
        $input = ['category_review' => [11 => ['service_id' => 12]], 'remarks' => 'Invoice correction'];
        DB::table('redemption_categories')->update(['commission_paise' => 801]);
        try {
            $this->process($store, [], $input);
            $this->fail('Inconsistent purchase commission was accepted.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            $this->assertArrayHasKey('category_review', $error->errors());
        }
        $this->assertDatabaseCount('reward_scratch_cards', 0);
        DB::table('redemption_categories')->update(['commission_paise' => 800]);
        $this->assertTrue($this->process($store, [], $input)['status']['success']);
        $this->assertTrue($this->process($store, [], $input)['status']['success']);
        $this->assertEquals(5, DB::table('reward_scratch_cards')->sole()->amount);
        $row = DB::table('redemption_categories')->sole();
        $review = json_decode($row->review);
        $this->assertSame('corrected', $review->status);
        $this->assertSame(800, $row->commission_paise);
        $this->assertSame(800, $review->commission_paise);
        $this->assertSame(1200, $review->corrected_offer_commission_paise);
        $this->assertSame(102, $review->reward_id);
    }

    public function test_store_approval_and_retry(): void
    {
        $store = (new Store)->forceFill(['id' => 7, 'AgencyID' => 1]);
        $this->assertTrue($this->process($store)['status']['success']);
        $url = DB::table('reward_wallet_temp')->value('uploaded_bill');
        $this->assertStringStartsWith('https://example.test/app/uploads/store_bill/7/', $url);
        $this->assertStringStartsWith('%PDF-', file_get_contents(public_path('uploads/store_bill/7/'.basename($url))));
        $this->assertTrue($this->process($store)['status']['success']);
        $this->assertCount(1, File::files(public_path('uploads/store_bill/7')));
        $this->assertDatabaseCount('reward_scratch_cards', 1);
    }

    public function test_invalid_upload_and_rollback_do_not_leave_files(): void
    {
        $store = (new Store)->forceFill(['id' => 7, 'AgencyID' => 1]);
        $text = UploadedFile::fake()->createWithContent('bill.txt', 'plain text');
        $invalid = new UploadedFile($text->getPathname(), 'bill.pdf', 'application/pdf', null, true);
        $this->assertSame(422, $this->process($store, ['uploaded_bill' => $invalid])['status']['httpStatus']);
        DB::statement("CREATE TRIGGER stop_card BEFORE INSERT ON reward_scratch_cards BEGIN SELECT RAISE(ABORT, 'test rollback'); END");
        $this->assertFalse($this->process($store)['status']['success']);
        $this->assertDatabaseHas('reward_wallet_temp', ['status' => 'PENDING', 'uploaded_bill' => null]);
        $this->assertCount(0, File::files(public_path('uploads/store_bill/7')));
    }

    public function test_admin_upload_and_existing_bill(): void
    {
        $admin = (new User)->forceFill(['id' => 1, 'UserType' => 1, 'active' => 1]);
        $this->assertTrue($this->process($admin, ['uploaded_bill' => UploadedFile::fake()->image('bill.png')])['status']['success']);
        $url = DB::table('reward_wallet_temp')->value('uploaded_bill');
        $this->assertStringEndsWith('.png', $url);
        DB::table('reward_wallet_temp')->update(['status' => 'PENDING', 'points' => 0]);
        $this->assertTrue($this->process($admin)['status']['success']);
        $this->assertSame($url, DB::table('reward_wallet_temp')->value('uploaded_bill'));
    }

    public function test_wrong_store_and_failed_generation_leave_reward_pending(): void
    {
        $store = (new Store)->forceFill(['id' => 6, 'AgencyID' => 1]);
        $this->assertFalse($this->process($store)['status']['success']);
        $store->id = 7;
        DB::table('redemption')->update(['discountCust' => '500']);
        $this->assertFalse($this->process($store)['status']['success']);
        $this->assertDatabaseHas('reward_wallet_temp', ['status' => 'PENDING', 'uploaded_bill' => null]);
        $this->assertDatabaseCount('reward_scratch_cards', 0);
        $this->assertTrue($this->process($store, [], ['is_rejected' => true])['status']['success']);
        $this->assertDatabaseHas('reward_wallet_temp', ['status' => 'FAILED', 'uploaded_bill' => null]);
    }
}
