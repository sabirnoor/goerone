<?php

namespace Tests\Unit;

use App\Exceptions\VoucherException;
use App\Http\Controllers\API\ServiceMasterController;
use App\Models\User;
use App\Models\CustomerVoucher;
use Illuminate\Http\Request;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\DatabasePresenceVerifier;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;
use App\Models\ServiceMaster;
use App\Models\Store;
use App\Models\StorePayment;
use App\Models\VoucherOrderItem;
use App\Services\Voucher\ServiceBillRule;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\TestCase;

class ServiceBillRuleTest extends TestCase
{
    private Manager $db;
    private CustomerVoucher $voucher;

    protected function setUp(): void
    {
        $this->db = new Manager();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);
        $this->db->bootEloquent();
        $container = $this->db->getContainer();
        $container->instance('db', $this->db->getDatabaseManager());
        $container->instance('db.schema', $this->db->getConnection()->getSchemaBuilder());
        Facade::setFacadeApplication($container);
        // SQLite fixture mirrors the service master section in script.txt.
        Schema::create('service_masters', function (Blueprint $t) {
            $t->id();
            $t->integer('AgencyID');
            $t->string('service_name');
            $t->string('service_code');
            $t->boolean('status')->default(true);
            $t->integer('created_by');
            $t->integer('updated_by');
            $t->timestamps();
            $t->unique(['AgencyID', 'service_code']);
            $t->unique(['AgencyID', 'service_name']);
        });
        Schema::create('vouchers', function (Blueprint $t) {
            $t->id();
            $t->integer('AgencyID');
            $t->integer('store_id');
        });
        Schema::create('store_payments', function (Blueprint $t) {
            $t->id();
            foreach (['AgencyID', 'store_id', 'customer_id', 'amount'] as $key) {
                $t->integer($key);
            }
            $t->string('reference');
            $t->string('status');
            $t->timestamp('expires_at');
            $t->timestamps();
        });
        $this->db->getConnection()->table('vouchers')->insert(['AgencyID' => 2, 'store_id' => 3]);
        foreach (['vouchers', 'store_payments'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->foreignId('service_id')->nullable()->constrained('service_masters'));
        }
        foreach (['Flight', 'Hotel'] as $name) {
            ServiceMaster::create(['AgencyID' => 2, 'service_name' => $name, 'service_code' => strtoupper($name),
                'created_by' => 2, 'updated_by' => 2]);
        }
        StorePayment::create(['AgencyID' => 2, 'store_id' => 3, 'customer_id' => 4, 'amount' => 500,
            'reference' => 'B1', 'status' => 'initiated', 'service_id' => 1, 'expires_at' => now()->addMinutes(5)]);
        $this->voucher = new CustomerVoucher(['customer_id' => 4, 'AgencyID' => 2]);
        $this->voucher->setRelation('voucher', null);
        $this->voucher->setRelation('orderItem', new VoucherOrderItem(['voucher_snapshot' => ['service_id' => 1]]));
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        StorePayment::unsetConnectionResolver();
    }

    public function test_admin_catalog_and_store_access_are_agency_scoped(): void
    {
        $controller = new ServiceMasterController();
        $admin = new User();
        $admin->id = 2;
        $admin->UserType = 1;
        $request = new class extends Request {
            public Factory $factory;

            public function validate(array $rules): array
            {
                return $this->factory->make($this->all(), $rules)->validate();
            }
        };
        $request->factory = new Factory(new Translator(new ArrayLoader(), 'en'));
        $request->factory->setPresenceVerifier(new DatabasePresenceVerifier($this->db->getDatabaseManager()));
        $request->setUserResolver(fn () => $admin);
        $request->merge(['service_name' => 'Holiday']);
        $service = $controller->save($request);
        $this->assertSame('HOLIDAY', $service->service_code);
        $this->assertCount(3, $controller->index($request));
        $request->merge(['id' => $service->id, 'service_name' => 'Holiday packages', 'service_code' => 'OVERRIDE']);
        $this->assertSame('Holiday packages', $controller->save($request)->service_name);
        $this->assertSame('HOLIDAY', $service->refresh()->service_code);
        $request->merge(['status' => false]);
        $controller->status($request);
        $store = new Store();
        $store->AgencyID = 2;
        $request->setUserResolver(fn () => $store);
        $this->assertCount(2, $controller->active($request));
        $store->AgencyID = 8;
        $this->assertCount(0, $controller->active($request));
        $request->setUserResolver(fn () => $admin);
        $request->replace(['service_name' => 'Flight!', 'service_code' => 'OVERRIDE']);
        $this->assertSame('FLIGHT_2', $controller->save($request)->service_code);
        $this->assertSame('AIR_TRAVEL', ServiceMaster::generateCode(2, 'Air Travel'));
        $this->assertSame('FLIGHT', ServiceMaster::generateCode(9, 'Flight'));
        $this->assertSame(40, strlen(ServiceMaster::generateCode(2, str_repeat('a', 80))));
        $request->replace(['service_name' => 'Flight']);
        $this->expectException(ValidationException::class);
        $controller->save($request);
    }

    public function test_matching_bill_and_general_vouchers(): void
    {
        ServiceBillRule::check($this->voucher, 4, 3, 'B1', 500, true);
        $this->voucher->orderItem->voucher_snapshot = [];
        ServiceBillRule::check($this->voucher, 4, 3, null);
        ServiceBillRule::check($this->voucher, 4, 3, 'B1');
        $this->voucher->setRelation('orderItem', null);
        ServiceBillRule::check($this->voucher, 4, 3, null);
        $this->assertNull($this->db->getConnection()->table('vouchers')->first()->service_id);
    }

    public function test_invalid_service_bills_are_rejected(): void
    {
        foreach ([[4, 3, null, 500], [4, 3, 'other', 500], [5, 3, 'B1', 500], [4, 8, 'B1', 500], [4, 3, 'B1', 501]] as $args) {
            try {
                ServiceBillRule::check($this->voucher, ...$args);
                $this->fail('Expected bill rejection');
            } catch (VoucherException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
        $bill = StorePayment::first();
        foreach (['amount' => 499.50, 'service_id' => 2, 'customer_id' => 9, 'AgencyID' => 7, 'status' => 'success', 'expires_at' => now()->subMinute()] as $key => $value) {
            $original = $bill->$key;
            $bill->update([$key => $value]);
            try {
                ServiceBillRule::check($this->voucher, 4, 3, 'B1', 500, true);
                $this->fail('Expected rejection for '.$key);
            } catch (VoucherException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
            $bill->update([$key => $original]);
        }
        $bill->update(['service_id' => null]);
        $this->expectException(VoucherException::class);
        ServiceBillRule::check($this->voucher, 4, 3, 'B1');
    }

    public function test_retired_services_remain_available_only_for_existing_store_vouchers(): void
    {
        $store = new Store();
        $store->id = 3;
        $store->AgencyID = 2;
        ServiceMaster::query()->update(['status' => false]);
        $this->db->getConnection()->table('vouchers')->update(['service_id' => 1]);
        $this->assertSame([1], ServiceMaster::billOptions($store)->pluck('id')->all());
        $store->id = 4;
        $this->assertSame([], ServiceMaster::billOptions($store)->pluck('id')->all());
    }
}
