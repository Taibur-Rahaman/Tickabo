<?php

namespace Tests\Feature\Admin;

use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Services\DeviceService;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeviceKeyUpdateTest extends TestCase
{
    use RefreshDatabase;

    private function keyless(?string $organizerId = null): Device
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        [$device] = app(DeviceService::class)->register('Gate phone', $organizerId, null, $admin);
        app(DeviceService::class)->approve($device, $admin);

        return $device->fresh();
    }

    public function test_non_admins_get_403_and_are_audited(): void
    {
        $org = $this->organizer();
        $device = $this->keyless($org->id);
        $key = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));

        foreach ([$this->user(Role::CUSTOMER), $this->user(Role::STAFF), $this->user(Role::ORGANIZER, $org->id), $this->user(Role::ADMIN), $this->user(Role::ADMIN, null, ['devices.view'])] as $u) {
            $this->actingAs($u, 'sanctum')->patchJson("/api/admin/devices/{$device->id}", ['public_key' => $key])->assertForbidden();
            $this->assertDatabaseHas('audit_logs', ['action' => 'admin.device_update', 'result' => 'denied', 'actor_user_id' => $u->id]);
        }
        $this->assertNull($device->fresh()->public_key);
    }

    public function test_bad_keys_are_rejected_with_422(): void
    {
        $device = $this->keyless();
        $super = $this->user(Role::SUPER_ADMIN);

        foreach ([
            'not base64' => '***not-base64***',
            '31 bytes' => base64_encode(random_bytes(31)),
            '33 bytes' => base64_encode(random_bytes(33)),
            '64-byte secret key' => base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())),
            'empty' => '',
        ] as $label => $bad) {
            $this->actingAs($super, 'sanctum')->patchJson("/api/admin/devices/{$device->id}", ['public_key' => $bad])->assertStatus(422);
        }
        $this->actingAs($super, 'sanctum')->patchJson("/api/admin/devices/{$device->id}", [])->assertStatus(422)->assertJsonValidationErrors('public_key');
        $this->actingAs($super, 'sanctum')->patchJson("/api/admin/devices/{$device->id}", ['public_key' => base64_encode(random_bytes(32)), 'name' => 'x'])->assertStatus(422);
        $this->assertNull($device->fresh()->public_key);
    }

    public function test_valid_key_is_stored_audited_by_fingerprint_and_only_key_and_name_change(): void
    {
        $device = $this->keyless();
        $admin = $this->user(Role::ADMIN, null, ['devices.manage']);
        $key = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));

        $this->actingAs($admin, 'sanctum')->patchJson("/api/admin/devices/{$device->id}", [
            'public_key' => $key, 'name' => 'Gate A Samsung', 'status' => 'pending', 'organizer_id' => (string) Str::uuid(), 'token_hash' => str_repeat('0', 64),
        ])->assertOk()
            ->assertJsonPath('data.has_public_key', true)
            ->assertJsonPath('data.name', 'Gate A Samsung')
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('warning', 'Queued offline events signed with the previous key will fail verification on sync.');

        $fresh = $device->fresh();
        $this->assertSame($key, $fresh->public_key);
        $this->assertSame($device->token_hash, $fresh->token_hash);
        $this->assertNull($fresh->organizer_id);

        $audit = DB::table('audit_logs')->where('action', 'device.key_updated')->where('resource_id', $device->id)->first();
        $this->assertSame($admin->id, $audit->actor_user_id);
        $meta = json_decode($audit->metadata, true);
        $this->assertNull($meta['old_key_fingerprint']);
        $this->assertSame(substr($key, 0, 8), $meta['new_key_fingerprint']);
        $this->assertStringNotContainsString($key, $audit->metadata, 'never the full key in the audit payload');
    }

    public function test_revoked_device_cannot_get_a_new_key(): void
    {
        $device = $this->keyless();
        $super = $this->user(Role::SUPER_ADMIN);
        app(DeviceService::class)->revoke($device, $super, 'lost');

        $this->actingAs($super, 'sanctum')->patchJson("/api/admin/devices/{$device->id}", ['public_key' => base64_encode(random_bytes(32))])->assertStatus(409);
        $this->assertNull($device->fresh()->public_key);
    }

    public function test_after_a_key_change_sync_verifies_against_the_new_key_only(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [$ticket, $raw] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $old = sodium_crypto_sign_keypair();
        $new = sodium_crypto_sign_keypair();
        $admin = $this->user(Role::SUPER_ADMIN);
        [$device, $token] = app(DeviceService::class)->register('Phone', null, base64_encode(sodium_crypto_sign_publickey($old)), $admin);
        app(DeviceService::class)->approve($device, $admin);
        $this->assign($staff, $event, $gate, $device);
        $headers = ['X-Device-Id' => $device->id, 'X-Device-Token' => $token];
        $snap = $this->actingAs($staff, 'sanctum')->getJson("/api/scanner/snapshot?event_id={$event->id}&gate_id={$gate->id}", $headers)->json();
        $snapshotId = json_decode(base64_decode($snap['payload']), true)['snapshot_id'];
        $seq = (int) floor(microtime(true) * 1000);
        $event1 = function (string $sk) use ($event, $gate, $staff, $raw, $device, $snapshotId, &$seq) {
            $e = ['client_event_id' => (string) Str::uuid(), 'event_id' => $event->id, 'gate_id' => $gate->id, 'staff_user_id' => $staff->id,
                'credential_hash' => hash('sha256', $raw), 'local_result' => 'accepted', 'device_sequence' => ++$seq, 'device_occurred_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z')];
            $c = implode("\n", [$e['client_event_id'], $device->id, $snapshotId, $e['event_id'], $e['gate_id'], $e['staff_user_id'], $e['credential_hash'], $e['local_result'], $e['device_sequence'], $e['device_occurred_at']]);
            $e['signature'] = base64_encode(sodium_crypto_sign_detached($c, $sk));

            return $e;
        };
        $signedWithOld = $event1(sodium_crypto_sign_secretkey($old));

        $this->actingAs($admin, 'sanctum')->patchJson("/api/admin/devices/{$device->id}", ['public_key' => base64_encode(sodium_crypto_sign_publickey($new))])->assertOk();

        $sync = fn ($e) => $this->actingAs($staff, 'sanctum')->postJson('/api/scanner/sync', ['client_batch_id' => (string) Str::uuid(), 'snapshot' => ['payload' => $snap['payload'], 'signature' => $snap['signature']], 'events' => [$e]], $headers);
        $sync($signedWithOld)->assertOk()->assertJsonPath('results.0.reason', 'bad_device_signature'); // the documented warning
        $sync($event1(sodium_crypto_sign_secretkey($new)))->assertOk()->assertJsonPath('results.0.outcome', 'accepted');
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);
    }
}
