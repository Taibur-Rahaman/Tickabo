<?php

namespace App\Modules\Validation\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\TicketTypeGateService;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Models\TicketCredential;
use App\Modules\Validation\Models\SyncBatch;
use App\Modules\Validation\Models\ValidationEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;

/**
 * Ingests offline scan events from a device. Rules:
 *  - Idempotent by client_event_id: a resubmitted event returns its stored outcome, never a second row.
 *  - Every event is kept as evidence — accepted, conflicting, forged or out of scope. Nothing is deleted.
 *  - An offline event can only consume a ticket if: device signature (Ed25519) verifies, the server-signed
 *    snapshot verifies, belongs to this device/event/gate, and covers the scan time (<= 24h window), and
 *    the staff ∩ device ∩ event ∩ gate assignment exists.
 *  - If the ticket was already consumed centrally, the offline event is stored as a conflict
 *    (result already_used, needs_review) and audited. The first consumption recorded centrally stays
 *    authoritative; device clocks are never used on their own to overturn it (see OD-007 note in README).
 *  - The authenticated submitter must be the staff member named in every event, active, and holding
 *    tickets.validate for the event's organizer. Anything else is stored as rejected evidence and
 *    consumes nothing — the client-supplied staff_user_id is never trusted on its own (online scans
 *    enforce the same rule via ScanScope, including for organizers/customers with an assignment row).
 *  - Revoked devices: the batch is stored as quarantined evidence and can never consume a ticket.
 *  - OD-032: an offline "accepted" scan whose device time is after the event's ends_at + grace is stored as
 *    event_ended (rejected, needs_review) and consumes nothing. The server re-checks; the device clock alone never decides.
 *  - OD-049: an offline "accepted" scan at a gate the ticket's category is not bound to is stored as
 *    invalid / offline_accepted_wrong_gate (rejected, needs_review) and consumes nothing. The server
 *    re-checks the binding; the device's gate_map alone never decides.
 */
final class OfflineSyncService
{
    public function __construct(
        private readonly SnapshotService $snapshots,
        private readonly ScanScope $scope,
        private readonly TicketConsumption $consumption,
        private readonly AuditLogger $audit,
        private readonly TicketTypeGateService $gates,
        private readonly AccessControl $access,
    ) {}

    public function ingest(User $submitter, Device $device, array $batch): array
    {
        $quarantine = $device->status === Device::STATUS_REVOKED;
        $syncBatch = $this->batch($submitter, $device, $batch, $quarantine);

        $snapshot = $this->snapshots->verify($batch['snapshot']['payload'] ?? '', $batch['snapshot']['signature'] ?? '');
        $snapshotOk = $snapshot !== null && ($snapshot['device_id'] ?? null) === $device->id;

        // The snapshot id the device claims (unverified) — used only to check the device's own signature,
        // so a bad snapshot is reported as such rather than as a bad device signature.
        $claimed = json_decode((string) base64_decode((string) ($batch['snapshot']['payload'] ?? ''), true), true);
        $claimedSnapshotId = is_array($claimed) && is_string($claimed['snapshot_id'] ?? null) ? $claimed['snapshot_id'] : '';

        $results = [];
        $counts = ['accepted' => 0, 'conflict' => 0, 'rejected' => 0];
        foreach ($batch['events'] as $e) {
            $outcome = $this->ingestOne($submitter, $device, $syncBatch, $e, $snapshotOk ? $snapshot : null, $quarantine, $claimedSnapshotId);
            $results[] = $outcome;
            match ($outcome['outcome']) {
                'accepted' => $counts['accepted']++,
                'conflict' => $counts['conflict']++,
                'duplicate' => null,
                default => $counts['rejected']++,
            };
        }

        // A resubmitted batch keeps the counts from its first processing (all its events come back as duplicates).
        if ($syncBatch->wasRecentlyCreated) {
            $syncBatch->forceFill([
            'status' => $quarantine ? 'quarantined' : 'processed',
            'snapshot_id' => $snapshot['snapshot_id'] ?? null,
            'event_count' => count($batch['events']),
            'accepted_count' => $counts['accepted'],
            'conflict_count' => $counts['conflict'],
            'rejected_count' => $counts['rejected'],
            'processed_at' => now(),
            ])->save();
        }

        if ($quarantine) {
            $this->audit->record('sync.quarantined_revoked_device', 'denied', $submitter->id, 'sync_batch', $syncBatch->id, ['events' => count($batch['events'])], $device->id);
        }

        return ['batch_id' => $syncBatch->id, 'status' => $syncBatch->status, 'results' => $results];
    }

