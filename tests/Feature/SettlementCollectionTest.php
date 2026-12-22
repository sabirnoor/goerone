<?php

namespace Tests\Feature;

use App\Http\Controllers\StoreSettlementController;
use App\Models\User;
use App\Models\WalletModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SettlementCollectionTest extends TestCase
{
    private function payment(array $fields, string $action = 'markPaid', int $role = 1): array
    {
        $request = Request::create('/', 'POST', $fields + [
            'payment_mode' => 'Cash', 'reference_no' => 'REF1', 'remarks' => 'Received',
        ]);
        $request->setUserResolver(fn () => (new User)->forceFill(['id' => 7, 'UserType' => $role, 'AgencyID' => 7]));

        return app(StoreSettlementController::class)->$action($request, 1)->getData(true);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'collection', 'database.connections.collection' => [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]]);
        DB::unprepared("
            CREATE TABLE store_settlement (id INTEGER PRIMARY KEY, AgencyID INTEGER, customer_id, status,
                calc_version, direction, payable_amount, paid_amount, updated_at, settled_by, settled_at);
            CREATE TABLE store_settlement_payments (id INTEGER PRIMARY KEY, AgencyID, UserSysId, settlement_id,
                amount, payment_mode, reference_no, remarks, payment_date, direction, bank_details, created_at, updated_at);
            CREATE TABLE voucher_purchase_ledger (settlement_id, status, settled_at, updated_at);
            INSERT INTO store_settlement VALUES
                (1,7,22,'pending',2,'store_pays',100,0,NULL,NULL,NULL),
                (2,7,23,'pending',1,NULL,100,0,NULL,NULL,NULL),
                (3,8,24,'pending',2,'store_pays',100,0,NULL,NULL,NULL);
        ");
    }

    public function test_confirmed_collections_and_legacy_bulk_skip_wallet(): void
    {
        // Only the existing MySQL UPDATE JOIN for redemption finalization is unavailable in SQLite.
        $db = Mockery::mock(DB::getFacadeRoot())->makePartial();
        $db->shouldReceive('update')->twice()->with(Mockery::pattern('/^UPDATE redemption r/'), Mockery::type('array'))->andReturn(0);
        DB::swap($db);
        $partial = ['amount' => '25.10', 'receipt_confirmed' => true];
        $this->assertTrue($this->payment($partial, 'partialPayment')['status']);
        $this->assertSame(409, $this->payment($partial, 'partialPayment')['status']['httpStatus']);
        $this->assertDatabaseHas('store_settlement', ['id' => 1, 'status' => 'partial', 'paid_amount' => '25.10']);
        $bulk = ['settlement_ids' => [1, 2], 'reference_no' => 'REF2', 'payment_mode' => 'UPI', 'receipt_confirmed' => true];
        $this->assertTrue($this->payment($bulk, 'bulkPaid')['status']['success']);
        $this->assertDatabaseHas('store_settlement_payments', ['amount' => '74.90', 'payment_mode' => 'UPI', 'UserSysId' => 7]);
        $this->assertSame(2, DB::table('store_settlement')->where('status', 'paid')->count());
        $this->assertDatabaseCount('store_settlement_payments', 3);
    }

    public function test_unconfirmed_invalid_overpaid_and_cross_agency_requests_fail(): void
    {
        foreach (['Cash', 'Bank Transfer', 'Cheque', 'UPI', 'Other'] as $mode) {
            $this->assertSame(422, $this->payment(['payment_mode' => $mode])['status']['httpStatus']);
        }
        $this->assertSame(422, $this->payment(['payment_mode' => 'walletx', 'receipt_confirmed' => true])['status']['httpStatus']);
        $this->assertSame(422, $this->payment(['amount' => '100.01', 'receipt_confirmed' => true], 'partialPayment')['status']['httpStatus']);
        $this->assertSame(422, $this->payment(['settlement_ids' => [3], 'receipt_confirmed' => true], 'bulkPaid')['status']['httpStatus']);
        $this->assertDatabaseCount('store_settlement_payments', 0);
        try {
            $this->payment(['receipt_confirmed' => true], 'markPaid', 2);
            $this->fail('Customer payment should be denied');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    #[RunInSeparateProcess]
    public function test_wallet_still_checks_balance_and_debits_once(): void
    {
        $wallet = Mockery::mock('alias:'.WalletModel::class);
        $wallet->shouldReceive('WalletBalance')->twice()->andReturn(
            ['balances' => ['wallet_balance' => 0]], ['balances' => ['wallet_balance' => 100]]
        );
        $wallet->shouldReceive('bookingUsingWalletBalance')->once()->with(Mockery::any(),
            Mockery::subset(['customer_id' => 22, 'amount' => '25.00']))->andReturn(['status' => ['success' => true]]);
        $fields = ['payment_mode' => 'Wallet', 'receipt_confirmed' => true, 'amount' => '25'];
        $this->assertSame(1015, $this->payment($fields, 'partialPayment')['status']['httpStatus']);
        $this->assertDatabaseCount('store_settlement_payments', 0);
        $this->assertTrue($this->payment($fields, 'partialPayment')['status']);
        $this->assertDatabaseCount('store_settlement_payments', 1);
    }
}
