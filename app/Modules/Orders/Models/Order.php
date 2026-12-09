<?php

namespace App\Modules\Orders\Models;

use App\Support\PublicCode;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    use HasUuids;

    /** OD-026: hosted-checkout URL from the payment driver, set at creation only. Never stored. */
    public ?string $paymentRedirectUrl = null;

    /** Task 18 (OD-033): true when POST /api/orders answered with an existing order for a repeated Idempotency-Key. Never stored. */
    public bool $idempotentReplay = false;

    public const STATUS_PENDING_PAYMENT = 'pending_payment';
    public const STATUS_PAID = 'paid';
    public const STATUS_PAYMENT_FAILED = 'payment_failed';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_PAYMENT_REVIEW = 'payment_review';
    // Task 4. orders.status is a plain string(20) column, so no migration is needed.
    public const STATUS_CANCELLED = 'cancelled'; // customer cancelled while pending_payment
    public const STATUS_REFUNDED = 'refunded';   // organizer/admin refund (A7)

    // Task 28 (OD-035): buyer_* are set only on a guest order (user_id NULL); an account order leaves them NULL.
    // OD-043: an account order carries its own per-order phone in contact_phone instead.
    protected $fillable = ['user_id', 'buyer_name', 'buyer_email', 'buyer_phone', 'contact_phone', 'event_id', 'status', 'currency', 'total_minor',
        // Brief F point 16: platform-fee snapshot (minor units) taken at placement through PlatformFeeResolver.
        'platform_fee_minor', 'admin_complimentary', 'issued_for_name', 'issued_for_phone', 'issued_for_email'];

    protected function casts(): array
    {
        return ['total_minor' => 'integer', 'platform_fee_minor' => 'integer', 'paid_at' => 'datetime', 'admin_complimentary' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::creating(function (Order $o) {
            $o->public_code = PublicCode::unique('OR', 10, fn ($c) => static::query()->where('public_code', $c)->exists());
        });
    }

    /** Task 28 (OD-035): bought without an account. */
    public function isGuest(): bool
    {
        return $this->user_id === null;
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }
}
