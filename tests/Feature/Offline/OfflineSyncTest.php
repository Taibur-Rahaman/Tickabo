<?php

namespace Tests\Feature\Offline;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\DeviceService;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Validation\Models\ValidationEvent;
use App\Modules\Validation\Services\OfflineSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineSyncTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function snapshotFor(User $staff, array $dev, Event $event, Gate $gate): array
    {
        return $this->actingAs($staff, 'sanctum')
            ->getJson("/api/scanner/snapshot?event_id={$event->id}&gate_id={$gate->id}", $this->deviceHeaders($dev))
            ->assertOk()->json();
    }

    private function offlineEvent(array $dev, array $snapshot, User $staff, Event $event, Gate $gate, string $credential, string $local = 'accepted', ?string $at = null): array
    {
        $snapshotId = json_decode(base64_decode($snapshot['payload']), true)['snapshot_id'];
        $e = [
            'client_event_id' => (string) Str::uuid(),
            'event_id' => $event->id,
            'gate_id' => $gate->id,
            'staff_user_id' => $staff->id,
            'credential_hash' => hash('sha256', $credential), // scanner hashes the QR locally
            'local_result' => $local,
            'device_sequence' => ++$this->seq,
            'device_occurred_at' => $at ?? now()->toIso8601ZuluString('millisecond'),
        ];
        $e['signature'] = base64_encode(sodium_crypto_sign_detached(OfflineSyncService::canonical($dev['device']->id, $snapshotId, $e), $dev['sk']));

        return $e;
    }

    private function sync(User $staff, array $dev, array $snapshot, array $events, ?string $batchId = null)
    {
        return $this->actingAs($staff, 'sanctum')->postJson('/api/scanner/sync', [
            'client_batch_id' => $batchId ?? (string) Str::uuid(),
            'snapshot' => ['payload' => $snapshot['payload'], 'signature' => $snapshot['signature']],
            'events' => $events,
        ], $this->deviceHeaders($dev));
    }

    /** @return array{0: Event, 1: Gate, 2: Gate, 3: Ticket, 4: string, 5: User, 6: array} */
    private function world(): array
    {
        [$event, $gateA, $type, $gateB] = $this->publishedEvent();
        [$ticket, $cred] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gateA, $dev['device']);

        return [$event, $gateA, $gateB, $ticket, $cred, $staff, $dev];
    }

    public function test_snapshot_is_signed_short_lived_and_contains_no_pii_or_raw_credentials(): void
    {
        [$event, $gate, , $ticket, $cred, $staff, $dev] = $this->world();
        $snap = $this->snapshotFor($staff, $dev, $event, $gate);
        $payload = base64_decode($snap['payload']);
        $data = json_decode($payload, true);

        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($snap['signature']), $payload, base64_decode($snap['public_key'])));
        $this->assertSame($dev['device']->id, $data['device_id']);
        $this->assertEqualsWithDelta(24 * 3600, strtotime($data['expires_at']) - strtotime($data['issued_at']), 1);
        $this->assertStringNotContainsString($cred, $payload);
        $holder = User::find($ticket->holder_user_id);
        $this->assertStringNotContainsString($holder->email, $payload);
        $this->assertStringNotContainsString($holder->name, $payload);
        $this->assertContains(hash('sha256', $cred), array_column($data['tickets'], 'h'));
    }

    public function test_ttl_above_24_hours_is_clamped(): void
    {
        putenv('OFFLINE_SNAPSHOT_TTL_HOURS=72');
        $this->refreshApplication();
        $this->assertSame(24, config('tickabo.offline.snapshot_ttl_hours'));
        putenv('OFFLINE_SNAPSHOT_TTL_HOURS');
    }

    public function test_valid_offline_scan_consumes_and_resync_is_idempotent(): void
    {
        [$event, $gate, , $ticket, $cred, $staff, $dev] = $this->world();
        $snap = $this->snapshotFor($staff, $dev, $event, $gate);
        $e = $this->offlineEvent($dev, $snap, $staff, $event, $gate, $cred);
        $batch = (string) Str::uuid();

        $this->sync($staff, $dev, $snap, [$e], $batch)->assertOk()->assertJsonPath('results.0.outcome', 'accepted');
        $this->sync($staff, $dev, $snap, [$e], $batch)->assertOk()->assertJsonPath('results.0.outcome', 'duplicate');
        $this->sync($staff, $dev, $snap, [$e])->assertOk()->assertJsonPath('results.0.outcome', 'duplicate'); // new batch id, same event

        $this->assertSame(1, ValidationEvent::query()->where('client_event_id', $e['client_event_id'])->count());
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);
    }

    public function test_offline_duplicate_entry_is_kept_as_conflict_flagged_and_audited_never_deleted(): void
    {
        [$event, $gateA, $gateB, $ticket, $cred, $staffA, $devA] = $this->world();
        $staffB = $this->user(Role::STAFF);
        $devB = $this->device();
        $this->assign($staffB, $event, $gateB, $devB['device']);
        $snapA = $this->snapshotFor($staffA, $devA, $event, $gateA);
        $snapB = $this->snapshotFor($staffB, $devB, $event, $gateB);

        // Both gates were cut off and both accepted the same copied QR.
        $eA = $this->offlineEvent($devA, $snapA, $staffA, $event, $gateA, $cred, at: now()->toIso8601ZuluString('millisecond'));
        $eB = $this->offlineEvent($devB, $snapB, $staffB, $event, $gateB, $cred, at: now()->addSeconds(40)->toIso8601ZuluString('millisecond'));

        $this->sync($staffA, $devA, $snapA, [$eA])->assertJsonPath('results.0.outcome', 'accepted');
        $this->sync($staffB, $devB, $snapB, [$eB])->assertJsonPath('results.0.outcome', 'conflict');

        $rows = ValidationEvent::query()->where('ticket_id', $ticket->id)->get();
        $this->assertCount(2, $rows, 'both offline events are retained');
        $this->assertSame(1, $rows->whereNotNull('authoritative_ticket_id')->count());
        $conflict = $rows->firstWhere('client_event_id', $eB['client_event_id']);
        $this->assertSame('already_used', $conflict->result);
        $this->assertSame('conflict', $conflict->reconciliation_status);
        $this->assertTrue($conflict->needs_review);
        $this->assertDatabaseHas('audit_logs', ['action' => 'validation.offline_conflict', 'resource_id' => $ticket->id]);

        // And it shows up in the scanner list with its time.
        $list = $this->actingAs($staffA, 'sanctum')->getJson("/api/scanner/events/{$event->id}/scans", $this->deviceHeaders($devA))->json('data');
        $this->assertContains('conflict', array_column($list, 'reconciliation_status'));
    }

    public function test_offline_scan_after_online_entry_is_a_conflict(): void
    {
        [$event, $gateA, $gateB, $ticket, $cred, $staffA, $devA] = $this->world();
        $staffB = $this->user(Role::STAFF);
        $devB = $this->device();
        $this->assign($staffB, $event, $gateB, $devB['device']);
        $snapB = $this->snapshotFor($staffB, $devB, $event, $gateB);

        $this->scan($staffA, $devA, $event, $gateA, $cred)->assertJson(['result' => 'valid']);
        $eB = $this->offlineEvent($devB, $snapB, $staffB, $event, $gateB, $cred);
        $this->sync($staffB, $devB, $snapB, [$eB])->assertJsonPath('results.0.outcome', 'conflict');
    }

    /**
     * Phase 3B: the same device scans the same ticket offline twice with local_result 'accepted'
     * both times — e.g. its local-used mark was lost when the snapshot refreshed before the first
     * scan synced. The server must still admit the ticket exactly once: the second event is a
     * conflict (already_used), never a second entry. (The device-side repeat — local_result
     * 'already_used' — is already covered by PwaWireContractTest step 5.)
     */
    public function test_same_device_repeat_offline_accept_is_a_conflict_not_a_second_entry(): void
    {
        [$event, $gate, , $ticket, $cred, $staff, $dev] = $this->world();
        $snap = $this->snapshotFor($staff, $dev, $event, $gate);
        $first = $this->offlineEvent($dev, $snap, $staff, $event, $gate, $cred);
        $repeat = $this->offlineEvent($dev, $snap, $staff, $event, $gate, $cred, at: now()->addSeconds(10)->toIso8601ZuluString('millisecond'));

        $firstScanId = $this->sync($staff, $dev, $snap, [$first])->assertJsonPath('results.0.outcome', 'accepted')->json('results.0.scan_id');
        $this->sync($staff, $dev, $snap, [$repeat])->assertJsonPath('results.0.outcome', 'conflict')->assertJsonPath('results.0.result', 'already_used');

        $rows = ValidationEvent::query()->where('ticket_id', $ticket->id)->get();
        $this->assertCount(2, $rows, 'both offline events are retained');
        $this->assertSame(1, $rows->whereNotNull('authoritative_ticket_id')->count(), 'exactly one entry counts');
        $this->assertSame($firstScanId, $ticket->fresh()->consumed_validation_event_id);
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);
        $conflict = $rows->firstWhere('client_event_id', $repeat['client_event_id']);
        $this->assertSame('conflict', $conflict->reconciliation_status);
        $this->assertTrue($conflict->needs_review);
    }

    /**
     * Phase 3B (OD-007): first consumption RECORDED CENTRALLY stays authoritative — device clocks
     * never overturn the winner. The later-occurring scan syncs FIRST and wins; the earlier-occurring
     * scan syncs second and is a conflict, even though its device time is earlier (its evidence
     * records device_claims_earlier, informational only). Together with
     * test_offline_duplicate_entry_is_kept_as_conflict_flagged_and_audited_never_deleted (earlier
     * scan synced first wins) this pins both sync orders to one entry.
     */
    public function test_later_scan_synced_first_wins_earlier_scan_synced_second_is_a_conflict(): void
    {
        [$event, $gateA, $gateB, $ticket, $cred, $staffA, $devA] = $this->world();
        $staffB = $this->user(Role::STAFF);
        $devB = $this->device();
        $this->assign($staffB, $event, $gateB, $devB['device']);
        $snapA = $this->snapshotFor($staffA, $devA, $event, $gateA);
        $snapB = $this->snapshotFor($staffB, $devB, $event, $gateB);

        $earlier = $this->offlineEvent($devA, $snapA, $staffA, $event, $gateA, $cred, at: now()->toIso8601ZuluString('millisecond'));
        $later = $this->offlineEvent($devB, $snapB, $staffB, $event, $gateB, $cred, at: now()->addSeconds(40)->toIso8601ZuluString('millisecond'));

        $winnerScanId = $this->sync($staffB, $devB, $snapB, [$later])->assertJsonPath('results.0.outcome', 'accepted')->json('results.0.scan_id');
        $this->sync($staffA, $devA, $snapA, [$earlier])->assertJsonPath('results.0.outcome', 'conflict')->assertJsonPath('results.0.result', 'already_used');

        $rows = ValidationEvent::query()->where('ticket_id', $ticket->id)->get();
        $this->assertCount(2, $rows, 'both offline events are retained');
        $this->assertSame(1, $rows->whereNotNull('authoritative_ticket_id')->count(), 'exactly one entry counts');
        $this->assertSame($winnerScanId, $ticket->fresh()->consumed_validation_event_id);
        $loser = $rows->firstWhere('client_event_id', $earlier['client_event_id']);
        $this->assertSame('conflict', $loser->reconciliation_status);
        $this->assertTrue($loser->needs_review);
        $this->assertTrue($loser->evidence['device_claims_earlier'], 'the earlier device time is recorded, not acted on');
        $this->assertDatabaseHas('audit_logs', ['action' => 'validation.offline_conflict', 'resource_id' => $ticket->id]);
    }

    public function test_tampered_event_or_forged_snapshot_cannot_consume(): void
    {
        [$event, $gate, , $ticket, $cred, $staff, $dev] = $this->world();
        $snap = $this->snapshotFor($staff, $dev, $event, $gate);

        $tampered = $this->offlineEvent($dev, $snap, $staff, $event, $gate, $cred);
        $tampered['device_sequence'] = 999; // changed after signing
        $this->sync($staff, $dev, $snap, [$tampered])->assertJsonPath('results.0.reason', 'bad_device_signature');

        $forgedKey = sodium_crypto_sign_keypair();
        $forged = $snap;
        $forged['signature'] = base64_encode(sodium_crypto_sign_detached(base64_decode($snap['payload']), sodium_crypto_sign_secretkey($forgedKey)));
        $e = $this->offlineEvent($dev, $forged, $staff, $event, $gate, $cred);
        $this->sync($staff, $dev, $forged, [$e])->assertJsonPath('results.0.reason', 'snapshot_invalid');

        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status);
        $this->assertSame(2, ValidationEvent::query()->where('needs_review', true)->count(), 'rejected events are still kept as evidence');
    }

    public function test_scan_outside_the_24h_snapshot_window_is_not_accepted(): void
    {
        [$event, $gate, , $ticket, $cred, $staff, $dev] = $this->world();
        $snap = $this->snapshotFor($staff, $dev, $event, $gate);
        $e = $this->offlineEvent($dev, $snap, $staff, $event, $gate, $cred, at: now()->addHours(25)->toIso8601ZuluString('millisecond'));

        $this->sync($staff, $dev, $snap, [$e])->assertJsonPath('results.0.reason', 'snapshot_expired_at_scan_time');
        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status);
    }

    public function test_snapshot_from_another_device_is_rejected(): void
    {
        [$event, $gate, , $ticket, $cred, $staff, $dev] = $this->world();
        $other = $this->device();
        $this->assign($staff, $event, $gate, $other['device']);
        $snapOther = $this->snapshotFor($staff, $other, $event, $gate);
        $e = $this->offlineEvent($dev, $snapOther, $staff, $event, $gate, $cred);

        $this->sync($staff, $dev, $snapOther, [$e])->assertJsonPath('results.0.reason', 'snapshot_invalid');
        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status);
    }

    public function test_revoked_device_uploads_are_quarantined_and_never_consume(): void
    {
        [$event, $gate, , $ticket, $cred, $staff, $dev] = $this->world();
        $snap = $this->snapshotFor($staff, $dev, $event, $gate);
        $e = $this->offlineEvent($dev, $snap, $staff, $event, $gate, $cred);
        app(DeviceService::class)->revoke($dev['device'], $this->user(Role::SUPER_ADMIN), 'stolen');

        $this->sync($staff, $dev, $snap, [$e])->assertOk()->assertJsonPath('status', 'quarantined')->assertJsonPath('results.0.outcome', 'quarantined');
        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status);
        $this->assertDatabaseHas('validation_events', ['client_event_id' => $e['client_event_id'], 'reconciliation_status' => 'quarantined']);
        // Revoked device cannot fetch a new snapshot or scan online.
        $this->actingAs($staff, 'sanctum')->getJson("/api/scanner/snapshot?event_id={$event->id}&gate_id={$gate->id}", $this->deviceHeaders($dev))->assertForbidden();
    }

    public function test_reused_device_sequence_is_rejected_as_replay(): void
    {
        [$event, $gate, , , $cred, $staff, $dev] = $this->world();
        $snap = $this->snapshotFor($staff, $dev, $event, $gate);
        $e1 = $this->offlineEvent($dev, $snap, $staff, $event, $gate, $cred, 'invalid');
        $this->seq--; // same counter, different event id
        $e2 = $this->offlineEvent($dev, $snap, $staff, $event, $gate, $cred, 'invalid');

        $this->sync($staff, $dev, $snap, [$e1])->assertJsonPath('results.0.outcome', 'recorded');
        $this->sync($staff, $dev, $snap, [$e2])->assertJsonPath('results.0.reason', 'device_sequence_reused');
    }
}
