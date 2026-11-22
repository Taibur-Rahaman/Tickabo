<?php

namespace App\Modules\Tickets\Services;

use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Models\TicketCredential;
use Illuminate\Support\Facades\DB;

/**
 * QR credential = 256 bits from a CSPRNG, base64url-encoded (43 chars). It is independent of the
 * public ticket code and contains no personal data. Only SHA-256(credential) is stored.
 *
 * Plain SHA-256 (not a keyed HMAC) is deliberate: with 256-bit random inputs, brute-forcing the hash
 * is infeasible, and an unkeyed hash lets signed offline snapshots carry hashes that the scanner can
 * check locally without holding a server secret.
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

    /** Issues the first credential. Returns the raw value, which the caller must never store or log. */
    public function issue(Ticket $ticket): string
    {
        return $this->create($ticket, 1);
    }

    /** Revokes the active credential and issues a new version (e.g. lost ticket). Returns the raw value. */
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

    private function create(Ticket $ticket, int $version): string
    {
        $raw = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        TicketCredential::create([
            'ticket_id' => $ticket->id,
            'credential_hash' => self::hash($raw),
            'version' => $version,
            'status' => 'active',
            'active_ticket_id' => $ticket->id,
        ]);

        return $raw;
    }
}
