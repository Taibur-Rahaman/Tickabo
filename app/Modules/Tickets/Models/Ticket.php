<?php

namespace App\Modules\Tickets\Models;

use App\Modules\Inventory\Models\TicketType;
use App\Support\PublicCode;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Ticket extends Model
{
    use HasUuids;

    public const STATUS_ISSUED = 'issued';
    public const STATUS_CONSUMED = 'consumed';
    public const STATUS_REFUNDED = 'refunded';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_REVOKED = 'revoked';

    // Task 10: email delivery status (tickets.email_status). NULL = never attempted (issued before Task 10).
    // Only TicketEmailDelivery writes these; they are deliberately not fillable.
    public const EMAIL_PENDING = 'pending';
    public const EMAIL_SENT = 'sent';
    public const EMAIL_FAILED = 'failed';

    protected $fillable = ['event_id', 'ticket_type_id', 'order_id', 'order_item_id', 'sequence', 'holder_user_id', 'status', 'issued_at', 'theme_snapshot'];

    protected function casts(): array
    {
        return ['issued_at' => 'datetime', 'consumed_at' => 'datetime', 'sequence' => 'integer', 'email_sent_at' => 'datetime', 'theme_snapshot' => 'array'];
    }

    protected static function booted(): void
    {
        static::creating(function (Ticket $t) {
            // Public code is random and independent of the credential; knowing it grants nothing.
            $t->public_code = PublicCode::unique('TK', 10, fn ($c) => static::query()->where('public_code', $c)->exists());
        });
    }

    public function ticketType(): BelongsTo
    {
        return $this->belongsTo(TicketType::class);
    }
}
