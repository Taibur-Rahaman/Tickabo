<?php

namespace App\Modules\Tickets\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Stores only the SHA-256 hash of the opaque QR credential. */
class TicketCredential extends Model
{
    use HasUuids;

    protected $fillable = ['ticket_id', 'credential_hash', 'version', 'status', 'active_ticket_id'];

    protected $hidden = ['credential_hash'];

    protected function casts(): array
    {
        return ['revoked_at' => 'datetime', 'version' => 'integer'];
    }
}