    private function ingestOne(User $submitter, Device $device, SyncBatch $syncBatch, array $e, ?array $snapshot, bool $quarantine, string $claimedSnapshotId): array
    {
        $cid = $e['client_event_id'];
        if ($existing = ValidationEvent::query()->where('client_event_id', $cid)->first()) {
            if ($existing->device_id !== $device->id || $existing->staff_user_id !== $submitter->id) {
                return ['client_event_id' => $cid, 'outcome' => 'rejected', 'reason' => 'client_event_id_conflict'];
            }

            return ['client_event_id' => $cid, 'outcome' => 'duplicate', 'result' => $existing->result, 'scan_id' => $existing->id];
        }

        $occurredAt = Carbon::parse($e['device_occurred_at']);
        $signatureOk = $this->verifyDeviceSignature($device, $claimedSnapshotId, $e);
        $credential = TicketCredential::query()->where('credential_hash', $e['credential_hash'])->first(); // any version: the snapshot may predate a rotation
        $ticket = $credential ? Ticket::query()->find($credential->ticket_id) : null;

        $base = [
            'client_event_id' => $cid,
            'event_id' => $e['event_id'],
            'gate_id' => $e['gate_id'],
            'device_id' => $device->id,
            'staff_user_id' => $e['staff_user_id'],
            'ticket_id' => $ticket?->id,
            'presented_credential_hash' => $e['credential_hash'],
            'mode' => 'offline',
            'device_sequence' => $e['device_sequence'],
            'device_occurred_at' => $occurredAt,
            'server_received_at' => now(),
            'snapshot_id' => $snapshot['snapshot_id'] ?? null,
            'signature_verified' => $signatureOk,
            'sync_batch_id' => $syncBatch->id,
            'evidence' => ['local_result' => $e['local_result']],
        ];

        // Gate checks, in order. Any failure stores the event for review and consumes nothing.
        // Identity first: the submitter must be the staff member the event names, active, and
        // holding tickets.validate for the event's organizer (online parity — ScanScope denies
        // organizers/customers even with an assignment row). A revoked device is quarantined
        // before any of this, so its evidence is kept under the quarantine outcome.
        $eventOrganizerId = Event::query()->where('id', $e['event_id'])->value('organizer_id');
        $problem = match (true) {
            $quarantine => ['quarantined', 'device_revoked'],
            $e['staff_user_id'] !== $submitter->id => ['rejected', 'submitter_mismatch'],
            ! $submitter->isActive() => ['rejected', 'staff_inactive'],
            ! $this->access->can($submitter, 'tickets.validate', $eventOrganizerId) => ['rejected', 'missing_permission'],
            $snapshot === null => ['rejected', 'snapshot_invalid'],
            ! $signatureOk => ['rejected', 'bad_device_signature'],
            ($snapshot['event_id'] ?? null) !== $e['event_id'] || ! in_array($e['gate_id'], $snapshot['gate_ids'] ?? [], true) => ['rejected', 'snapshot_scope_mismatch'],
            ! $this->snapshots->coversTime($snapshot, $occurredAt) => ['rejected', 'snapshot_expired_at_scan_time'],
            ! $this->scope->hasAssignment($e['staff_user_id'], $device, $e['event_id'], $e['gate_id']) => ['rejected', 'out_of_scope'],
            default => null,
        };
        if ($problem) {
            return $this->store($base, ValidationEvent::RESULT_REVIEW, $problem[1], $problem[0], true);
        }

        // The device itself rejected the scan: record it exactly as it happened.
        if ($e['local_result'] !== 'accepted') {
            $result = match ($e['local_result']) {
                'already_used' => ValidationEvent::RESULT_ALREADY_USED,
                'event_ended' => ValidationEvent::RESULT_EVENT_ENDED, // OD-032: device refused it after the cutoff
                default => ValidationEvent::RESULT_INVALID,
            };

            return $this->store($base, $result, 'offline_local_'.$e['local_result'], 'none', false);
        }

        if (! $ticket) {
            return $this->store($base, ValidationEvent::RESULT_INVALID, 'offline_accepted_unknown_credential', 'rejected', true);
        }
        if ($ticket->event_id !== $e['event_id']) {
            return $this->store($base, ValidationEvent::RESULT_WRONG_EVENT, 'offline_accepted_wrong_event', 'rejected', true);
        }

        // OD-049: the server re-checks the category–gate binding; the device's "accepted" is not trusted
        // here (an old snapshot has no gate_map, and a device clock/snapshot can be stale). A wrong-gate
        // offline accept is stored as invalid (rejected, needs_review) and consumes nothing. Legacy
        // events with no bindings keep the old behaviour.
        if (! $this->gates->allowsGate($ticket, $e['gate_id'])) {
            return $this->store($base, ValidationEvent::RESULT_INVALID, 'offline_accepted_wrong_gate', 'rejected', true);
        }

        // OD-032: the server re-checks the cutoff. The device decided with its own clock, which can drift or be set
        // back, so its "accepted" is not trusted here. The scan time is the signed device_occurred_at, which is already
        // bounded by the snapshot window (coversTime: not before issued_at, not after expires_at). The cutoff used is
        // the event's CURRENT ends_at + grace (server data is authoritative). Nothing is consumed or deleted: the event
        // is kept as rejected + needs_review, with the cutoff in its evidence, and audited.
        // Snapshots issued before Task 16 carry no cutoff and keep the previous rules until they refresh.
        if ($this->snapshots->hasCutoffFields($snapshot)) {
            $eventModel = Event::query()->find($e['event_id']);
            if ($eventModel && $eventModel->validationHasEnded($occurredAt)) {
                $base['evidence'] += [
                    'validation_cutoff_at' => $eventModel->validationCutoff()?->toIso8601ZuluString('millisecond'),
                    'snapshot_validation_cutoff_at' => $snapshot['validation_cutoff_at'] ?? null,
                ];
                $out = $this->store($base, ValidationEvent::RESULT_EVENT_ENDED, 'offline_accepted_after_cutoff', 'rejected', true);
                if (($out['outcome'] ?? null) === 'rejected') {
                    $this->audit->record('validation.offline_after_cutoff', 'denied', $e['staff_user_id'], 'ticket', $ticket->id, [
                        'scan_id' => $out['scan_id'], 'gate_id' => $e['gate_id'], 'device_occurred_at' => $e['device_occurred_at'],
                    ], $device->id);
                }

                return $out;
            }
        }
        if (! in_array($ticket->status, [Ticket::STATUS_ISSUED, Ticket::STATUS_CONSUMED], true)) {
            return $this->store($base, ValidationEvent::RESULT_NOT_ACTIVE, 'offline_accepted_ticket_'.$ticket->status, 'rejected', true);
        }

        if ($ticket->status === Ticket::STATUS_ISSUED) {
            try {
                $won = $this->consumption->consume($ticket, $base);
            } catch (UniqueConstraintViolationException $ex) {
                return $this->uniqueFailure($ex, $cid, $device);
            }
            if ($won) {
                return ['client_event_id' => $cid, 'outcome' => 'accepted', 'result' => ValidationEvent::RESULT_VALID, 'scan_id' => $won->id];
            }
            $ticket->refresh();
        }

        // Ticket was already consumed elsewhere: duplicate entry detected. Keep it, flag it, audit it.
        $first = ValidationEvent::query()->find($ticket->consumed_validation_event_id);
        $base['evidence'] += [
            'authoritative_scan_id' => $first?->id,
            'authoritative_gate_id' => $first?->gate_id,
            'authoritative_server_time' => $first?->server_received_at?->toIso8601ZuluString('millisecond'),
            // Informational only: device clocks can drift or be manipulated, so this never flips the winner by itself.
            'device_claims_earlier' => $first ? $occurredAt->lt($first->device_occurred_at ?? $first->server_received_at) : null,
        ];
        $out = $this->store($base, ValidationEvent::RESULT_ALREADY_USED, 'duplicate_entry_conflict', 'conflict', true);
        if (($out['outcome'] ?? null) === 'conflict') {
            $this->audit->record('validation.offline_conflict', 'info', $e['staff_user_id'], 'ticket', $ticket->id, [
                'scan_id' => $out['scan_id'], 'authoritative_scan_id' => $first?->id, 'gate_id' => $e['gate_id'],
            ], $device->id);
        }

        return $out;
    }

