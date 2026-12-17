<?php

namespace Tests\Feature;

use App\Models\LoyaltyProgram;
use App\Services\RewardService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MembershipReferralTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'referral_test', 'database.connections.referral_test' => [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]]);
        DB::statement('CREATE TABLE users (id INTEGER, AgencyID INTEGER, GoerOne INTEGER)');
        DB::statement('INSERT INTO users VALUES (1,7,1),(2,7,1),(3,7,1),(4,7,1),(5,7,1),(6,7,1),(8,9,1)');
        DB::statement('CREATE TABLE incorporation_details (AgencyID, UserSysId, referral_user_id)');
        DB::statement('INSERT INTO incorporation_details VALUES (7,1,NULL),(7,2,1),(7,3,1),(7,4,1),(7,5,5),(7,6,8),(9,8,NULL)');
        DB::statement('CREATE TABLE user_card (AgencyID, user_id, status)');
        DB::statement('CREATE TABLE reward_wallet (id INTEGER PRIMARY KEY, ReferenceNo TEXT UNIQUE,
            AgencyID, UserSysId, payer_id, payee_id, customer_id, type, points, balance_points,
            description, status, redemption_id, RewardMode, PlanType, latitude, longitude,
            device_id, ip_address, uploaded_bill, created_at, updated_at)');
    }

    private function purchase(int $buyer, int $mode = 1, ?int $limit = 1, int $program = 10): void
    {
        $membership = (new LoyaltyProgram)->forceFill([
            'program_id' => $program, 'referral_coin' => 37,
            'referral_earn_type' => $mode, 'max_referral_account' => $limit,
        ]);
        DB::transaction(fn () => app(RewardService::class)->creditMembershipReferral(7, 7, $buyer, $membership));
    }

    public function test_both_receive_full_amount_and_cap_blocks_both_on_next_purchase(): void
    {
        $this->purchase(2, 2);
        $this->purchase(3, 2);
        $this->assertSame([1, 2], DB::table('reward_wallet')->pluck('payee_id')->all());
        $this->assertSame([37, 37], DB::table('reward_wallet')->pluck('points')->all());
        $this->purchase(4, 1, 1, 11);
        $this->assertSame(74, DB::table('reward_wallet')->where('payee_id', 1)->sum('points'));
    }

    public function test_both_users_must_be_goerone_users_in_either_mode(): void
    {
        foreach ([[0, 1], [1, 0], [0, 0], [null, 1], [1, null]] as [$inviter, $friend]) {
            DB::table('users')->where('id', 1)->update(['GoerOne' => $inviter]);
            DB::table('users')->where('id', 2)->update(['GoerOne' => $friend]);
            $this->purchase(2, 1);
            $this->purchase(2, 2);
            $this->assertSame(0, DB::table('reward_wallet')->count());
        }
        $this->purchase(3, 2);
        $this->assertSame([1, 3], DB::table('reward_wallet')->pluck('payee_id')->all());
    }

    public function test_unlimited_referrer_only_and_repeat_purchase(): void
    {
        foreach ([2, 2, 3, 4] as $buyer) {
            $this->purchase($buyer, 1, null);
        }
        $this->assertSame([1, 1, 1], DB::table('reward_wallet')->pluck('payee_id')->all());
    }

    public function test_existing_card_self_referral_missing_and_foreign_referrer_are_ineligible(): void
    {
        DB::statement("INSERT INTO user_card VALUES (7,2,'inactive')");
        foreach ([1, 2, 5, 6] as $buyer) {
            $this->purchase($buyer, 2);
        }
        $this->assertSame(0, DB::table('reward_wallet')->count());
    }
}
