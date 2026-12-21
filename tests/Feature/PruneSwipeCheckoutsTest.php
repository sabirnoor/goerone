<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PruneSwipeCheckoutsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'cleanup_fixture', 'database.connections.cleanup_fixture' => [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]]);
        $this->freezeTime();
        (require database_path('migrations/2026_12_21_000001_create_store_swipe_checkouts.php'))->up();
        DB::statement('CREATE TABLE redemption (AgencyID INTEGER, referneceNo TEXT)');
        DB::statement('CREATE TABLE wallet (AgencyID INTEGER, RefrenceNo TEXT)');
        DB::statement('CREATE TABLE reward_wallet (AgencyID INTEGER, ReferenceNo TEXT)');
        DB::statement('CREATE TABLE reward_wallet_temp (AgencyID INTEGER, ReferenceNo TEXT)');
        DB::statement('CREATE TABLE customer_vouchers (AgencyID INTEGER, used_ref TEXT)');
        DB::statement('CREATE TABLE store_payment_transactions (AgencyID INTEGER, txn_ref TEXT)');
        DB::statement('CREATE TABLE store_payments (AgencyID INTEGER, reference TEXT, status TEXT, paid_at TEXT, gateway_txn_id TEXT)');
        DB::statement('CREATE TABLE payment_transactions (agency_id INTEGER, customer_id INTEGER, txnid TEXT, status TEXT, created_at TEXT)');
    }

    private function checkout(string $ref, array $changes = []): array
    {
        return $changes + [
            'agency_id' => 1, 'customer_id' => 2, 'store_id' => 3, 'reference' => $ref,
            'bill_amount' => 500, 'discount' => 0, 'reason_code' => 'UNLIMITED',
            'created_at' => now()->subDays(9), 'updated_at' => now()->subDays(8),
            'expires_at' => now()->subDays(7),
        ];
    }

    public function test_prune_preserves_completed_recent_and_financial_records(): void
    {
        $table = DB::table('store_swipe_checkouts');
        foreach (['unpaid', 'failed', 'expired', 'success', 'initiated', 'pending', 'unknown', 'gateway',
            'redemption', 'wallet', 'reward', 'temp', 'voucher', 'store'] as $ref) {
            $table->insert($this->checkout($ref));
        }
        $table->insert($this->checkout('completed', ['redemption_id' => 20]));
        $table->insert($this->checkout('recorded', ['reward_applied' => false]));
        $table->insert($this->checkout('active', ['expires_at' => now()->addMinutes(5)]));
        $table->insert($this->checkout('recent', ['expires_at' => now()->subDays(7)->addSecond()]));
        $table->insert($this->checkout('renewed', ['updated_at' => now()]));
        DB::statement("INSERT INTO store_payments VALUES
            (1,'failed','failed',NULL,NULL),(1,'expired','expired',NULL,NULL),
            (1,'SUCCESS','success',NULL,NULL),(1,'pending','pending',NULL,NULL),
            (1,'initiated','initiated',NULL,NULL),(1,'unknown',NULL,NULL,NULL),
            (1,'gateway','expired',NULL,'TXN'),(2,'unpaid','success',NULL,NULL)");
        DB::statement("INSERT INTO redemption VALUES (1,'Redemption')");
        DB::statement("INSERT INTO wallet VALUES (1,'wallet')");
        DB::statement("INSERT INTO reward_wallet VALUES (1,'reward')");
        DB::statement("INSERT INTO reward_wallet_temp VALUES (1,'temp')");
        DB::statement("INSERT INTO customer_vouchers VALUES (1,'voucher')");
        DB::statement("INSERT INTO store_payment_transactions VALUES (1,'store')");

        $this->artisan('swipes:prune --dry-run')->expectsOutputToContain('eligible: 3')->assertSuccessful();
        $this->assertSame(19, $table->count());
        $this->artisan('swipes:prune')->expectsOutputToContain('deleted: 3')->assertSuccessful();
        $this->assertSame(16, $table->count());
        $this->assertSame(0, $table->whereIn('reference', ['failed', 'expired', 'unpaid'])->count());
        $this->artisan('swipes:prune')->expectsOutputToContain('deleted: 0')->assertSuccessful();
    }

    public function test_gateway_evidence_protects_unmatched_references_and_other_customers_are_independent(): void
    {
        foreach ([2, 3, 4, 5] as $customer) {
            DB::table('store_swipe_checkouts')->insert($this->checkout("bill$customer", ['customer_id' => $customer]));
        }
        DB::statement("INSERT INTO payment_transactions VALUES
            (1,2,'other','success',NULL),(1,3,'another','pending',NULL),
            (1,4,'failed','failure',NULL),(1,9,'BILL5','success',NULL)");
        $this->artisan('swipes:prune')->expectsOutputToContain('deleted: 1')->assertSuccessful();
        $this->assertSame([2, 3, 5], DB::table('store_swipe_checkouts')->orderBy('id')->pluck('customer_id')->all());
    }

    public function test_keyset_batches_do_not_skip_rows(): void
    {
        foreach (array_chunk(range(1, 403), 50) as $ids) {
            DB::table('store_swipe_checkouts')->insert(array_map(fn ($id) => $this->checkout("ref$id"), $ids));
        }
        $this->artisan('swipes:prune')->expectsOutputToContain('deleted: 403')->assertSuccessful();
        $this->assertSame(0, DB::table('store_swipe_checkouts')->count());
    }
}
