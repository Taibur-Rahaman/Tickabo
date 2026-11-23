<?php

namespace Tests\Feature\Admin;

use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DeviceAdminTest extends TestCase
{
    use RefreshDatabase;

    private function as(User $user): static
    {
        $this->app->forgetScopedInstances();

        return $this->actingAs($user, 'sanctum');
    }

    public function test_organizer_registers_device_for_own_organizer_only(): void
    {
        $orgA = $this->organizer('A');
        $orgB = $this->organizer('B');
        $organizerA = $this->user(Role::ORGANIZER, $orgA->id);

        $res = $this->as($organizerA)->postJson('/api/admin/devices', ['name' => 'Gate A phone', 'organizer_id' => $orgA->id])
            ->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.organizer_id', $orgA->id);
        $token = $res->json('device_token');
        $this->assertNotEmpty($token);

        // Token is stored only as a hash and never logged.
        $device = Device::query()->findOrFail($res->json('data.id'));
        $this->assertSame(hash('sha256', $token), $device->token_hash);
        foreach (DB::table('audit_logs')->get() as $row) {
            $this->assertStringNotContainsString($token, json_encode($row));
        }
        // And never shown again.
        $list = $this->as($organizerA)->getJson('/api/admin/devices')->assertOk();
        $this->assertStringNotContainsString($token, $list->getContent());
        $this->assertStringNotContainsString($device->token_hash, $list->getContent());

        $this->as($organizerA)->postJson('/api/admin/devices', ['name' => 'Sneaky', 'organizer_id' => $orgB->id])->assertForbidden();
        $this->as($organizerA)->postJson('/api/admin/devices', ['name' => 'Platform device'])->assertForbidden();
        $this->assertSame(1, Device::query()->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.device_register', 'result' => 'denied', 'actor_user_id' => $organizerA->id]);
    }

    public function test_organizer_cannot_approve_and_cannot_see_other_organizers_devices(): void
    {
        $orgA = $this->organizer('A');
        $orgB = $this->organizer('B');
        $organizerA = $this->user(Role::ORGANIZER, $orgA->id);
        $organizerB = $this->user(Role::ORGANIZER, $orgB->id);
        $idA = $this->as($organizerA)->postJson('/api/admin/devices', ['name' => 'A1', 'organizer_id' => $orgA->id])->json('data.id');

        $this->as($organizerA)->postJson("/api/admin/devices/{$idA}/approve")->assertForbidden();
        $this->assertSame('pending', Device::find($idA)->status);

        $this->as($organizerB)->postJson("/api/admin/devices/{$idA}/approve")->assertNotFound();
        $this->as($organizerB)->postJson("/api/admin/devices/{$idA}/revoke", ['reason' => 'mine now'])->assertNotFound();
        $this->assertSame([], $this->as($organizerB)->getJson('/api/admin/devices')->json('data'));
        $this->as($this->user(Role::CUSTOMER))->getJson('/api/admin/devices')->assertForbidden();
    }

    public function test_full_lifecycle_admin_approves_revoked_device_cannot_scan_or_be_reapproved(): void
    {
        $org = $this->organizer();
        [$event, $gate, $type] = $this->publishedEvent($org);
        [$ticket, $cred] = $this->paidTicket($type);
        $organizer = $this->user(Role::ORGANIZER, $org->id);
        $admin = $this->user(Role::ADMIN, null, ['devices.manage']);
        $staff = $this->user(Role::STAFF);

        $reg = $this->as($organizer)->postJson('/api/admin/devices', ['name' => 'Gate A', 'organizer_id' => $org->id])->assertCreated();
        $device = Device::query()->findOrFail($reg->json('data.id'));
        $this->assign($staff, $event, $gate, $device);
        $dev = ['device' => $device, 'token' => $reg->json('device_token')];

        $this->scan($staff, $dev, $event, $gate, $cred)->assertForbidden(); // pending

        $this->as($admin)->postJson("/api/admin/devices/{$device->id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertDatabaseHas('audit_logs', ['action' => 'device.approved', 'actor_user_id' => $admin->id, 'resource_id' => $device->id]);
        $this->scan($staff, $dev, $event, $gate, $cred)->assertOk()->assertJson(['result' => 'valid']);

        $this->as($admin)->postJson("/api/admin/devices/{$device->id}/revoke", [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->as($admin)->postJson("/api/admin/devices/{$device->id}/revoke", ['reason' => 'Phone lost at Gate A'])->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->assertDatabaseHas('audit_logs', ['action' => 'device.revoked', 'actor_user_id' => $admin->id, 'resource_id' => $device->id]);

        [, $cred2] = $this->paidTicket($type);
        $this->scan($staff, $dev, $event, $gate, $cred2)->assertForbidden()->assertJson(['device_status' => 'revoked']);

        $super = $this->user(Role::SUPER_ADMIN);
        $this->as($super)->postJson("/api/admin/devices/{$device->id}/approve")->assertStatus(409);
        $this->as($admin)->postJson("/api/admin/devices/{$device->id}/approve")->assertStatus(409);
        $this->assertSame('revoked', $device->fresh()->status);
        $this->as($admin)->postJson("/api/admin/devices/{$device->id}/revoke", ['reason' => 'again'])->assertStatus(409);
    }

    public function test_admin_without_devices_manage_grant_cannot_approve_or_revoke(): void
    {
        $org = $this->organizer();
        $organizer = $this->user(Role::ORGANIZER, $org->id);
        $id = $this->as($organizer)->postJson('/api/admin/devices', ['name' => 'Gate X', 'organizer_id' => $org->id])->json('data.id');
        $viewer = $this->user(Role::ADMIN, null, ['devices.view']);
        $bare = $this->user(Role::ADMIN);

        $this->as($viewer)->getJson('/api/admin/devices')->assertOk()->assertJsonCount(1, 'data');
        $this->as($viewer)->postJson("/api/admin/devices/{$id}/approve")->assertForbidden();
        $this->as($bare)->postJson("/api/admin/devices/{$id}/approve")->assertNotFound();
        $this->as($bare)->getJson('/api/admin/devices')->assertForbidden();
        $this->assertSame('pending', Device::find($id)->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.device_approve', 'result' => 'denied', 'actor_user_id' => $viewer->id]);
    }

    public function test_invalid_public_key_is_rejected(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $this->as($super)->postJson('/api/admin/devices', ['name' => 'Bad key', 'public_key' => 'not-a-key'])->assertStatus(422);
        $this->as($super)->postJson('/api/admin/devices', ['name' => 'Good key', 'public_key' => base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()))])
            ->assertCreated()->assertJsonPath('data.has_public_key', true);
    }
}
