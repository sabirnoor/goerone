<?php

namespace Tests\Feature;

use App\Models\NotificationMaster;
use App\Models\Store;
use App\Services\NotifyMasterBellIcon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StoreCashbackNotificationTest extends TestCase
{
    public function test_legacy_configuration_and_saved_messages_never_show_the_amount_or_placeholder(): void
    {
        config([
            'database.default' => 'notifications_fixture',
            'database.connections.notifications_fixture' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'notification_master.types.cashback_pending.message' => '₹{cashback} cashback for {customer} (Ref {ref}) is pending approval.',
        ]);
        DB::statement('CREATE TABLE notification_master (
            id INTEGER PRIMARY KEY, AgencyID INTEGER, recipient_type TEXT, recipient_id INTEGER,
            type TEXT, title TEXT, message TEXT, data TEXT, action_url TEXT, dedupe_key TEXT UNIQUE,
            read_at TEXT, created_at TEXT, updated_at TEXT
        )');
        $bell = app(NotifyMasterBellIcon::class);
        $payload = ['customer' => 'Sample', 'ref' => 'BILL123', 'cashback' => '45.67'];
        $expected = 'Cashback for Sample (Ref BILL123) is pending approval.';
        $new = $bell->send('cashback_pending', 'store', 5, 1, $payload, 'test-1', false);
        $this->assertSame($expected, $new->message);
        $this->assertArrayNotHasKey('cashback', $new->data);

        $old = NotificationMaster::create([
            'recipient_type' => 'store', 'recipient_id' => 5, 'AgencyID' => 1,
            'type' => 'cashback_pending', 'data' => $payload,
            'message' => '₹45.67 cashback for Sample (Ref BILL123) is pending approval.',
        ]);
        $store = (new Store)->forceFill(['id' => 5, 'AgencyID' => 1]);
        $feed = $bell->list($store);
        $this->assertSame([$expected, $expected], $feed->pluck('message')->all());
        $this->assertStringNotContainsString('45.67', $feed->toJson());

        // The push delivery path reloads the original row and invokes this redactor.
        $bell->redactStoreCashback($old);
        $this->assertSame($expected, $old->message);
        $this->assertArrayNotHasKey('cashback', $old->data);
        $old->data = [];
        $bell->redactStoreCashback($old);
        $this->assertSame('Cashback is pending approval.', $old->message);
        $this->assertNull($bell->send('cashback_released', 'store', 5, 1, [], null, false));
        $customer = $bell->send('cashback_pending', 'customer', 8, 1, $payload, 'test-2', false);
        $this->assertStringContainsString('45.67', $customer->message);
    }
}
