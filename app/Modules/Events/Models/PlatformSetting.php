<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Phase 3.1 (OD-037): one platform-wide setting per row (key/value). The only key in v1 is
 * `event_opening_fee_bdt` — the admin-set event-opening fee in taka. The fee amount is TBD by
 * the admin (owner decision still open); until it is set the fee is 0 and approval is still
 * required but no fee is charged. Follows the PaymentGatewaySetting pattern (DB-backed,
 * Super-Admin-only writes); unlike gateway settings there is no secret here, so the value
 * is stored in plain text.
 */
class PlatformSetting extends Model
{
    /** The event-opening fee in taka (integer, >= 0). */
    public const FEE_KEY = 'event_opening_fee_bdt';

    protected $fillable = ['key', 'value'];

    /**
     * The current event-opening fee in taka. DB row wins; otherwise the config fallback
     * (`tickabo.event_opening_fee_bdt`, env EVENT_OPENING_FEE_BDT, default 0). Never negative.
     */
    public static function feeBdt(): int
    {
        $row = static::query()->where('key', self::FEE_KEY)->first();

        return max(0, (int) ($row !== null ? $row->value : config('tickabo.event_opening_fee_bdt', 0)));
    }
}
