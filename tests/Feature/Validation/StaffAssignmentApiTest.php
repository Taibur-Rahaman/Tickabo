<?php

namespace Tests\Feature\Validation;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Models\StaffAssignment;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffAssignmentApiTest extends TestCase
{
    use RefreshDatabase;

    private function body($staff, $gate, array $dev, array $extra = []): array
    {
        return ['user_id' => $staff->id, 'gate_id' => $gate->id, 'device_id' => $dev['device']->id] + $extra;
    }

    public function test_organizer_assigns_staff_and_revoke_stops_the_next_scan_then_reassign_works(): void
    {
        $org = $this->organizer();
        [$event, $gate, $type] = $this->publishedEvent($org);
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device(Device::STATUS_APPROVED, $org->id);
        $base = "/api/organizer/events/{$event->id}/staff";

        $id = $this->actingAs($owner, 'sanctum')->postJson($base, $this->body($staff, $gate, $dev, [
            'starts_at' => now()->subHour()->toIso8601String(), 'ends_at' => now()->addHours(8)->toIso8601String(),
        ]))->assertCreated()->assertJsonPath('data.user.id', $staff->id)->assertJsonPath('data.gate.name', 'Gate A')
            ->assertJsonPath('data.status', 'active')->json('data.id');
        $this->assertDatabaseHas('audit_logs', ['action' => 'staff.assigned', 'resource_id' => $id, 'actor_user_id' => $owner->id]);
        $this->actingAs($owner, 'sanctum')->getJson($base)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.device.id', $dev['device']->id);

        [, $c1] = $this->paidTicket($type);
        [, $c2] = $this->paidTicket($type);
        $this->scan($staff, $dev, $event, $gate, $c1)->assertJson(['result' => 'valid']);

        $this->actingAs($owner, 'sanctum')->postJson("{$base}/{$id}/revoke", [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->actingAs($owner, 'sanctum')->postJson("{$base}/{$id}/revoke", ['reason' => 'Shift ended early'])->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->assertDatabaseHas('audit_logs', ['action' => 'staff.revoked', 'resource_id' => $id]);
        $this->scan($staff, $dev, $event, $gate, $c2)->assertForbidden()->assertJson(['reason' => 'no_assignment_for_event']);

        // The revoked row stays visible in the organizer's staff list, marked REVOKED with when it was revoked.
        $this->actingAs($owner, 'sanctum')->getJson($base)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.status', 'revoked');
        $this->assertNotNull($this->actingAs($owner, 'sanctum')->getJson($base)->json('data.0.revoked_at'));

        // Re-assigning reactivates the same (user, event, gate, device) row.
        $this->actingAs($owner, 'sanctum')->postJson($base, $this->body($staff, $gate, $dev))->assertCreated()->assertJsonPath('data.id', $id);
        $this->scan($staff, $dev, $event, $gate, $c2)->assertJson(['result' => 'valid']);
    }

    public function test_assign_validation_rules(): void
    {
        $org = $this->organizer();
        [$event, $gate] = $this->publishedEvent($org);
        [, $foreignGate] = $this->publishedEvent($org);
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $staff = $this->user(Role::STAFF);
        $good = $this->device(Device::STATUS_APPROVED, $org->id);
        $base = "/api/organizer/events/{$event->id}/staff";
        $as = fn (array $body) => $this->actingAs($owner, 'sanctum')->postJson($base, $body);

        $as($this->body($this->user(Role::CUSTOMER), $gate, $good))->assertStatus(422)->assertJsonValidationErrors('user_id');
        $as($this->body($staff, $gate, $this->device(Device::STATUS_PENDING, $org->id)))->assertStatus(422)->assertJsonValidationErrors('device_id');
        $as($this->body($staff, $gate, $this->device(Device::STATUS_REVOKED, $org->id)))->assertStatus(422)->assertJsonValidationErrors('device_id');
        $as($this->body($staff, $gate, $this->device(Device::STATUS_APPROVED, $this->organizer('Other')->id)))->assertStatus(422)->assertJsonValidationErrors('device_id');
        $as($this->body($staff, $foreignGate, $good))->assertStatus(422)->assertJsonValidationErrors('gate_id');
        $as($this->body($staff, $gate, $good, ['starts_at' => now()->addHours(2)->toIso8601String(), 'ends_at' => now()->addHour()->toIso8601String()]))->assertStatus(422);

        $as($this->body($staff, $gate, $good))->assertCreated();
        $as($this->body($staff, $gate, $good))->assertStatus(422); // duplicate active assignment
        $this->assertSame(1, StaffAssignment::query()->count());
    }

    public function test_a_staff_user_can_be_assigned_to_two_different_events(): void
    {
        $org = $this->organizer();
        [$e1, $g1, $t1] = $this->publishedEvent($org);
        [$e2, $g2, $t2] = $this->publishedEvent($org);
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device(Device::STATUS_APPROVED, $org->id);

        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$e1->id}/staff", $this->body($staff, $g1, $dev))->assertCreated();
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$e2->id}/staff", $this->body($staff, $g2, $dev))->assertCreated();

        [, $c1] = $this->paidTicket($t1);
        [, $c2] = $this->paidTicket($t2);
        $this->scan($staff, $dev, $e1, $g1, $c1)->assertJson(['result' => 'valid']);
        $this->scan($staff, $dev, $e2, $g2, $c2)->assertJson(['result' => 'valid']);
    }

