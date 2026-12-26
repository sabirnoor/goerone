<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VoucherReportTest extends TestCase
{
    private const URL = '/api/report/vouchers';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'voucher_test', 'database.connections.voucher_test' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::unprepared(<<<'SQL'
        CREATE TABLE users(id INTEGER, AgencyID INTEGER, name);
        CREATE TABLE stores(id INTEGER, AgencyID INTEGER, store_name);
        CREATE TABLE service_masters(id INTEGER, AgencyID INTEGER, service_name);
        CREATE TABLE vouchers(id INTEGER, AgencyID INTEGER, voucher_name, service_id, store_id);
        CREATE TABLE store_settlement(id INTEGER, AgencyID INTEGER, store_id INTEGER, settlement_no, status);
        CREATE TABLE voucher_orders(id INTEGER, customer_id INTEGER, order_no, status, total_amount NUMERIC, created_at, paid_at);
        CREATE TABLE voucher_payments(id INTEGER, voucher_order_id INTEGER, status);
        CREATE TABLE voucher_order_items(id INTEGER, AgencyID INTEGER, voucher_order_id INTEGER, voucher_id INTEGER,
            unit_price NUMERIC, voucher_name, voucher_snapshot, discount_source);
        CREATE TABLE redemption(AgencyID INTEGER, user_id INTEGER, stores_id INTEGER, referneceNo, status, order_amount NUMERIC);
        CREATE TABLE customer_vouchers(id INTEGER PRIMARY KEY, AgencyID INTEGER, customer_id INTEGER, voucher_id INTEGER,
            voucher_order_item_id INTEGER, voucher_order_id INTEGER, status, voucher_code, valid_from, valid_to,
            funded_by, face_value NUMERIC, issue_ref, created_at, used_at, used_ref, updated_at);
        CREATE TABLE voucher_purchase_ledger(id INTEGER, AgencyID INTEGER, customer_id INTEGER, voucher_order_item_id INTEGER, store_id INTEGER,
            order_no, paid_at, voucher_name, quantity INTEGER, customer_paid NUMERIC, face_value NUMERIC, customer_discount NUMERIC,
            admin_discount NUMERIC, store_discount NUMERIC, commission_amount NUMERIC, pg_fee NUMERIC, store_payable NUMERIC,
            status, settlement_id INTEGER, settled_at, discount_source);
        INSERT INTO users VALUES(8,7,'Sam'),(9,9,'Other');
        INSERT INTO stores VALUES(2,7,'Outlet'),(3,9,'Hidden');
        INSERT INTO vouchers VALUES(5,7,'Changed',NULL,2),(6,7,'Welcome',NULL,NULL);
        INSERT INTO voucher_orders VALUES(3,8,'A','paid',180.15,'2019-01-01','2019-01-01'),(6,8,'D','paid',20,'2019-01-02','2019-01-02');
        INSERT INTO voucher_payments VALUES(1,3,'failed'),(2,3,'success');
        INSERT INTO voucher_order_items VALUES(4,7,3,5,100,'=Test','{"service_id":1,"service_name":"Original"}',0),
           (5,7,6,5,20,'Missing',NULL,0);
        ALTER TABLE voucher_order_items ADD COLUMN quantity INTEGER DEFAULT 1;
        UPDATE voucher_order_items SET quantity=2 WHERE id=4;
        INSERT INTO customer_vouchers VALUES
            (1,7,8,5,4,3,'active','SECRET1',NULL,'2020-01-01',NULL,NULL,NULL,'2019-01-01',NULL,NULL,NULL),
            (2,7,8,5,4,3,'active','SECRET2',NULL,NULL,NULL,NULL,NULL,'2019-01-01',NULL,NULL,NULL),
            (3,7,8,6,NULL,NULL,'used','SECRET3',NULL,NULL,0,50,'membership','2020-01-02','2020-02-01','B',NULL),
            (4,9,9,6,NULL,NULL,'active','SECRET4',NULL,NULL,0,500,NULL,'2020-01-02',NULL,NULL,NULL);
        INSERT INTO redemption VALUES(7,8,2,'B','completed',150),(9,9,3,'B','completed',800);
        INSERT INTO voucher_purchase_ledger VALUES
            (1,7,8,4,2,'A','2019-01-01','Original',2,180.15,200,19.85,19.85,0,10,2,188,'posted',NULL,NULL,0),
            (2,7,8,7,2,'B','2019-01-01','Other',1,80,100,20,20,0,5,1,94,'reversed',NULL,NULL,0),
            (3,9,9,8,3,'C','2019-01-01','Hidden',1,900,900,0,0,0,0,0,900,'settled',NULL,NULL,0);
        ALTER TABLE voucher_purchase_ledger ADD COLUMN voucher_id INTEGER DEFAULT 5;
        SQL);
    }

    private function login(int $type = 1, string $token = 'agency-admin'): void
    {
        Sanctum::actingAs((new User)->forceFill(['id' => 7, 'AgencyID' => 9, 'UserType' => $type, 'active' => 1]))
            ->withAccessToken(new PersonalAccessToken(['name' => $token]));
    }

    public function test_access_and_validation(): void
    {
        $this->postJson(self::URL, ['view' => 'sales'])->assertUnauthorized();
        $this->login(2);
        $this->postJson(self::URL, ['view' => 'sales', 'export' => true])->assertForbidden();
        $this->login(1, 'customer');
        $this->postJson(self::URL, ['view' => 'details'])->assertForbidden();
        $this->login();
        $this->postJson(self::URL, ['view' => 'details', 'from' => '2026-02-01', 'to' => '2026-01-01'])->assertUnprocessable();
    }

    public function test_status_snapshots_financial_grain_and_filters(): void
    {
        $this->login();
        foreach (['overview', 'stores', 'customers', 'details'] as $view) {
            $this->postJson(self::URL, compact('view') + ['AgencyID' => 9])->assertOk()
                ->assertJsonPath('data.totals.issued', 3)->assertJsonPath('data.totals.expired', 1)
                ->assertJsonPath('data.totals.available', 1)->assertJsonPath('data.totals.reimbursement', 50);
        }
        $this->postJson(self::URL, ['view' => 'welcome'])->assertJsonPath('data.rows.0.store', 'Outlet');
        $this->postJson(self::URL, ['view' => 'expiry'])->assertJsonPath('data.total', 1);
        $this->postJson(self::URL, ['view' => 'services'])->assertJsonPath('data.rows.0.service', 'Original');
        $this->postJson(self::URL, ['view' => 'redemptions', 'from' => '2020-02-01', 'to' => '2020-02-01'])
            ->assertJsonPath('data.rows.0.bill_amount', 150);
        foreach (['sales', 'finance'] as $view) {
            $this->postJson(self::URL, compact('view'))->assertOk()->assertJsonPath('data.totals.paid', 180.15)
                ->assertJsonPath('data.totals.reversed', 80)->assertJsonPath('data.totals.quantity', 2);
        }
        $this->postJson(self::URL, ['view' => 'orders'])->assertOk()->assertJsonPath('data.totals.orders', 2)
            ->assertJsonPath('data.totals.issue_gaps', 1)->assertJsonPath('data.totals.ledger_gaps', 1)
            ->assertJsonPath('data.rows.1.payment_status', 'success');
        foreach (['daily', 'customer', 'voucher', 'store'] as $group) {
            $this->postJson(self::URL, ['view' => 'sales', 'group' => $group])->assertOk()->assertJsonPath('data.rows.0.paid', 180.15);
        }
        $csv = $this->postJson(self::URL, ['view' => 'details', 'export' => true, 'search' => 'Test'])->assertOk()->streamedContent();
        $this->assertStringContainsString("'=Test", $csv);
        $this->assertStringNotContainsString('SECRET', $csv);
        $this->assertStringNotContainsString('Welcome', $csv);
    }

    public function test_bill_matching_ignores_case_and_excludes_ambiguous_references(): void
    {
        $this->login();
        DB::table('customer_vouchers')->where('id', 3)->update(['used_ref' => 'b']);
        $this->postJson(self::URL, ['view' => 'welcome'])->assertOk()
            ->assertJsonPath('data.rows.0.store', 'Outlet');
        DB::statement("INSERT INTO redemption VALUES(7,8,2,'b','completed',400)");
        $this->postJson(self::URL, ['view' => 'welcome'])->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.rows.0.bill_amount', null)
            ->assertJsonPath('data.totals.reimbursement', 0);
    }

    public function test_cancelled_vouchers_remain_filterable(): void
    {
        $this->login();
        DB::table('customer_vouchers')->where('id', 2)->update(['status' => 'cancelled']);
        $this->postJson(self::URL, ['view' => 'details', 'status' => 'Cancelled'])
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.totals.cancelled', 1);
    }
}
