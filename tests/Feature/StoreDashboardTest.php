<?php

namespace Tests\Feature;

use App\Http\Controllers\API\LoyaltyController;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StoreDashboardTest extends TestCase
{
    private function ledger($actor, array $filters = []): array
    {
        $request = Request::create('/api/loyalty/storeredemptionledger', 'POST', $filters + ['per_page' => 1]);
        $request->setUserResolver(fn () => $actor);

        return app(LoyaltyController::class)->getStoreRedemption($request)->getData(true)['data'];
    }

    public function test_owner_totals_follow_receipts_and_filters_across_pages(): void
    {
        config(['database.default' => 'dashboard', 'database.connections.dashboard' => [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]]);
        DB::unprepared("
            CREATE TABLE users (id integer, name, fname, lname, title, UserType);
            CREATE TABLE stores (id integer, store_name, address, phone, contact_name, email);
            CREATE TABLE reward_wallet (AgencyID, customer_id, payer_id, payee_id, ReferenceNo, PlanType, type, status, points);
            CREATE TABLE customer_vouchers (AgencyID, customer_id, used_ref, status, face_value, voucher_order_item_id);
            CREATE TABLE voucher_order_items (id, unit_price);
            CREATE TABLE wallet (AgencyID, customer_id, RefrenceNo, PlanType integer, PType, approved integer, amount);
            CREATE TABLE redemption (redemption_id integer, AgencyID integer, stores_id integer, user_id integer, order_amount,
                discountCust, status, is_cash integer, referneceNo, redemption_date, discountOwner, discount, store_discount);
            INSERT INTO redemption VALUES
                (1,1,7,8,125.25,5.50,'completed',1,'cash','2026-12-01',0,0,0),
                (2,1,7,9,100,10,'completed',0,'sale','2026-12-02',0,0,0),
                (3,1,7,9,99,0,'failed',1,'failed','2026-12-02',0,0,0),
                (4,1,8,9,500,0,'completed',1,'other','2026-12-02',0,0,0),
                (5,2,7,9,600,0,'completed',1,'foreign','2026-12-02',0,0,0),
                (6,1,7,9,20,0,'completed',0,'dup','2026-12-02',0,0,0),
                (7,1,7,9,100,0,'completed',0,'missing','2026-12-02',0,0,0);
            INSERT INTO wallet VALUES (1,9,'sale',10,'DR',1,60),(1,9,'dup',10,'DR',1,20),(1,9,'dup',10,'DR',1,20);
            INSERT INTO reward_wallet VALUES (1,9,9,1,'sale',10,'DR','SUCCESS',10);
            INSERT INTO customer_vouchers VALUES (1,9,'sale','used',20,NULL);
        ");
        $store = (new Store)->forceFill(['id' => 7, 'AgencyID' => 1, 'is_active' => 1]);
        $all = $this->ledger($store);
        $this->assertCount(1, $all['redemptions']['data']);
        $this->assertEquals(119.75, $all['totals']['cash_collected']);
        $this->assertSame('70.00', $all['totals']['online_payments_received']);
        $this->assertSame(2, $all['totals']['unverified_online_count']);
        $cash = $this->ledger($store, ['customer_id' => 8, 'referneceNo' => 'cas'])['totals'];
        $this->assertSame('0.00', $cash['online_payments_received']);
        $this->assertEquals(119.75, $cash['cash_collected']);
        $this->assertEquals(0, $this->ledger($store, ['FromDate' => '2026-12-02'])['totals']['cash_collected']);
        $this->assertEquals(0, $this->ledger($store, ['customer_id' => 100])['totals']['cash_collected']);
        DB::statement("INSERT INTO redemption VALUES (8,1,7,9,100,10,'completed',0,'sale','2026-12-04',0,0,0)");
        $ambiguous = $this->ledger($store, ['referneceNo' => 'sale'])['totals'];
        $this->assertSame('0.00', $ambiguous['online_payments_received']);
        $this->assertSame(2, $ambiguous['unverified_online_count']);
    }

    public function test_owner_ledger_rejects_nonowners(): void
    {
        $store = (new Store)->forceFill(['id' => 7, 'AgencyID' => 1, 'is_active' => 1]);
        $store->withAccessToken((object) ['abilities' => ['staff:20']]);
        foreach ([null, (new User)->forceFill(['id' => 7, 'AgencyID' => 1]), $store] as $actor) {
            try {
                $this->ledger($actor);
                $this->fail('Expected owner-only access');
            } catch (HttpException $error) {
                $this->assertSame(403, $error->getStatusCode());
            }
        }
    }
}