    public function test_organizer_a_cannot_list_assign_or_revoke_staff_for_organizer_b(): void
    {
        $orgA = $this->organizer('A');
        $orgB = $this->organizer('B');
        [$eventB, $gateB] = $this->publishedEvent($orgB);
        $staff = $this->user(Role::STAFF);
        $devB = $this->device(Device::STATUS_APPROVED, $orgB->id);
        $assignment = $this->assign($staff, $eventB, $gateB, $devB['device']);
        $a = $this->user(Role::ORGANIZER, $orgA->id);
        $base = "/api/organizer/events/{$eventB->id}/staff";

        $this->actingAs($a, 'sanctum')->getJson($base)->assertForbidden();
        $this->actingAs($a, 'sanctum')->postJson($base, $this->body($staff, $gateB, $devB))->assertForbidden();
        $this->actingAs($a, 'sanctum')->postJson("{$base}/{$assignment->id}/revoke", ['reason' => 'not mine'])->assertForbidden();
        $this->assertSame(3, AuditLog::query()->where('action', 'organizer.access_denied')->where('actor_user_id', $a->id)->count());
        $this->assertSame('active', $assignment->fresh()->status);
    }

    public function test_admin_lists_and_revokes_only_with_platform_grant(): void
    {
        $org = $this->organizer();
        [$event, $gate] = $this->publishedEvent($org);
        $staff = $this->user(Role::STAFF);
        $assignment = $this->assign($staff, $event, $gate, $this->device()['device']);

        $this->actingAs($this->user(Role::ADMIN), 'sanctum')->getJson('/api/admin/staff-assignments')->assertForbidden();
        $this->actingAs($this->user(Role::ORGANIZER, $org->id), 'sanctum')->getJson('/api/admin/staff-assignments')->assertForbidden(); // organizer grant is not platform-wide
        $admin = $this->user(Role::ADMIN, null, ['staff.manage']);

        $this->actingAs($admin, 'sanctum')->getJson("/api/admin/staff-assignments?event={$event->id}&user={$staff->id}")->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/staff-assignments/{$assignment->id}/revoke", ['reason' => 'Device lost'])->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/staff-assignments/{$assignment->id}/revoke", ['reason' => 'again'])->assertStatus(422);

        // The revoked row stays visible in the admin list, marked REVOKED with when it was revoked,
        // and the status filter finds it under revoked but not under active.
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/staff-assignments')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $assignment->id)->assertJsonPath('data.0.status', 'revoked');
        $this->assertNotNull($this->actingAs($admin, 'sanctum')->getJson('/api/admin/staff-assignments')->json('data.0.revoked_at'));
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/staff-assignments?status=revoked')->assertOk()->assertJsonPath('meta.total', 1);
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/staff-assignments?status=active')->assertOk()->assertJsonPath('meta.total', 0);
    }
}
