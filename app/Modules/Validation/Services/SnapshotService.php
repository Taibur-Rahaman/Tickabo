<?php

namespace App\Modules\Validation\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Services\TicketTypeGateService;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\User;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Signed offline snapshot for one device + event + gate, valid for at most 24h (owner decision #4).
 * Signed with Ed25519 by the server; the scanner verifies with the public key, and every offline
 * event later synced must reference a snapshot whose signature, device, scope and validity window check out.
 *
 * Contents: credential hashes + ticket code/type/status, plus the event's validation cutoff (OD-032).
 * OD-049 (additive, v stays 1): each ticket also carries its ticket_type_id, and the payload carries
 * gate_map (ticket_type_id => gate ids, only types that have bindings) so a disconnected scanner can
 * refuse a ticket at the wrong gate. A snapshot without these keys keeps the old rules.
 * No names, emails, phones or raw credentials.
 */
final class SnapshotService
{
    public function __construct(private readonly TicketTypeGateService $gates) {}

    public function issue(User $staff, Device $device, Event $event, Gate $gate): array
    {
        $issuedAt = now();
        $expiresAt = $issuedAt->copy()->addHours(config('tickabo.offline.snapshot_ttl_hours'));

        $tickets = DB::table('ticket_credentials as c')
            ->join('tickets as t', 't.id', '=', 'c.ticket_id')
            ->join('ticket_types as tt', 'tt.id', '=', 't.ticket_type_id')
            ->where('t.event_id', $event->id)
            ->where('c.status', 'active')
            ->whereIn('t.status', [Ticket::STATUS_ISSUED, Ticket::STATUS_CONSUMED])
            ->get(['c.credential_hash as h', 't.public_code as code', 'tt.name as type', 't.ticket_type_id as type_id', 't.status as status'])
            ->map(fn ($r) => ['h' => $r->h, 'code' => $r->code, 'type' => $r->type, 'type_id' => $r->type_id, 'used' => $r->status === Ticket::STATUS_CONSUMED])
            ->all();

        $payload = json_encode([
            'v' => 1,
            'snapshot_id' => (string) Str::uuid7(),
            'device_id' => $device->id,
            'event_id' => $event->id,
            'gate_ids' => [$gate->id],
            'issued_to' => $staff->id,
            'issued_at' => $issuedAt->toIso8601ZuluString('millisecond'),
            'expires_at' => $expiresAt->toIso8601ZuluString('millisecond'),
            // Task 16 (OD-032), additive (v stays 1): the device refuses scans after validation_cutoff_at using its
            // own clock. Null = no cutoff. A snapshot without these keys (issued before Task 16) keeps the old rules.
            'event_ends_at' => $event->ends_at?->copy()->utc()->toIso8601ZuluString('millisecond'),
            'validation_grace_minutes' => $event->validation_grace_minutes,
            'validation_cutoff_at' => $event->validationCutoff()?->toIso8601ZuluString('millisecond'),
            // OD-049, additive (v stays 1): which gates admit which ticket categories, so the device can
            // refuse a wrong-gate scan while offline. Only types that have bindings appear; [] when the
            // event has no bindings at all (legacy: the device keeps the old behaviour). The server
            // re-checks on sync and its answer is the one that counts.
            'gate_map' => $this->gates->gateMapForEvent($event->id),
            'tickets' => $tickets,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $sk = $this->secretKey();

        return [
            'payload' => base64_encode($payload),
            'signature' => base64_encode(sodium_crypto_sign_detached($payload, $sk)),
            'public_key' => base64_encode(sodium_crypto_sign_publickey_from_secretkey($sk)),
            'expires_at' => $expiresAt->toIso8601ZuluString(),
        ];
    }

    /** @return array<string,mixed>|null decoded payload if the server signature is valid */
    public function verify(string $payloadB64, string $signatureB64): ?array
    {
        $payload = base64_decode($payloadB64, true);
        $sig = base64_decode($signatureB64, true);
        if ($payload === false || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }
        $pk = sodium_crypto_sign_publickey_from_secretkey($this->secretKey());
        if (! sodium_crypto_sign_verify_detached($sig, $payload, $pk)) {
            return null;
        }
        $data = json_decode($payload, true);

        return is_array($data) ? $data : null;
    }

    /**
     * OD-032: true when the snapshot carries the validation-cutoff fields (issued after Task 16).
     * Older snapshots have no such key and are validated under the previous rules until they refresh.
     */
    public function hasCutoffFields(array $snapshot): bool
    {
        return array_key_exists('validation_cutoff_at', $snapshot);
    }

    /** True when $at lies inside the snapshot's window and the window is no longer than the TTL cap. */
    public function coversTime(array $snapshot, Carbon $at): bool
    {
        try {
            $issued = Carbon::parse((string) ($snapshot['issued_at'] ?? ''));
            $expires = Carbon::parse((string) ($snapshot['expires_at'] ?? ''));
        } catch (\Throwable) {
            return false;
        }
        if (empty($snapshot['issued_at']) || empty($snapshot['expires_at'])) {
            return false;
        }
        $maxHours = config('tickabo.offline.snapshot_ttl_hours');

        return $issued->lte($expires)
            && $issued->diffInSeconds($expires) <= $maxHours * 3600
            && $at->betweenIncluded($issued, $expires)
            && $issued->lte(now()->addMinutes(5)); // a snapshot cannot be issued in the future
    }

    /**
     * Task 6: the PUBLIC verification key (base64), pinned into the scanner page so the PWA does not have to
     * trust the key that arrives alongside a snapshot. Null when the signing key is not configured.
     */
    public function publicKey(): ?string
    {
        $key = base64_decode((string) config('tickabo.offline.snapshot_signing_secret_key'), true);

        return $key !== false && strlen($key) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
            ? base64_encode(sodium_crypto_sign_publickey_from_secretkey($key))
            : null;
    }

    private function secretKey(): string
    {
        $key = base64_decode((string) config('tickabo.offline.snapshot_signing_secret_key'), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('OFFLINE_SNAPSHOT_SIGNING_SECRET_KEY is missing or invalid. Run: php artisan tickabo:snapshot-key');
        }

        return $key;
    }
}
