<?php

namespace Tests\Feature\Scanner;

use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Services\DeviceService;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Validation\Models\ValidationEvent;
use App\Modules\Validation\Services\OfflineSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * THE CONTRACT the PWA's JavaScript must satisfy (docs/OFFLINE_SYNC_SPEC.md section 10).
 * Everything here is done the way public/scanner-assets/core.js does it, step by step, without using the
 * server's own helpers to build what the client sends. If this test breaks, the scanner breaks.
 */
class PwaWireContractTest extends TestCase
{
    use RefreshDatabase;

    /** What the browser does: WebCrypto Ed25519 keypair, raw 32-byte public key exported as standard base64. */
    private function browserDevice(): array
    {
        $kp = sodium_crypto_sign_keypair();
        $admin = $this->user(Role::SUPER_ADMIN);
        [$device, $token] = app(DeviceService::class)->register('Gate phone', null, base64_encode(sodium_crypto_sign_publickey($kp)), $admin);
        app(DeviceService::class)->approve($device, $admin);

        return ['device' => $device->fresh(), 'token' => $token, 'sk' => sodium_crypto_sign_secretkey($kp)];
    }

    /** JS: [..10 fields].join('\n'), no trailing newline. Built literally here, NOT via OfflineSyncService::canonical. */
    private function jsCanonical(array $e, string $deviceId, string $snapshotId): string
    {
        return $e['client_event_id']."\n".$deviceId."\n".$snapshotId."\n".$e['event_id']."\n".$e['gate_id']."\n"
            .$e['staff_user_id']."\n".$e['credential_hash']."\n".$e['local_result']."\n".$e['device_sequence']."\n".$e['device_occurred_at'];
    }

    /** JS: new Date().toISOString() => "2026-11-23T05:00:00.123Z" */
    private function jsIsoNow(): string
    {
        return now()->utc()->format('Y-m-d\TH:i:s.v\Z');
    }

