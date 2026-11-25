<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * OD-030: a Gate Code lets whoever holds it join one gate of one event as staff. Issuing it is the
 * organizer's approval. Only code_hash is stored; the plain code is shown once, at issuance.
 */
class GateCode extends Model
{
    use HasUuids;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_REVOKED = 'revoked';
    public const STATUS_REPLACED = 'replaced';

    protected $attributes = ['status' => self::STATUS_ACTIVE, 'join_count' => 0];

    protected $fillable = [];

    protected $hidden = ['code_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'revoked_at' => 'datetime', 'join_count' => 'integer'];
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
