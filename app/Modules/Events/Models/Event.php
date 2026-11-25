<?php

namespace App\Modules\Events\Models;

use App\Modules\Events\Services\EventListCache;
use App\Modules\Inventory\Models\TicketType;
use App\Support\PublicCode;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Event extends Model
{
    use HasUuids;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_CANCELLED = 'cancelled'; // terminal: never public, never republished

    protected $attributes = ['status' => self::STATUS_DRAFT, 'timezone' => 'Asia/Dhaka'];

    protected $fillable = ['organizer_id', 'title', 'venue', 'timezone', 'starts_at', 'ends_at', 'status', 'created_by'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // OD-028: any event write refreshes the cached public list, after the transaction commits (so a reader
        // can never re-cache the old row under the new generation). Runs at once when there is no transaction.
        $refreshList = fn () => DB::afterCommit(fn () => EventListCache::invalidate());
        static::saved($refreshList);
        static::deleted($refreshList);

        static::creating(function (Event $event) {
            // Always server-generated; never accepted from a request.
            $event->public_code = PublicCode::unique('EV', 6, fn ($c) => static::query()->where('public_code', $c)->exists());
        });
    }

    public function gates(): HasMany
    {
        return $this->hasMany(Gate::class);
    }

    public function ticketTypes(): HasMany
    {
        return $this->hasMany(TicketType::class);
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }
}
