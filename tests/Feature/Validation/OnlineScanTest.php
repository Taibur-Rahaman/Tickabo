<?php

namespace Tests\Feature\Validation;

use App\Modules\Identity\Models\Role;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Validation\Models\ValidationEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class OnlineScanTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_scan_wins_and_second_online_scan_of_same_ticket_is_rejected(): void
    {
        [$event, $gateA, $type, $gateB] = $this->publishedEvent();
        [$ticket, $credential] = $this->paidTicket($type);
        $staff1 = $this->user(Role::STAFF);
        $staff2 = $this->user(Role::STAFF);
        $dev1 = $this->device();
        $dev2 = $this->device();
        $this->assign($staff1, $event, $gateA, $dev1['device']);
        $this->assign($staff2, $event, $gateB, $dev2['device']);

        $this->scan($staff1, $dev1, $event, $gateA, $credential)
            ->assertOk()->assertJson(['result' => 'valid', 'entry_allowed' => true]);

        // Same QR at a different gate, different staff, different device.
        $second = $this->scan($staff2, $dev2, $event, $gateB, $credential)
            ->assertOk()->assertJson(['result' => 'already_used', 'entry_allowed' => false]);

        // The rejection tells gate B when/where/who let the ticket in.
        $second->assertJsonPath('first_valid_scan.gate.name', 'Gate A')
            ->assertJsonPath('first_valid_scan.staff.id', $staff1->id)
            ->assertJsonPath('first_valid_scan.device.id', $dev1['device']->id);

        // Both scans are kept, each with its own time; only one is authoritative.
        $history = $second->json('ticket_scan_history');
        $this->assertCount(2, $history);
        $this->assertSame(['valid', 'already_used'], array_column($history, 'result'));
        $this->assertNotEmpty($history[0]['scanned_at']);
        $this->assertNotEmpty($history[1]['scanned_at']);
        $this->assertSame(1, ValidationEvent::query()->where('authoritative_ticket_id', $ticket->id)->count());
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);
    }

    public function test_database_refuses_a_second_authoritative_consumption_even_if_code_tried(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [$ticket, $credential] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);
        $this->scan($staff, $dev, $event, $gate, $credential)->assertJson(['result' => 'valid']);

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::table('validation_events')->insert([
            'id' => (string) Str::uuid7(), 'client_event_id' => (string) Str::uuid(), 'event_id' => $event->id, 'gate_id' => $gate->id,
            'device_id' => $dev['device']->id, 'staff_user_id' => $staff->id, 'ticket_id' => $ticket->id, 'mode' => 'online',
            'result' => 'valid', 'authoritative_ticket_id' => $ticket->id, 'reconciliation_status' => 'authoritative',
            'needs_review' => false, 'server_received_at' => now(),
        ]);
    }

    public function test_retrying_the_same_scan_request_is_idempotent(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [, $credential] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);
        $cid = (string) Str::uuid();

        $this->scan($staff, $dev, $event, $gate, $credential, $cid)->assertJson(['result' => 'valid']);
        // Network glitch: scanner resends the same request. It must get "valid" again, not "already used".
        $this->scan($staff, $dev, $event, $gate, $credential, $cid)->assertJson(['result' => 'valid', 'replayed' => true]);
        $this->assertSame(1, ValidationEvent::query()->where('client_event_id', $cid)->count());
    }

    public function test_public_ticket_code_is_not_a_credential(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [$ticket] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);

        $this->scan($staff, $dev, $event, $gate, $ticket->public_code)->assertJson(['result' => 'invalid', 'entry_allowed' => false]);
        $this->scan($staff, $dev, $event, $gate, $ticket->id)->assertJson(['result' => 'invalid']);
        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status);
    }

    public function test_wrong_event_unknown_rotated_and_refunded_credentials_are_rejected(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [, , $otherType] = $this->publishedEvent();
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);

        [, $otherCred] = $this->paidTicket($otherType);
        $this->scan($staff, $dev, $event, $gate, $otherCred)->assertJson(['result' => 'wrong_event']);

        $this->scan($staff, $dev, $event, $gate, str_repeat('A', 43))->assertJson(['result' => 'invalid']);

        [$ticket, $oldCred] = $this->paidTicket($type);
        app(\App\Modules\Tickets\Services\CredentialService::class)->rotate($ticket);
        $this->scan($staff, $dev, $event, $gate, $oldCred)->assertJson(['result' => 'invalid']);

        [$refunded, $refundedCred] = $this->paidTicket($type);
        $refunded->forceFill(['status' => Ticket::STATUS_REFUNDED])->save();
        $this->scan($staff, $dev, $event, $gate, $refundedCred)->assertJson(['result' => 'ticket_not_active', 'entry_allowed' => false]);
    }

    public function test_raw_credential_is_never_stored(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [$ticket, $credential] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);
        $this->scan($staff, $dev, $event, $gate, $credential);

        foreach (['ticket_credentials', 'tickets', 'validation_events', 'audit_logs'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString($credential, json_encode($row), "Raw credential found in {$table}");
            }
        }
        $this->assertDatabaseHas('ticket_credentials', ['ticket_id' => $ticket->id, 'credential_hash' => hash('sha256', $credential), 'status' => 'active']);
    }
}
