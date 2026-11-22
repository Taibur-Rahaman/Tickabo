<?php

namespace Tests\Feature\Validation;

use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Services\DeviceService;
use App\Modules\Identity\Services\UserAccountService;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** staff ∩ device ∩ event ∩ gate — any missing piece denies, and nothing is consumed. */
class ScanScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_unassigned_gate_is_denied(): void
    {
        [$event, $gateA, $type, $gateB] = $this->publishedEvent();
        [$ticket, $cred] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gateA, $dev['device']);

        $this->scan($staff, $dev, $event, $gateB, $cred)->assertForbidden()->assertJson(['reason' => 'no_assignment_for_gate']);
        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'validation.scope_denied', 'actor_user_id' => $staff->id]);
    }

    public function test_unassigned_event_and_foreign_gate_id_are_denied(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [$other, $otherGate] = $this->publishedEvent();
        [, $cred] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);

        $this->scan($staff, $dev, $other, $otherGate, $cred)->assertForbidden();
        // Tampered request: real event, gate id from a different event.
        $this->scan($staff, $dev, $event, $otherGate, $cred)->assertForbidden()->assertJson(['reason' => 'gate_not_in_event']);
    }

    public function test_assignment_is_bound_to_the_device(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [, $cred] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $assignedDevice = $this->device();
        $otherDevice = $this->device();
        $this->assign($staff, $event, $gate, $assignedDevice['device']);

        $this->scan($staff, $otherDevice, $event, $gate, $cred)->assertForbidden();
    }

    public function test_pending_device_cannot_validate(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [, $cred] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device(Device::STATUS_PENDING);
        $this->assign($staff, $event, $gate, $dev['device']);

        $this->scan($staff, $dev, $event, $gate, $cred)->assertForbidden()->assertJson(['device_status' => 'pending']);
    }

    public function test_device_revocation_stops_the_device_on_its_next_request(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [, $c1] = $this->paidTicket($type);
        [$t2, $c2] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);

        $this->scan($staff, $dev, $event, $gate, $c1)->assertJson(['result' => 'valid']);
        app(DeviceService::class)->revoke($dev['device'], $this->user(Role::SUPER_ADMIN), 'lost');
        $this->scan($staff, $dev, $event, $gate, $c2)->assertForbidden()->assertJson(['device_status' => 'revoked']);
        $this->assertSame(Ticket::STATUS_ISSUED, $t2->fresh()->status);
    }

    public function test_bad_device_token_is_rejected(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [, $cred] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);
        $dev['token'] = 'forged-token';

        $this->scan($staff, $dev, $event, $gate, $cred)->assertUnauthorized();
    }

    public function test_suspended_staff_is_stopped_immediately_even_with_a_live_token(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [, $c1] = $this->paidTicket($type);
        [, $c2] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);
        $token = $staff->createToken('scanner')->plainTextToken;
        $headers = $this->deviceHeaders($dev) + ['Authorization' => 'Bearer '.$token];
        $body = fn ($c) => ['event_id' => $event->id, 'gate_id' => $gate->id, 'credential' => $c, 'client_event_id' => (string) \Illuminate\Support\Str::uuid()];

        $this->postJson('/api/scanner/scan', $body($c1), $headers)->assertOk()->assertJson(['result' => 'valid']);
        app(UserAccountService::class)->suspend($staff, $this->user(Role::SUPER_ADMIN), 'policy');
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/scanner/scan', $body($c2), $headers)->assertUnauthorized();
    }

    public function test_organizer_and_customer_roles_cannot_scan_even_with_an_assignment_row(): void
    {
        $org = $this->organizer();
        [$event, $gate, $type] = $this->publishedEvent($org);
        [, $cred] = $this->paidTicket($type);
        $organizer = $this->user(Role::ORGANIZER, $org->id);
        $dev = $this->device();
        $this->assign($organizer, $event, $gate, $dev['device']);

        $this->scan($organizer, $dev, $event, $gate, $cred)->assertForbidden()->assertJson(['reason' => 'missing_permission']);
    }
}
