<?php

namespace App\Modules\Events\Models;

use App\Modules\Events\Services\EventListCache;
use App\Modules\Inventory\Models\TicketType;
use App\Support\PublicCode;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class Event extends Model
{
    use HasUuids;

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_CANCELLED = 'cancelled'; // terminal: never public, never republished

    // Task 16 (OD-032): tickets stop validating once now > ends_at + validation_grace_minutes.
    public const DEFAULT_VALIDATION_GRACE_MINUTES = 120;
    public const MAX_VALIDATION_GRACE_MINUTES = 1440; // 24h, the same cap as an offline snapshot

    // OD-046: public discovery category, organizer-set. NULL = uncategorised (listed under "all" only, never under a category).
    public const CATEGORIES = ['concert', 'show', 'meetup', 'workshop', 'conference', 'run', 'theatre', 'other'];

    protected $attributes = ['status' => self::STATUS_DRAFT, 'timezone' => 'Asia/Dhaka', 'validation_grace_minutes' => self::DEFAULT_VALIDATION_GRACE_MINUTES];

    protected $fillable = ['organizer_id', 'title', 'description', 'venue', 'timezone', 'starts_at', 'ends_at', 'validation_grace_minutes', 'status', 'created_by', 'category',
        // Brief H, H-B1: header lines overlaid on the ticket artwork (season / tagline / artists).
        'season_line', 'tagline', 'artists_line',
        // Brief F point 16: per-event platform-fee discount (admin only, never public). Null on both = default 10%.
        'platform_fee_percent_override', 'platform_fee_discount_amount_minor'];

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'validation_grace_minutes' => 'integer', 'ticket_theme_colors' => 'array',
            'platform_fee_percent_override' => 'decimal:2', 'platform_fee_discount_amount_minor' => 'integer'];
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

    /** The organizer that owns this event (organizers table: name + status only — no bio/contact stored). */
    public function organizer(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Identity\Models\Organizer::class, 'organizer_id');
    }

    public function gates(): HasMany
    {
        return $this->hasMany(Gate::class);
    }

    public function ticketTypes(): HasMany
    {
        return $this->hasMany(TicketType::class);
    }

    /** Every approval request filed for this event, oldest first (usually one). */
    public function approvalRequests(): HasMany
    {
        return $this->hasMany(EventApprovalRequest::class);
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    /**
     * Task 28 (OD-035): the event is over: past its end time, or past its start time when it has no end time.
     * Guest checkout refuses such an event; one in progress still sells (door sales).
     */
    public function isOver(?CarbonInterface $at = null): bool
    {
        $last = $this->ends_at ?? $this->starts_at;

        return $last !== null && ($at ?? now())->gt($last);
    }

    /**
     * OD-032: the last instant a ticket for this event can validate (UTC), i.e. ends_at + grace.
     * Null when the event has no end time: then there is no cutoff (previous behaviour).
     */
    public function validationCutoff(): ?CarbonInterface
    {
        if ($this->ends_at === null) {
            return null;
        }
        $grace = $this->validation_grace_minutes ?? self::DEFAULT_VALIDATION_GRACE_MINUTES;

        return $this->ends_at->copy()->utc()->addMinutes(max(0, (int) $grace));
    }

    /** True when $at (default: now, server clock) is strictly after the validation cutoff. */
    public function validationHasEnded(?CarbonInterface $at = null): bool
    {
        $cutoff = $this->validationCutoff();

        return $cutoff !== null && ($at ?? now())->gt($cutoff);
    }
}
