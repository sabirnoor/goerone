<?php

namespace Tests\Feature;

use App\Models\StoreSettlementItem;
use App\Services\SettlementCategoryBreakdown;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SettlementCategoryBreakdownTest extends TestCase
{
    public function test_breakdown_is_scoped_and_read_only(): void
    {
        config(['database.default' => 'breakdown', 'database.connections.breakdown' => [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]]);
        $item = (new StoreSettlementItem)->forceFill(['redemption_id' => 1, 'amount' => '41.20']);
        $voucher = (object) ['item_type' => 'voucher_purchase', 'source_id' => 1];
        $other = (object) ['source_id' => 2, 'stores_id' => 99];
        $items = collect([$item, $voucher, $other]);
        SettlementCategoryBreakdown::attach($items, 7, 22);
        $this->assertNull($item->category_breakdown);
        DB::unprepared("
            CREATE TABLE redemption (redemption_id INTEGER, AgencyID INTEGER, stores_id INTEGER);
            CREATE TABLE redemption_categories (agency_id INTEGER, redemption_id INTEGER, service_id INTEGER, amount_paise INTEGER, cashback_paise INTEGER, review TEXT);
            CREATE TABLE service_masters (AgencyID INTEGER, id INTEGER, service_name TEXT);
            INSERT INTO redemption VALUES (1,7,22),(2,7,99),(3,8,22);
            INSERT INTO service_masters VALUES (7,4,'Haircut'),(7,5,'Facial'),(8,4,'Private');
            INSERT INTO redemption_categories VALUES (7,1,0,120,0,NULL),(7,1,4,4000,200,NULL),
                (7,2,4,300,10,NULL),(8,1,4,900,40,NULL),(8,3,4,900,40,NULL);
        ");
        DB::table('redemption_categories')->where('agency_id', 7)->where('redemption_id', 1)->where('service_id', 4)
            ->update(['review' => json_encode(['service_id' => 5, 'cashback_paise' => 100, 'status' => 'corrected', 'reason' => 'private'])]);
        $before = DB::table('redemption_categories')->get();
        SettlementCategoryBreakdown::attach($items, 7, 22);
        $this->assertSame('41.20', $item->amount);
        $this->assertCount(2, $item->category_breakdown);
        $this->assertSame('Other purchases', $item->category_breakdown[0]['category']);
        $this->assertSame(['category' => 'Haircut', 'corrected_category' => 'Facial', 'amount_paise' => 4000,
            'cashback_paise' => 100, 'status' => 'corrected'], $item->category_breakdown[1]);
        $this->assertFalse(isset($voucher->category_breakdown) || isset($other->category_breakdown));
        $foreign = (object) ['source_id' => 3, 'stores_id' => 22];
        SettlementCategoryBreakdown::attach(collect([$other, $foreign]), 7, null);
        $this->assertSame('pending', $other->category_breakdown[0]['status']);
        $this->assertFalse(isset($foreign->category_breakdown));
        $this->assertEquals($before, DB::table('redemption_categories')->get());
    }
}
