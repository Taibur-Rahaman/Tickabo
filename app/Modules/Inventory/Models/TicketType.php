<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Events\Models\Event;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TicketType extends Model
{
    use HasUuids;

    public const STATUS_ON_SALE = 'on_sale';
    public const STATUS_INACTIVE = 'inactive'; // deactivated: not sold, not listed publicly

    protected $attributes = ['is_complimentary' => false, 'reserved_quantity' => 0, 'sold_quantity' => 0, 'currency' => 'BDT', 'max_per_order' => 10, 'status' => 'on_sale'];

    // reserved_quantity / sold_quantity are deliberately NOT fillable: only InventoryService moves them.
    protected $fillable = ['event_id', 'name', 'price_minor', 'is_complimentary', 'currency', 'total_quantity', 'max_per_order', 'sale_starts_at', 'sale_ends_at', 'status'];

    protected function casts(): array
    {
        return [
            'price_minor' => 'integer',
            'is_complimentary' => 'boolean',
            'total_quantity' => 'integer',
            'reserved_quantity' => 'integer',
            'sold_quantity' => 'integer',
            'max_per_order' => 'integer',
            'sale_starts_at' => 'datetime',
            'sale_ends_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * OD-019: a complimentary type is a normal type whose price is 0. The flag is derived from the price
     * on every write (never taken from a client) and the database enforces price 0 <=> complimentary.
     */
    public static function isComplimentaryPrice(int $priceMinor): bool
    {
        return $priceMinor === 0;
    }

    /** Always computed from authoritative counters; never accepted from a client. */
    public function available(): int
    {
        return max(0, $this->total_quantity - $this->reserved_quantity - $this->sold_quantity);
    }

    public function isOnSale(?\DateTimeInterface $at = null): bool
    {
        $at ??= now();

        return $this->status === 'on_sale'
            && ($this->sale_starts_at === null || $this->sale_starts_at <= $at)
            && ($this->sale_ends_at === null || $this->sale_ends_at > $at);
    }
}
