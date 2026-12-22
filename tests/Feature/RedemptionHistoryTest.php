<?php

namespace Tests\Feature;

use App\Http\Controllers\API\LoyaltyController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RedemptionHistoryTest extends TestCase
{
    public function test_customer_history_uses_owner_and_agency_even_for_store_cash(): void
    {
        config(['database.default' => 'history', 'database.connections.history' => [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]]);
        DB::connection()->getPdo()->sqliteCreateFunction('NOW', fn () => '2026-12-22');
        DB::unprepared('
            CREATE TABLE redemption (redemption_id, user_id, AgencyID, UserSysId, is_cash, stores_id, reward_id, redemption_date);
            CREATE TABLE stores (id, store_name, vendortype);
            CREATE TABLE users (id, mobile, email, fname, lname, title, name, UserType);
            CREATE TABLE reward (reward_id, reward_name, description);
            CREATE TABLE reward_wallet (redemption_id, points);
            CREATE TABLE reward_wallet_temp (redemption_id, points, status);
            CREATE TABLE reward_scratch_cards (redemption_id, id, expires_at, status);
            INSERT INTO redemption VALUES
                (1, 10, 5, 5, 1, 7, 1, 4),
                (2, 10, 5, 10, 0, 7, 1, 3),
                (3, 11, 5, 10, 1, 7, 1, 2),
                (4, 10, 6, 10, 1, 7, 1, 1);
        ');

        foreach ([[0, 10, [1, 2]], [2, 10, [1, 2]], [1, 5, [1, 2, 3]]] as [$type, $id, $expected]) {
            $user = (new User)->forceFill(['id' => $id, 'AgencyID' => 5, 'UserType' => $type]);
            $request = Request::create('/api/loyalty/redemptionhistory', 'POST', ['user_id' => 11, 'AgencyID' => 6]);
            $request->setUserResolver(fn () => $user);
            $result = app(LoyaltyController::class)->getRedemptionHistoryAll($request)->getData(true);
            $this->assertTrue($result['status']['success'], $result['message']);
            $this->assertSame($expected, array_column($result['data']['data'], 'redemption_id'));
        }
    }
}