    private function store(array $base, string $result, string $reason, string $reconciliation, bool $review): array
    {
        try {
            $row = ValidationEvent::create($base + [
                'result' => $result,
                'reason' => $reason,
                'reconciliation_status' => $reconciliation,
                'needs_review' => $review,
            ]);
        } catch (UniqueConstraintViolationException $ex) {
            return $this->uniqueFailure($ex, $base['client_event_id'], null);
        }
        $outcome = match ($reconciliation) {
            'conflict' => 'conflict',
            'quarantined' => 'quarantined',
            'rejected' => 'rejected',
            default => 'recorded',
        };

        return ['client_event_id' => $base['client_event_id'], 'outcome' => $outcome, 'result' => $result, 'reason' => $reason, 'scan_id' => $row->id];
    }

    private function uniqueFailure(UniqueConstraintViolationException $ex, string $cid, ?Device $device): array
    {
        if (str_contains($ex->getMessage(), 'device_sequence')) {
            $this->audit->record('sync.sequence_replay', 'denied', null, 'validation_event', null, ['client_event_id' => $cid], $device?->id);

            return ['client_event_id' => $cid, 'outcome' => 'rejected', 'reason' => 'device_sequence_reused'];
        }
        $existing = ValidationEvent::query()->where('client_event_id', $cid)->first();

        return $existing
            ? ['client_event_id' => $cid, 'outcome' => 'duplicate', 'result' => $existing->result, 'scan_id' => $existing->id]
            : throw $ex;
    }

