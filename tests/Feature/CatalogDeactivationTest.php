<?php

namespace Tests\Feature;

use App\Http\Controllers\API\ServiceMasterController;
use App\Http\Controllers\API\VouchersController;
use App\Models\ServiceMaster;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CatalogDeactivationTest extends TestCase
{
    public function test_only_active_offers_block_deactivation_and_history_is_preserved(): void
    {
        config(['database.default' => 'catalog', 'database.connections.catalog' => [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]]);
        DB::unprepared("
            CREATE TABLE service_masters (id INTEGER PRIMARY KEY, AgencyID INTEGER, item_type, status, updated_at, updated_by);
            CREATE TABLE store_service_mapping (AgencyID INTEGER, service_id INTEGER, store_id INTEGER);
            CREATE TABLE vouchers (id INTEGER PRIMARY KEY, AgencyID INTEGER, store_id INTEGER, service_id INTEGER, is_active INTEGER, valid_to, approval_status);
            CREATE TABLE reward (AgencyID INTEGER, category_service_id INTEGER, is_active INTEGER, end_date);
            INSERT INTO service_masters VALUES (1,2,'product',1,NULL,NULL);
            INSERT INTO store_service_mapping VALUES (2,1,3);
            INSERT INTO vouchers VALUES (1,2,3,1,1,NULL,1),(2,9,3,1,1,NULL,1),(3,2,3,1,0,NULL,0);
            INSERT INTO reward VALUES (2,1,0,NULL),(9,1,1,NULL);
        ");
        $actor = (new User)->forceFill(['UserType' => 1, 'id' => 2]);
        $request = Request::create('/', 'POST', ['id' => 1, 'status' => false]);
        $request->setUserResolver(fn () => $actor);
        $controller = new ServiceMasterController();
        $blocked = function ($message) use ($controller, $request) {
            $response = $controller->status($request);
            $this->assertSame(422, $response->getStatusCode());
            $this->assertSame(['message' => $message], $response->getData(true));
            $this->assertTrue(ServiceMaster::find(1)->status);
        };
        $blocked('A voucher is active for this product.');
        DB::table('reward')->where('AgencyID', 2)->update(['is_active' => 1, 'end_date' => today()->toDateString()]);
        $blocked('A voucher and a reward are active for this product.');
        DB::table('vouchers')->where('id', 1)->update(['is_active' => 0]);
        $blocked('A reward is active for this product.');
        DB::table('reward')->where('AgencyID', 2)->update(['end_date' => today()->subDay()->toDateString()]);
        $this->assertFalse($controller->status($request)->status);
        $this->assertSame(3, DB::table('vouchers')->count());
        $this->assertSame(2, DB::table('reward')->count());
        $store = (new Store)->forceFill(['id' => 3, 'AgencyID' => 2]);
        $this->assertTrue(ServiceMaster::billOptions($store)->whereKey(1)->exists());

        $review = Request::create('/', 'POST', ['id' => 3, 'action' => 'approve']);
        $review->setUserResolver(fn () => $actor);
        $this->assertSame(422, app(VouchersController::class)->review($review)['status']['httpStatus']);
        $this->assertEquals(0, DB::table('vouchers')->where('id', 3)->value('is_active'));
        $request->merge(['status' => true]);
        $this->assertTrue($controller->status($request)->status);
        DB::table('service_masters')->update(['item_type' => 'service']);
        DB::table('vouchers')->where('id', 1)->update(['is_active' => 1, 'valid_to' => today()->toDateString()]);
        $request->merge(['status' => false]);
        $blocked('A voucher is active for this service.');
        DB::table('vouchers')->where('id', 1)->update(['valid_to' => today()->subDay()->toDateString()]);
        $this->assertFalse($controller->status($request)->status);
    }
}
