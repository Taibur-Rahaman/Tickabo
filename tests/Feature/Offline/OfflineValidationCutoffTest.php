<?php

namespace Tests\Feature\Offline;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Validation\Models\ValidationEvent;
use App\Modules\Validation\Services\OfflineSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Task 16 (OD-032), offline path: the snapshot carries the cutoff, the device refuses after it by its own clock,
 * and on sync the server re-checks (the device clock never decides alone). Nothing is deleted.
 */
class OfflineValidationCutoffTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    /** @return array{0: Event, 1: Gate, 2: Ticket, 3: string, 4: User, 5: array} */
    private function world(int $endsInMinutes, int $grace = 120): array
    {
        [$event, $gate, $type] = $this->publishedEvent();
        [$ticket, $cred] = $this->paidTicket($type);
        $event->forceFill([
            'starts_at' => now()->addMinutes($endsInMinutes)->subHours(4),
            'ends_at' => now()->addMinutes($endsInMinutes),
            'validation_grace_minutes' => $grace,
        ])->save();
        $staff = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staff, $event, $gate, $dev['device']);

        return [$event->fresh(), $gate, $ticket, $cred, $staff, $dev];
    }

    private function snapshotFor(User $staff, array $dev, Event $event, Gate $gate): array
    {
        return $this->actingAs($staff, 'sanctum')
            ->getJson("/api/scanner/snapshot?event_id={$event->id}&gate_id={$gate->id}", $this->deviceHeaders($dev))
            ->assertOk()->json();
    }

    private function payload(array $snapshot): array
    {
        return json_decode(base64_decode($snapshot['payload']), true);
    }

    /** A snapshot exactly as issued before Task 16: same signer, no cutoff keys. */
    private function legacySnapshot(array $snapshot): array
    {
        $data = $this->payload($snapshot);
        unset($data['event_ends_at'], $data['validation_grace_minutes'], $data['validation_cutoff_at']);
        $payload = json_encode($data, JSON_UNESCAPED_SLASHES);
        $sk = base64_decode(config('tickabo.offline.snapshot_signing_secret_key'));

        return ['payload' => base64_encode($payload), 'signature' => base64_encode(sodium_crypto_sign_detached($payload, $sk))] + $snapshot;
    }

    private function offlineEvent(array $dev, array $snapshot, User $staff, Event $event, Gate $gate, string $credential, string $local = 'accepted', ?string $at = null): array
    {
        $e = [
            'client_event_id' => (string) Str::uuid(),
            'event_id' => $event->id,
            'gate_id' => $gate->id,
            'staff_user_id' => $staff->id,
            'credential_hash' => hash('sha256', $credential),
            'local_result' => $local,
            'device_sequence' => ++$this->seq,
            'device_occurred_at' => $at ?? now()->toIso8601ZuluString('millisecond'),
        ];
        $e['signature'] = base64_encode(sodium_crypto_sign_detached(OfflineSyncService::canonical($dev['device']->id, $this->payload($snapshot)['snapshot_id'], $e), $dev['sk']));

        return $e;
    }

    private function sync(User $staff, array $dev, array $snapshot, array $events)
    {
        return $this->actingAs($staff, 'sanctum')->postJson('/api/scanner/sync', [
            'client_batch_id' => (string) Str::uuid(),
            'snapshot' => ['payload' => $snapshot['payload'], 'signature' => $snapshot['signature']],
            'events' => $events,
        ], $this->deviceHeaders($dev));
    }

    public function test_snapshot_carries_ends_at_grace_and_cutoff_additively(): void
    {
        [$event, $gate, , , $staff, $dev] = $this->world(endsInMinutes: 60, grace: 30);
        $data = $this->payload($this->snapshotFor($staff, $dev, $event, $gate));

        $this->assertSame(1, $data['v'], 'format change is additive: version unchanged');
        $this->assertSame(30, $data['validation_grace_minutes']);
        $this->assertTrue($event->ends_at->equalTo($data['event_ends_at']));
        $this->assertTrue($event->ends_at->copy()->addMinutes(30)->equalTo($data['validation_cutoff_at']));
        $this->assertNotEmpty($data['tickets']);
    }

    public function test_offline_accept_inside_the_grace_is_accepted_on_sync(): void
    {
        [$event, $gate, $ticket, $cred, $staff, $dev] = $this->world(endsInMinutes: -60);
        $snap = $this->snapshotFor($staff, $dev, $event, $gate);

        $this->sync($staff, $dev, $snap, [$this->offlineEvent($dev, $snap, $staff, $event, $gate, $cred)])
            ->assertOk()->assertJsonPath('results.0.outcome', 'accepted')->assertJsonPath('results.0.result', 'valid');
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);
    }

    public function test_device_refusal_after_the_cutoff_is_recorded_as_event_ended(): void
    {
        [$event, $gate, $ticket, $cred, $staff, $dev] = $this->world(endsInMinutes: -180);
        $snap = $this->snapshotFor($staff, $dev, $event, $gate);

        $res = $this->sync($staff, $dev, $snap, [$this->offlineEvent($dev, $snap, $staff, $event, $gate, $cred, 'event_ended')])->assertOk();
        $res->assertJsonPath('results.0.outcome', 'recorded')->assertJsonPath('results.0.result', 'event_ended');

        $row = ValidationEvent::query()->findOrFail($res->json('results.0.scan_id'));
        $this->assertSame('offline_local_event_ended', $row->reason);
        $this->assertSame($ticket->id, $row->ticket_id);
        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status);
    }

    public function test_offline_accept_after_the_cutoff_is_overruled_by_the_server_kept_flagged_and_audited(): void
    {
        // Phone clock says inside the grace, but the event ended 3h ago (grace 2h): the signed scan time is past the cutoff.
        [$event, $gate, $ticket, $cred, $staff, $dev] = $this->world(endsInMinutes: -180);
        $snap = $this->snapshotFor($staff, $dev, $event, $gate);
        $e = $this->offlineEvent($dev, $snap, $staff, $event, $gate, $cred);

        $res = $this->sync($staff, $dev, $snap, [$e])->assertOk()
            ->assertJsonPath('results.0.outcome', 'rejected')
            ->assertJsonPath('results.0.result', 'event_ended')
            ->assertJsonPath('results.0.reason', 'offline_accepted_after_cutoff');

        $row = ValidationEvent::query()->findOrFail($res->json('results.0.scan_id'));
        $this->assertSame('rejected', $row->reconciliation_status);
        $this->assertTrue($row->needs_review);
        $this->assertNull($row->authoritative_ticket_id);
        $this->assertSame('accepted', $row->evidence['local_result']);
        $this->assertNotEmpty($row->evidence['validation_cutoff_at']);
        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status, 'no consumption, no status change');
        $this->assertDatabaseHas('audit_logs', ['action' => 'validation.offline_after_cutoff', 'resource_id' => $ticket->id]);

        // Resync returns the stored outcome; never a second row, never deleted.
        $this->sync($staff, $dev, $snap, [$e])->assertJsonPath('results.0.outcome', 'duplicate')->assertJsonPath('results.0.result', 'event_ended');
        $this->assertSame(1, ValidationEvent::query()->where('client_event_id', $e['client_event_id'])->count());
    }

    public function test_the_server_uses_the_events_current_cutoff_not_the_device_clock(): void
    {
        // Ends in 10 min; snapshots taken now, synced later. The server checks each signed scan time against ends_at + grace:
        // 119 min after the end is inside the grace, 121 min is past it.
        [$event, $gate, $ticket, $cred, $staff, $dev] = $this->world(endsInMinutes: 10);
        $snap = $this->snapshotFor($staff, $dev, $event, $gate);
        $early = now()->addMinutes(10 + 119)->toIso8601ZuluString('millisecond');

        $this->travel(10 + 125)->minutes();
        $res = $this->sync($staff, $dev, $snap, [
            $this->offlineEvent($dev, $snap, $staff, $event, $gate, $cred, at: $early),
        ])->assertOk();
        $res->assertJsonPath('results.0.outcome', 'accepted');

        [$event2, $gate2, $ticket2, $cred2, $staff2, $dev2] = $this->world(endsInMinutes: 10);
        $snap2 = $this->snapshotFor($staff2, $dev2, $event2, $gate2);
        $this->sync($staff2, $dev2, $snap2, [
            $this->offlineEvent($dev2, $snap2, $staff2, $event2, $gate2, $cred2, at: now()->addMinutes(10 + 121)->toIso8601ZuluString('millisecond')),
        ])->assertOk()->assertJsonPath('results.0.result', 'event_ended');
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);
        $this->assertSame(Ticket::STATUS_ISSUED, $ticket2->fresh()->status);
    }

    public function test_a_snapshot_issued_before_task_16_keeps_the_previous_rules(): void
    {
        [$event, $gate, $ticket, $cred, $staff, $dev] = $this->world(endsInMinutes: -180);
        $snap = $this->legacySnapshot($this->snapshotFor($staff, $dev, $event, $gate));
        $this->assertArrayNotHasKey('validation_cutoff_at', $this->payload($snap));

        $this->sync($staff, $dev, $snap, [$this->offlineEvent($dev, $snap, $staff, $event, $gate, $cred)])
            ->assertOk()->assertJsonPath('results.0.outcome', 'accepted');
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);
    }

    public function test_after_cutoff_offline_event_shows_in_the_organizer_scan_history(): void
    {
        [$event, $gate, , $cred, $staff, $dev] = $this->world(endsInMinutes: -180);
        $snap = $this->snapshotFor($staff, $dev, $event, $gate);
        $this->sync($staff, $dev, $snap, [$this->offlineEvent($dev, $snap, $staff, $event, $gate, $cred)])->assertOk();

        $rows = $this->actingAs($this->user(Role::ORGANIZER, $event->organizer_id), 'sanctum')
            ->getJson("/api/organizer/events/{$event->id}/scans?result=event_ended")->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame('offline', $rows[0]['mode']);
        $this->assertTrue($rows[0]['needs_review']);
    }
}
