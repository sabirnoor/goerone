<?php

namespace Tests\Feature;

use App\Models\SupportTicket;
use App\Services\Support\TicketWorkflow;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SupportMonitorSlaTest extends TestCase
{
    public function test_monitor_only_closes_due_resolutions_once_as_system(): void
    {
        config(['database.default' => 'sla', 'database.connections.sla' => [
            'driver' => 'sqlite', 'database' => ':memory:',
        ]]);
        DB::unprepared('
            CREATE TABLE support_tickets (
                id INTEGER PRIMARY KEY, AgencyID INTEGER, ticket_no, priority, status, resolved_at,
                resolution_details, requires_admin_approval, approved_by, closed_at, updated_at,
                sla_warned_at, sla_breached_at, resolution_due_at, first_response_at,
                first_response_due_at, escalation_due_at
            );
            CREATE TABLE support_sla_rules (AgencyID INTEGER, priority, auto_close_days, is_active);
            CREATE TABLE support_ticket_history (
                id INTEGER PRIMARY KEY, AgencyID, UserSysId, ticket_id, action, old_value,
                new_value, actor_type, actor_id, remarks
            );
        ');
        DB::table('support_sla_rules')->insert([
            ['AgencyID' => 1, 'priority' => 'high', 'auto_close_days' => 2, 'is_active' => 1],
            ['AgencyID' => 2, 'priority' => 'high', 'auto_close_days' => 2, 'is_active' => 0],
        ]);
        foreach ([
            1 => [],
            2 => ['resolved_at' => now()],
            3 => ['AgencyID' => 2],
            4 => ['requires_admin_approval' => 1],
            5 => ['resolution_details' => ''],
            6 => [],
        ] as $id => $changes) {
            DB::table('support_tickets')->insert($changes + [
                'id' => $id, 'ticket_no' => "TEST-$id", 'AgencyID' => 1, 'priority' => 'high',
                'status' => 'resolved', 'resolved_at' => now()->subDays(3), 'resolution_details' => 'Fixed',
            ]);
        }

        // Keep after-commit notifications out of this isolated command test.
        DB::beginTransaction();
        try {
            $candidate = SupportTicket::findOrFail(6);
            SupportTicket::whereKey(6)->update(['status' => 'reopened']);
            TicketWorkflow::autoCloseIfDue($candidate);
            $this->artisan('support:monitor-sla')
                ->expectsOutputToContain('TEST-4: This ticket needs admin approval')
                ->expectsOutputToContain('TEST-5: Resolution details are missing')
                ->assertSuccessful();
            $this->artisan('support:monitor-sla')->assertSuccessful();
            $this->assertSame(['closed', 'resolved', 'resolved', 'resolved', 'resolved', 'reopened'],
                SupportTicket::orderBy('id')->pluck('status')->all());
            $this->assertNotNull(SupportTicket::findOrFail(1)->closed_at);
            $this->assertDatabaseCount('support_ticket_history', 1);
            $this->assertDatabaseHas('support_ticket_history', [
                'ticket_id' => 1, 'actor_type' => 'system', 'actor_id' => null, 'new_value' => 'closed',
            ]);
        } finally {
            DB::rollBack();
        }
    }
}
