<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * OD-030: a Gate Code lets whoever holds it join one gate of one event as staff. Issuing it is the
 * organizer's approval. The join check uses code_hash only. Brief E §7: the code is also kept encrypted
 * (code_encrypted, app key) so the organizer can see and copy an active code at any time.
 */
class GateCode extends Model
{
    use HasUuids;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';
    public const STATUS_REPLACED = 'replaced';

    protected $attributes = ['status' => self::STATUS_ACTIVE, 'join_count' => 0];

    protected $fillable = [];

    protected $hidden = ['code_hash', 'code_encrypted'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'revoked_at' => 'datetime', 'join_count' => 'integer', 'code_encrypted' => 'encrypted'];
    }

    public function isUsable(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->expires_at->isFuture();
    }

    /** What the organizer sees: never the code or its hash. */
    public function state(): string
    {
        return $this->status === self::STATUS_ACTIVE && ! $this->expires_at->isFuture() ? 'expired' : $this->status;
    }
}
