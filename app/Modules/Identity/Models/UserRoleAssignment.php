<?php

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserRoleAssignment extends Model
{
    use HasUuids;

    public const SCOPE_ORGANIZER = 'organizer';

    protected $fillable = ['user_id', 'role_id', 'scope_type', 'scope_id', 'permissions', 'granted_by', 'revoked_at'];

    protected function casts(): array
    {
        return ['permissions' => 'array', 'revoked_at' => 'datetime'];
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->whereNull('revoked_at');
    }
}
