<?php

namespace App\Modules\Tickets\Services;

use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Models\TicketCredential;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * QR credential construction (OD-014 / A6, PM decision 2026-11-23):
 *
 *   raw = base64url( first 32 bytes of HMAC-SHA256( qr_secret, ticket_id . ':' . version ) )   // 43 chars
 *
 * - Opaque: without qr_secret nobody can compute it, from the public ticket code or anything else. No PII.
 * - Deterministic: the server can re-derive the same QR for the owner's account page (reveal()), so the
 *   ticket can be shown again without storing the raw value.
 * - Stored value is SHA-256(raw) only. The raw value is never stored or logged.
 * - rotate() bumps the version: the old hash is revoked, the new version derives a different credential.
 * - Offline snapshots and the scanner keep using the stored hash; they never need qr_secret.
 *
 * qr_secret (TICKET_QR_SECRET) must be generated per environment. Changing it makes every outstanding
 * QR un-derivable (reveal() refuses), so treat it like the payment secret.
 */
final class CredentialService
{
    public const PATTERN = '/^[A-Za-z0-9_-]{43}$/';

    public static function hash(string $raw): string
    {
        return hash('sha256', $raw);
    }

    public static function isWellFormed(string $raw): bool
    {
        return (bool) preg_match(self::PATTERN, $raw);
    }

    /** Issues version 1. Returns the raw value, which the caller must never store or log. */
    public function issue(Ticket $ticket): string
    {
        return $this->create($ticket, 1);
    }

    /** Revokes the active credential and issues the next version. Returns the new raw value. */
    public function rotate(Ticket $ticket): string
    {
        return DB::transaction(function () use ($ticket) {
            $current = TicketCredential::query()->where('ticket_id', $ticket->id)->lockForUpdate()->orderByDesc('version')->get();
            foreach ($current->where('status', 'active') as $c) {
                $c->forceFill(['status' => 'revoked', 'active_ticket_id' => null, 'revoked_at' => now()])->save();
            }

            return $this->create($ticket, ((int) $current->max('version')) + 1);
        });
    }

    /**
     * Re-derives the raw credential of the ticket's ACTIVE version. Only the owner ticket endpoint calls this.
     * Returns null when the ticket has no active credential (e.g. refunded). Throws if the stored hash no
     * longer matches (qr_secret changed): better to refuse than to show a QR that will not scan.
     */
    public function reveal(Ticket $ticket): ?string
    {
        $active = TicketCredential::query()->where('ticket_id', $ticket->id)->where('status', 'active')->first();
        if (! $active) {
            return null;
        }
        $raw = $this->derive($ticket->id, (int) $active->version);
        if (! hash_equals($active->credential_hash, self::hash($raw))) {
            throw new RuntimeException('Stored credential does not match TICKET_QR_SECRET; was the secret changed?');
        }

        return $raw;
    }

    /** Active version number (for audit: log the ticket code + version, never the credential). */
    public function activeVersion(Ticket $ticket): ?int
    {
        $v = TicketCredential::query()->where('ticket_id', $ticket->id)->where('status', 'active')->value('version');

        return $v === null ? null : (int) $v;
    }

    private function create(Ticket $ticket, int $version): string
    {
        $raw = $this->derive($ticket->id, $version);
        TicketCredential::create([
            'ticket_id' => $ticket->id,
            'credential_hash' => self::hash($raw),
            'version' => $version,
            'status' => 'active',
            'active_ticket_id' => $ticket->id,
        ]);

        return $raw;
    }

    private function derive(string $ticketId, int $version): string
    {
        $mac = hash_hmac('sha256', $ticketId.':'.$version, $this->secret(), true);

        return rtrim(strtr(base64_encode(substr($mac, 0, 32)), '+/', '-_'), '=');
    }

    private function secret(): string
    {
        $secret = config('tickabo.tickets.qr_secret');
        if (! is_string($secret) || strlen($secret) < 32) {
            throw new RuntimeException('TICKET_QR_SECRET is not configured (min 32 characters). Generate one per environment, e.g. `openssl rand -hex 32`.');
        }

        return $secret;
    }
}