    public static function canonical(string $deviceId, string $snapshotId, array $e): string
    {
        return implode("\n", [
            $e['client_event_id'], $deviceId, $snapshotId, $e['event_id'], $e['gate_id'], $e['staff_user_id'],
            $e['credential_hash'], $e['local_result'], (string) $e['device_sequence'], $e['device_occurred_at'],
        ]);
    }

    private function verifyDeviceSignature(Device $device, string $snapshotId, array $e): bool
    {
        $pk = $device->public_key ? base64_decode($device->public_key, true) : false;
        $sig = base64_decode((string) ($e['signature'] ?? ''), true);
        if ($pk === false || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($sig, self::canonical($device->id, $snapshotId, $e), $pk);
    }

    private function batch(User $submitter, Device $device, array $batch, bool $quarantine): SyncBatch
    {
        try {
            return SyncBatch::query()->firstOrCreate(
                ['device_id' => $device->id, 'client_batch_id' => $batch['client_batch_id']],
                ['submitted_by' => $submitter->id, 'status' => $quarantine ? 'quarantined' : 'received', 'received_at' => now()],
            );
        } catch (UniqueConstraintViolationException) {
            return SyncBatch::query()->where('device_id', $device->id)->where('client_batch_id', $batch['client_batch_id'])->firstOrFail();
        }
    }
}
