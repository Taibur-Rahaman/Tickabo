<?php

namespace Tests\Feature\Validation;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Validation\Models\ValidationEvent;
use App\Modules\Validation\Services\OfflineSyncService;
use App\Modules\Validation\Services\SnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 3A (scanner access control): the gaps the online scan path already closed, but the
 * offline-sync path did not — the sync endpoint trusted the client-supplied staff_user_id.
 *
 * Already present elsewhere (NOT rebuilt here, cited for the record):
 *  - gate A staff cannot scan at gate B (online): ScanScopeTest::test_unassigned_gate_is_denied
 *  - duplicate online scan rejected, first scan wins: OnlineScanTest::test_first_scan_wins_and_second_online_scan_of_same_ticket_is_rejected
 *    + ConcurrentScanTest::test_simultaneous_scans_at_different_gates_yield_exactly_one_entry
 *  - duplicate offline sync is idempotent: OfflineSyncTest::test_valid_offline_scan_consumes_and_resync_is_idempotent
 *  - unauthenticated scan / connect / join rejected: ScanScopeTest (scan), StaffConnectRequestTest (connect),
 *    GateCodeOnboardingTest (join), MyAssignmentsTest (assignments)
 *  - staff get 403 on organizer/admin routes: StaffConnectRequestTest::test_admin_routes_refuse_everyone_without_the_platform_wide_grant
 */
class ScannerAccessControlTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    private function snapshotFor(User $staff, array $dev, Event $event, Gate $gate): array
    {
        return $this->actingAs($staff, 'sanctum')
            ->getJson("/api/scanner/snapshot?event_id={$event->id}&gate_id={$gate->id}", $this->deviceHeaders($dev))
            ->assertOk()->json();
    }

    private function offlineEvent(array $dev, array $snapshot, User $staff, Event $event, Gate $gate, string $credential, string $local = 'accepted', ?string $at = null, ?string $clientEventId = null): array
    {
        $snapshotId = json_decode(base64_decode($snapshot['payload']), true)['snapshot_id'];
        $e = [
            'client_event_id' => $clientEventId ?? (string) Str::uuid(),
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

    public function test_sync_rejects_events_claiming_another_staff_member(): void
    {
        [$event, $gateA, $gateB, $ticket, $cred, $staffA, $dev] = $this->world();
        // Staff B is legitimately assigned to the SAME gate on the SAME device, so on the old
        // code every check passed and the ticket was consumed attributed to B.
        $staffB = $this->user(Role::STAFF);
        $this->assign($staffB, $event, $gateA, $dev['device']);

        $snapshot = $this->snapshotFor($staffA, $dev, $event, $gateA);
        $event1 = $this->offlineEvent($dev, $snapshot, $staffB, $event, $gateA, $cred);

        $this->sync($staffA, $dev, $snapshot, [$event1])->assertOk()
            ->assertJsonPath('results.0.outcome', 'rejected')
            ->assertJsonPath('results.0.reason', 'submitter_mismatch');

        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status, 'nothing is consumed');
        $stored = ValidationEvent::query()->where('client_event_id', $event1['client_event_id'])->firstOrFail();
        $this->assertSame(ValidationEvent::RESULT_REVIEW, $stored->result);
        $this->assertTrue((bool) $stored->needs_review, 'kept as evidence for review, not deleted');
    }

    public function test_sync_rejects_organizer_even_with_an_assignment_row(): void
    {
        // Online parity: ScanScope denies organizers/customers even with an assignment row
        // (ScanScopeTest::test_organizer_and_customer_roles_cannot_scan_even_with_an_assignment_row).
        // The sync path only checked the row, so it used to consume the ticket.
        [$event, $gateA, $type, $gateB] = $this->publishedEvent();
        [$ticket, $cred] = $this->paidTicket($type);
        $organizer = $this->user(Role::ORGANIZER, $event->organizer_id);
        $dev = $this->device();
        $this->assign($organizer, $event, $gateA, $dev['device']);

        // A snapshot cannot be fetched via the API as an organizer (scope denies it), so issue
        // one directly: the snapshot itself is validly signed and device-bound.
        $snapshot = app(SnapshotService::class)->issue($organizer, $dev['device'], $event, $gateA);
        $event1 = $this->offlineEvent($dev, $snapshot, $organizer, $event, $gateA, $cred);

        $this->sync($organizer, $dev, $snapshot, [$event1])->assertOk()
            ->assertJsonPath('results.0.outcome', 'rejected')
            ->assertJsonPath('results.0.reason', 'missing_permission');

        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status, 'nothing is consumed');
    }

    public function test_suspended_staff_cannot_sync(): void
    {
        [$event, $gateA, $gateB, $ticket, $cred, $staff, $dev] = $this->world();
        $snapshot = $this->snapshotFor($staff, $dev, $event, $gateA);
        $event1 = $this->offlineEvent($dev, $snapshot, $staff, $event, $gateA, $cred);

        $staff->forceFill(['status' => User::STATUS_SUSPENDED])->save();

        $this->sync($staff, $dev, $snapshot, [$event1])
            ->assertForbidden()->assertJson(['message' => 'Account is not active.']);
        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status, 'nothing is consumed');
    }

    public function test_staff_assigned_to_gate_a_cannot_sync_a_gate_b_offline_scan(): void
    {
        // Sync-path analogue of the online gate A vs gate B test (ScanScopeTest).
        [$event, $gateA, $gateB, $ticket, $cred, $staff, $dev] = $this->world();
        $snapshotB = app(SnapshotService::class)->issue($staff, $dev['device'], $event, $gateB);
        $event1 = $this->offlineEvent($dev, $snapshotB, $staff, $event, $gateB, $cred);

        $this->sync($staff, $dev, $snapshotB, [$event1])->assertOk()
            ->assertJsonPath('results.0.outcome', 'rejected')
            ->assertJsonPath('results.0.reason', 'out_of_scope');

        $this->assertSame(Ticket::STATUS_ISSUED, $ticket->fresh()->status, 'nothing is consumed');
    }

    public function test_resubmitted_offline_event_by_another_staff_is_rejected_not_duplicated(): void
    {
        [$event, $gateA, $gateB, $ticket, $cred, $staffA, $dev] = $this->world();
        $staffB = $this->user(Role::STAFF);
        $this->assign($staffB, $event, $gateA, $dev['device']);

        $snapshot = $this->snapshotFor($staffA, $dev, $event, $gateA);
        $event1 = $this->offlineEvent($dev, $snapshot, $staffA, $event, $gateA, $cred);

        $this->sync($staffA, $dev, $snapshot, [$event1])->assertOk()
            ->assertJsonPath('results.0.outcome', 'accepted');
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);

        // Staff B replays staff A's exact signed event (same client_event_id) from the same device.
        $this->sync($staffB, $dev, $snapshot, [$event1])->assertOk()
            ->assertJsonPath('results.0.outcome', 'rejected')
            ->assertJsonPath('results.0.reason', 'client_event_id_conflict');

        $this->assertSame(1, ValidationEvent::query()->where('client_event_id', $event1['client_event_id'])->count());
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status, 'still exactly one entry');
    }

    public function test_online_replay_by_another_staff_on_the_same_device_is_denied(): void
    {
        [$event, $gateA, $type, $gateB] = $this->publishedEvent();
        [$ticket, $cred] = $this->paidTicket($type);
        $staffA = $this->user(Role::STAFF);
        $staffB = $this->user(Role::STAFF);
        $dev = $this->device();
        $this->assign($staffA, $event, $gateA, $dev['device']);
        $this->assign($staffB, $event, $gateA, $dev['device']);

        $clientEventId = (string) Str::uuid();
        $this->scan($staffA, $dev, $event, $gateA, $cred, $clientEventId)->assertOk()->assertJsonPath('result', 'valid');
        $this->assertSame(Ticket::STATUS_CONSUMED, $ticket->fresh()->status);

        // The same staff retrying is still idempotent (OnlineScanTest covers this too).
        $this->scan($staffA, $dev, $event, $gateA, $cred, $clientEventId)->assertOk()->assertJsonPath('replayed', true);

        // Another staff member on the same device may not replay A's scan and read its outcome.
        $this->scan($staffB, $dev, $event, $gateA, $cred, $clientEventId)
            ->assertForbidden()->assertJson(['reason' => 'client_event_id_belongs_to_other_staff']);
        $this->assertSame(1, ValidationEvent::query()->where('client_event_id', $clientEventId)->count());
    }

    public function test_unauthenticated_scanner_api_calls_are_rejected(): void
    {
        [$event, $gateA, $type, $gateB] = $this->publishedEvent();
        [$ticket] = $this->paidTicket($type);
        $eventId = (string) Str::uuid();

        $this->postJson('/api/scanner/scan', [
            'event_id' => $event->id, 'gate_id' => $gateA->id, 'credential' => 'x', 'client_event_id' => $eventId,
        ])->assertUnauthorized();
        $this->postJson('/api/scanner/sync', [
            'client_batch_id' => $eventId,
            'snapshot' => ['payload' => 'x', 'signature' => 'x'],
            'events' => [],
        ])->assertUnauthorized();
        $this->getJson("/api/scanner/snapshot?event_id={$event->id}&gate_id={$gateA->id}")->assertUnauthorized();
        $this->getJson("/api/scanner/events/{$event->id}/scans")->assertUnauthorized();
        $this->getJson("/api/scanner/tickets/{$ticket->public_code}?event_id={$event->id}&gate_id={$gateA->id}")->assertUnauthorized();
    }
}
