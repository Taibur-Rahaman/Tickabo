<?php

namespace Tests\Feature\Events;

use App\Modules\Events\Models\Gate;
use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GateManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_gate_crud_with_unique_names_per_event(): void
    {
        $org = $this->organizer();
        [$event] = $this->publishedEvent($org); // has Gate A and Gate B
        [$other] = $this->publishedEvent($org);
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $base = "/api/organizer/events/{$event->id}/gates";

        $this->actingAs($owner, 'sanctum')->getJson($base)->assertOk()->assertJsonCount(2, 'data');
        $this->actingAs($owner, 'sanctum')->postJson($base, ['name' => 'Gate A'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->actingAs($owner, 'sanctum')->postJson($base, [])->assertStatus(422);
        $id = $this->actingAs($owner, 'sanctum')->postJson($base, ['name' => 'VIP Gate'])->assertCreated()->json('data.id');
        // The same name on a different event is fine.
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$other->id}/gates", ['name' => 'VIP Gate'])->assertCreated();

        $this->actingAs($owner, 'sanctum')->patchJson("{$base}/{$id}", ['name' => 'Gate B'])->assertStatus(422);
        $this->actingAs($owner, 'sanctum')->patchJson("{$base}/{$id}", ['name' => 'VIP Entrance'])->assertOk()->assertJsonPath('data.name', 'VIP Entrance');
        $this->assertDatabaseHas('audit_logs', ['action' => 'gate.created', 'resource_id' => $id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'gate.updated', 'resource_id' => $id]);

        // An unused gate can be deleted.
        $this->actingAs($owner, 'sanctum')->deleteJson("{$base}/{$id}")->assertOk();
        $this->assertNull(Gate::find($id));
        $this->assertDatabaseHas('audit_logs', ['action' => 'gate.deleted', 'resource_id' => $id]);
    }

    public function test_gate_with_scans_or_assignments_cannot_be_deleted_but_can_be_deactivated(): void
    {
        $org = $this->organizer();
        [$event, $gateA, $type, $gateB] = $this->publishedEvent($org);
        [, $cred] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gateA, $dev['device']);
        $this->scan($staff, $dev, $event, $gateA, $cred)->assertJson(['result' => 'valid']);
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $base = "/api/organizer/events/{$event->id}/gates";

        $this->actingAs($owner, 'sanctum')->deleteJson("{$base}/{$gateA->id}")->assertStatus(422);
        $this->assertNotNull(Gate::find($gateA->id));

        $this->actingAs($owner, 'sanctum')->postJson("{$base}/{$gateA->id}/deactivate")->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->assertDatabaseHas('audit_logs', ['action' => 'gate.deactivated', 'resource_id' => $gateA->id]);

        // A deactivated gate stops validating (Task 1 scan scope already requires an active gate).
        [, $cred2] = $this->paidTicket($type);
        $this->scan($staff, $dev, $event, $gateA, $cred2)->assertForbidden()->assertJson(['reason' => 'gate_closed']);

        // Assignment alone (no scans yet) also blocks deletion.
        $this->assign($this->user(Role::STAFF), $event, $gateB, $this->device()['device']);
        $this->actingAs($owner, 'sanctum')->deleteJson("{$base}/{$gateB->id}")->assertStatus(422);
    }
}