    public function test_offline_event_built_like_the_pwa_is_accepted_and_resubmission_is_deduplicated(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [$ticket, $raw] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->browserDevice();
        $this->assign($staff, $event, $gate, $dev['device']);
        $headers = $this->deviceHeaders($dev);

        // 1. Snapshot: verify against the key PINNED in the page, and require the returned key to match it.
        $pinned = null;
        preg_match('#name="tickabo-snapshot-key" content="([^"]+)"#', $this->withUnencryptedCookie('tickabo_staff_shell', '1')->get('/scanner')->getContent(), $m);
        $pinned = $m[1];
        $snap = $this->actingAs($staff, 'sanctum')->getJson("/api/scanner/snapshot?event_id={$event->id}&gate_id={$gate->id}", $headers)->assertOk()->json();
        $this->assertSame($pinned, $snap['public_key']);
        $payloadBytes = base64_decode($snap['payload'], true);
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($snap['signature'], true), $payloadBytes, base64_decode($pinned, true)));
        $data = json_decode($payloadBytes, true);
        $this->assertSame(1, $data['v']);
        $this->assertSame($dev['device']->id, $data['device_id']);
        $this->assertContains($gate->id, $data['gate_ids']);
        $this->assertLessThanOrEqual(24 * 3600, strtotime($data['expires_at']) - strtotime($data['issued_at']));

        // 2. Offline decision: SHA-256 of the scanned QR, lowercase hex, looked up in the snapshot.
        $hash = hash('sha256', $raw);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        $entry = collect($data['tickets'])->firstWhere('h', $hash);
        $this->assertSame($ticket->public_code, $entry['code']);
        $this->assertFalse($entry['used']);
        // OD-049: entries also carry type_id (a ticket-type UUID, not personal data) so the
        // scanner can enforce the category–gate map offline.
        $this->assertSame(['h', 'code', 'type', 'type_id', 'used'], array_keys($entry), 'snapshot entries carry no personal data');

        // 3. Signed event, exactly as queueEvent() builds it.
        $e = [
            'client_event_id' => (string) Str::uuid(),            // crypto.randomUUID()
            'event_id' => $event->id,
            'gate_id' => $gate->id,
            'staff_user_id' => $staff->id,
            'credential_hash' => $hash,
            'local_result' => 'accepted',
            'device_sequence' => (int) floor(microtime(true) * 1000), // max(prev+1, Date.now())
            'device_occurred_at' => $this->jsIsoNow(),
        ];
        $canonical = $this->jsCanonical($e, $dev['device']->id, $data['snapshot_id']);
        $this->assertStringEndsNotWith("\n", $canonical);
        $this->assertSame(9, substr_count($canonical, "\n"));
        $this->assertSame(OfflineSyncService::canonical($dev['device']->id, $data['snapshot_id'], $e), $canonical, 'documented format == server format');
        $e['signature'] = base64_encode(sodium_crypto_sign_detached($canonical, $dev['sk'])); // btoa() of the raw 64-byte signature

        $body = ['client_batch_id' => (string) Str::uuid(), 'snapshot' => ['payload' => $snap['payload'], 'signature' => $snap['signature']], 'events' => [$e]];
        $this->actingAs($staff, 'sanctum')->postJson('/api/scanner/sync', $body, $headers)->assertOk()
            ->assertJsonPath('status', 'processed')
            ->assertJsonPath('results.0.client_event_id', $e['client_event_id'])
            ->assertJsonPath('results.0.outcome', 'accepted')
            ->assertJsonPath('results.0.result', 'valid');
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);

        // 4. Retry after a lost response: SAME client_batch_id and SAME client_event_id => duplicate, no second row.
        $this->actingAs($staff, 'sanctum')->postJson('/api/scanner/sync', $body, $headers)->assertOk()->assertJsonPath('results.0.outcome', 'duplicate');
        $this->assertSame(1, ValidationEvent::query()->where('client_event_id', $e['client_event_id'])->count());

        // 5. A second offline scan of the same ticket on this device is local already_used and is recorded as such.
        $e2 = array_merge($e, ['client_event_id' => (string) Str::uuid(), 'local_result' => 'already_used', 'device_sequence' => $e['device_sequence'] + 1, 'device_occurred_at' => $this->jsIsoNow()]);
        unset($e2['signature']);
        $e2['signature'] = base64_encode(sodium_crypto_sign_detached($this->jsCanonical($e2, $dev['device']->id, $data['snapshot_id']), $dev['sk']));
        $this->actingAs($staff, 'sanctum')->postJson('/api/scanner/sync', ['client_batch_id' => (string) Str::uuid(), 'snapshot' => $body['snapshot'], 'events' => [$e2]], $headers)
            ->assertOk()->assertJsonPath('results.0.outcome', 'recorded')->assertJsonPath('results.0.result', 'already_used');
    }

    public function test_formatting_mistakes_a_client_could_make_are_rejected_not_silently_accepted(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [$ticket, $raw] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->browserDevice();
        $this->assign($staff, $event, $gate, $dev['device']);
        $headers = $this->deviceHeaders($dev);
        $snap = $this->actingAs($staff, 'sanctum')->getJson("/api/scanner/snapshot?event_id={$event->id}&gate_id={$gate->id}", $headers)->json();
        $snapshotId = json_decode(base64_decode($snap['payload']), true)['snapshot_id'];
        $seq = (int) floor(microtime(true) * 1000);

        $mistakes = [
            'trailing newline' => fn ($c) => $c."\n",
            'fields reordered' => fn ($c) => implode("\n", array_reverse(explode("\n", $c))),
            'CRLF line endings' => fn ($c) => str_replace("\n", "\r\n", $c),
        ];
        foreach ($mistakes as $label => $mangle) {
            $e = ['client_event_id' => (string) Str::uuid(), 'event_id' => $event->id, 'gate_id' => $gate->id, 'staff_user_id' => $staff->id,
                'credential_hash' => hash('sha256', $raw), 'local_result' => 'accepted', 'device_sequence' => ++$seq, 'device_occurred_at' => $this->jsIsoNow()];
            $e['signature'] = base64_encode(sodium_crypto_sign_detached($mangle($this->jsCanonical($e, $dev['device']->id, $snapshotId)), $dev['sk']));
            $this->actingAs($staff, 'sanctum')->postJson('/api/scanner/sync', ['client_batch_id' => (string) Str::uuid(), 'snapshot' => ['payload' => $snap['payload'], 'signature' => $snap['signature']], 'events' => [$e]], $headers)
                ->assertOk()->assertJsonPath('results.0.outcome', 'rejected')->assertJsonPath('results.0.reason', 'bad_device_signature');
        }
        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status);
    }

    public function test_revoked_device_gets_quarantined_status_which_the_pwa_treats_as_stop(): void
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [$ticket, $raw] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->browserDevice();
        $this->assign($staff, $event, $gate, $dev['device']);
        $headers = $this->deviceHeaders($dev);
        $snap = $this->actingAs($staff, 'sanctum')->getJson("/api/scanner/snapshot?event_id={$event->id}&gate_id={$gate->id}", $headers)->json();
        $snapshotId = json_decode(base64_decode($snap['payload']), true)['snapshot_id'];
        app(DeviceService::class)->revoke($dev['device'], $this->user(Role::SUPER_ADMIN), 'lost');

        // Online scan / snapshot: 403 with device_status=revoked (app.js handleAuthFailure -> lockRevoked).
        $this->actingAs($staff, 'sanctum')->postJson('/api/scanner/scan', ['event_id' => $event->id, 'gate_id' => $gate->id, 'credential' => $raw, 'client_event_id' => (string) Str::uuid()], $headers)
            ->assertForbidden()->assertJson(['device_status' => Device::STATUS_REVOKED]);

        // Queued evidence still uploads, comes back quarantined, consumes nothing.
        $e = ['client_event_id' => (string) Str::uuid(), 'event_id' => $event->id, 'gate_id' => $gate->id, 'staff_user_id' => $staff->id,
            'credential_hash' => hash('sha256', $raw), 'local_result' => 'accepted', 'device_sequence' => (int) floor(microtime(true) * 1000), 'device_occurred_at' => $this->jsIsoNow()];
        $e['signature'] = base64_encode(sodium_crypto_sign_detached($this->jsCanonical($e, $dev['device']->id, $snapshotId), $dev['sk']));
        $this->actingAs($staff, 'sanctum')->postJson('/api/scanner/sync', ['client_batch_id' => (string) Str::uuid(), 'snapshot' => ['payload' => $snap['payload'], 'signature' => $snap['signature']], 'events' => [$e]], $headers)
            ->assertOk()->assertJsonPath('status', 'quarantined')->assertJsonPath('results.0.outcome', 'quarantined');
        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status);
    }
}
