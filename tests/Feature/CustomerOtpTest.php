<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CustomerOtpService;
use App\Services\OzilConnectOtpService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CustomerOtpTest extends TestCase
{
    public function test_test_code_is_bound_to_one_mobile_agency_and_challenge(): void
    {
        $mobile = '9000000001';
        $code = (string) random_int(100000, 999999);
        config(['services.customer_test_otp' => compact('mobile', 'code') + ['enabled' => true]]);
        $provider = $this->mock(OzilConnectOtpService::class);
        $provider->shouldReceive('verify')->once()->with('9000000002', $code)->andReturnFalse();
        $otp = new CustomerOtpService($provider);
        $agency = random_int(1000, 999999);
        $this->assertFalse($otp->verify($agency, $mobile, $code));
        $this->assertTrue($otp->generate($agency, $mobile)['success']);
        $this->assertFalse($otp->verify($agency + 1, $mobile, $code));
        $this->assertFalse($otp->verify($agency, '9000000002', $code));
        $this->assertFalse($otp->verify($agency, $mobile, '000000'));
        $this->assertTrue($otp->verify($agency, $mobile, $code));
        $this->assertFalse($otp->verify($agency, $mobile, $code));
        $otp->generate($agency, $mobile);
        $this->travel(6)->minutes();
        $this->assertFalse($otp->verify($agency, $mobile, $code));
    }

    public function test_customer_id_cannot_bypass_mobile_and_admin_checks(): void
    {
        $mobile = '9000000001';
        config(['services.customer_test_otp' => ['enabled' => true, 'mobile' => $mobile, 'code' => (string) random_int(100000, 999999)]]);
        $actor = (new User)->forceFill(['id' => 7, 'UserType' => 1, 'active' => 1]);
        Sanctum::actingAs($actor);
        $input = ['test_login' => true, 'GoerOne' => true, 'customer_id' => 2, 'mobile' => $mobile];
        $actor->withAccessToken(new PersonalAccessToken(['name' => 'auth_token']));
        $this->postJson('/api/GoerOne/test-login', $input)->assertForbidden();
        $actor->withAccessToken(new PersonalAccessToken(['name' => 'agency-admin']));
        config(['services.customer_test_otp.enabled' => false]);
        config(['database.default' => 'preview', 'database.connections.preview' => [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]]);
        DB::statement('CREATE TABLE users (id INTEGER, AgencyID INTEGER, UserType INTEGER, active INTEGER, mobile TEXT)');
        DB::statement("INSERT INTO users VALUES (2,7,0,1,'9000000002'),(3,8,0,1,'9000000003'),(4,7,4,1,'9000000004')");
        DB::statement('CREATE TABLE incorporation_details (UserSysId INTEGER, referral_code TEXT, referral_user_id INTEGER)');
        DB::statement("INSERT INTO incorporation_details VALUES (2,'TESTCODE',NULL)");
        DB::statement('CREATE TABLE user_card (user_id INTEGER, status TEXT)');
        DB::statement('CREATE TABLE mst_currency (id INTEGER)');
        DB::statement('CREATE TABLE personal_access_tokens (id INTEGER PRIMARY KEY, tokenable_type, tokenable_id, name, token, abilities, expires_at, created_at, updated_at)');
        $url = '/api/GoerOne/test-login';
        $this->postJson($url, $input)->assertNotFound();
        foreach ([3, 4] as $id) {
            $this->postJson($url, ['mobile' => '900000000'.$id, 'customer_id' => $id] + $input)->assertNotFound();
        }
        $preview = ['mobile' => '9000000002'] + $input;
        $this->postJson($url, $preview)->assertOk()->assertJsonPath('user.id', 2)->assertJsonPath('test_login', true);
        $this->app->instance('env', 'production');
        $this->postJson($url, $preview)->assertForbidden();
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
    }

    public function test_configuration_fails_closed(): void
    {
        $mobile = '9000000001';
        $otp = app(CustomerOtpService::class);
        config(['services.customer_test_otp' => ['enabled' => true, 'mobile' => $mobile, 'code' => 'invalid']]);
        $this->assertFalse($otp->isTestMobile($mobile));
        config(['services.customer_test_otp.code' => (string) random_int(100000, 999999)]);
        $this->assertFalse($otp->isTestMobile('91'.$mobile));
        config(['services.customer_test_otp.enabled' => false]);
        $this->assertFalse($otp->isTestMobile($mobile));
        config(['services.customer_test_otp.enabled' => true]);
        $this->app->instance('env', 'production');
        $this->assertFalse($otp->isTestMobile($mobile));
    }
}
