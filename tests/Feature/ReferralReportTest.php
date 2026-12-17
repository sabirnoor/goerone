<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\incorporation_details;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReferralReportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'reports', 'database.connections.reports' => [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]]);
        $this->travelTo(today()->setDate(2026, 12, 17));
        DB::statement('CREATE TABLE loyalty_card (card_id INTEGER, program_id INTEGER)');
        DB::statement('CREATE TABLE loyalty_program (program_id INTEGER, program_name, referral_coin, max_referral_account, is_active, referral_earn_type)');
        DB::statement('CREATE TABLE reward_wallet (AgencyID INTEGER, payee_id INTEGER, payer_id INTEGER, PlanType INTEGER, type, status, ReferenceNo, points, created_at)');
        DB::statement('CREATE TABLE users (id INTEGER, AgencyID INTEGER, UserType INTEGER, name, fname, lname, mobile, created_at, GoerOne INTEGER DEFAULT 1)');
        DB::statement('CREATE TABLE incorporation_details (AgencyID INTEGER, UserSysId INTEGER, referral_user_id INTEGER, referral_code TEXT)');
        DB::statement('CREATE TABLE user_card (AgencyID INTEGER, user_id INTEGER, card_id INTEGER, activation_date TEXT)');
        DB::statement("INSERT INTO users (id,AgencyID,UserType,name,created_at) VALUES
            (1,7,0,'Raj',NULL),(2,7,2,'Sam','2026-12-17 00:00:00'),
            (3,7,0,'Ana','2026-12-16 23:59:59'),(4,7,0,'May','2026-11-15 10:00:00'),
            (5,7,0,'Jo','2026-01-01 00:00:00'),(6,8,0,'Other',NULL),(8,8,0,'Other2',NULL)");
        DB::statement('INSERT INTO incorporation_details (AgencyID,UserSysId,referral_user_id) VALUES (7,2,1),(7,3,1),(7,4,2),(7,5,2),(8,6,8)');
        DB::statement("INSERT INTO incorporation_details VALUES (7,1,NULL,'MYCODE12')");
        DB::statement('INSERT INTO user_card (AgencyID,user_id) VALUES (7,2),(7,2),(8,3),(8,6)');
    }

    private function loginAs(int $id, int $type): void
    {
        Sanctum::actingAs((new User)->forceFill(['id' => $id, 'AgencyID' => 7, 'UserType' => $type,
            'GoerOne' => DB::table('users')->where('id', $id)->value('GoerOne')]));
    }

    public function test_registration_code_requires_a_goerone_referrer_in_the_same_agency(): void
    {
        $valid = fn ($agency) => validator(['code' => 'MYCODE12'], ['code' => [
            Rule::exists(incorporation_details::class, 'referral_code')
                ->where(incorporation_details::goerOneReferralScope($agency)),
        ]])->passes();
        $this->assertTrue($valid(7));
        $this->assertFalse($valid(8));
        DB::table('users')->where('id', 1)->update(['GoerOne' => 0]);
        $this->assertFalse($valid(7));
    }

    public function test_ineligible_friends_and_referrers_are_excluded(): void
    {
        DB::table('users')->where('id', 2)->update(['GoerOne' => 0]);
        $this->loginAs(7, 1);
        $this->postJson('/api/report/referrals', ['period' => 'all'])->assertOk()
            ->assertJsonPath('data.totals.total', 1)->assertJsonPath('data.rows.data.0.id', 3);
        $this->loginAs(1, 0);
        $this->postJson('/api/referrals/summary')->assertJsonPath('data.total', 1);
        $this->loginAs(2, 2);
        $this->postJson('/api/referrals/summary')->assertForbidden();
    }

    public function test_tracker_matches_only_the_inviting_customers_actual_credits(): void
    {
        $this->loginAs(1, 0);
        DB::statement("INSERT INTO loyalty_program VALUES (10,'Pro',300,1,1,2),(11,'Plus',50,NULL,1,1)");
        DB::statement('INSERT INTO loyalty_card VALUES (4,10)');
        DB::statement("UPDATE user_card SET card_id=4, activation_date='2026-12-17' WHERE user_id=2");
        DB::statement("INSERT INTO reward_wallet VALUES
            (7,1,7,11,'CR','SUCCESS','REF-10-2',250,'2026-12-17 13:00:00'),
            (7,1,7,11,'CR','SUCCESS','FRI-11-3',50,'2026-12-17 14:00:00'),
            (8,1,8,11,'CR','SUCCESS','REF-11-3',50,'2026-12-17 14:00:00'),
            (7,1,7,11,'CR','FAILED','REF-11-3',50,'2026-12-17 14:00:00')");
        $this->postJson('/api/referrals/summary', ['include_friends' => true])->assertOk()
            ->assertJsonCount(2, 'data.friends')->assertJsonPath('data.friends.0.status', 'released')
            ->assertJsonPath('data.friends.0.coins', 250)->assertJsonPath('data.friends.0.membership', 'Pro')
            ->assertJsonPath('data.friends.1.status', 'pending')->assertJsonPath('data.balance', 300)
            ->assertJsonMissingPath('data.friends.0.mobile')
            ->assertJsonFragment(['name' => 'Pro', 'coins' => 300, 'remaining' => 0]);
        DB::table('reward_wallet')->update(['ReferenceNo' => 'OLD']);
        $this->postJson('/api/referrals/summary', ['include_friends' => true])
            ->assertJsonPath('data.friends.0.status', 'unlinked')->assertJsonPath('data.friends.0.coins', null);
    }

    public function test_customer_can_only_see_own_counts(): void
    {
        $this->loginAs(1, 0);
        $this->postJson('/api/referrals/summary', ['user_id' => 2])->assertOk()
            ->assertJsonPath('data', ['total' => 2, 'purchased' => 1, 'pending' => 1, 'referral_code' => 'MYCODE12']);
        $this->postJson('/api/report/referrals', ['period' => 'all'])->assertForbidden();
        $this->loginAs(4, 4);
        $this->postJson('/api/referrals/summary')->assertForbidden();
        $this->postJson('/api/report/referrals', ['period' => 'all'])->assertForbidden();
    }

    public function test_missing_code_is_assigned_once_even_without_referrals(): void
    {
        $this->loginAs(3, 0);
        $code = $this->postJson('/api/referrals/summary')->assertOk()
            ->assertJsonPath('data.total', 0)->json('data.referral_code');
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{8}$/', $code);
        $this->postJson('/api/referrals/summary')->assertJsonPath('data.referral_code', $code);
    }

    public function test_admin_matches_both_payees_and_limits_pending_estimates_across_periods(): void
    {
        $this->loginAs(7, 1);
        DB::statement("INSERT INTO loyalty_program VALUES (10,'Pro',300,1,1,2),(11,'Plus',50,NULL,1,1)");
        DB::statement("INSERT INTO reward_wallet VALUES
            (7,1,7,11,'CR','SUCCESS','REF-10-2',250,'2026-12-17 13:00:00'),
            (7,2,7,11,'CR','SUCCESS','FRI-10-2',250,'2026-12-17 13:00:00'),
            (7,3,7,11,'CR','SUCCESS','FRI-11-2',100,'2026-12-17 13:00:00'),
            (8,1,8,11,'CR','SUCCESS','REF-10-2',500,'2026-12-17 13:00:00'),
            (7,1,7,11,'CR','FAILED','REF-11-2',500,'2026-12-17 13:00:00')");
        $url = '/api/report/referrals';
        $this->postJson($url, ['period' => 'all'])->assertOk()
            ->assertJsonPath('data.totals.inviter_coins', 250)->assertJsonPath('data.totals.friend_coins', 250)
            ->assertJsonPath('data.totals.pending_coins', 700)
            ->assertJsonPath('data.rows.data.0.membership', 'Pro')
            ->assertJsonPath('data.rows.data.0.friend_coins', 250)
            ->assertJsonPath('data.rows.data.0.inviter_credited_at', '2026-12-17 13:00:00');
        $this->postJson($url, ['period' => 'yesterday'])->assertOk()
            ->assertJsonPath('data.totals.pending_coins', 50)->assertJsonPath('data.totals.inviter_coins', 0)
            ->assertJsonPath('data.rows.data.0.pending_options.0.plan', 'Plus');
    }

    public function test_admin_periods_search_status_and_validation(): void
    {
        $this->loginAs(7, 1);
        $url = '/api/report/referrals';
        foreach (['all' => 4, 'today' => 1, 'yesterday' => 1, 'this_week' => 2, 'this_month' => 2,
            'last_month' => 1, 'last_3_months' => 3, 'this_year' => 4] as $period => $count) {
            $this->postJson($url, compact('period'))->assertOk()->assertJsonPath('data.totals.total', $count);
        }
        $this->postJson($url, ['period' => 'custom', 'from' => '2026-12-16', 'to' => '2026-12-16'])
            ->assertOk()->assertJsonPath('data.rows.total', 1)->assertJsonPath('data.rows.data.0.id', 3);
        $this->postJson($url, ['period' => 'all', 'search' => 'Raj', 'status' => 'pending'])
            ->assertOk()->assertJsonPath('data.totals.total', 2)->assertJsonPath('data.rows.total', 1)
            ->assertJsonPath('data.rows.data.0.friend_name', 'Ana');
        $this->postJson($url, ['period' => 'custom', 'from' => '2026-12-17', 'to' => '2026-12-16'])
            ->assertUnprocessable();
    }
}
