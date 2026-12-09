<?php

namespace App\Modules\Orders\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Task 27 (OD-034): one gateway's settings as saved by a Super Admin. Passwords are Crypt-encrypted strings and are
 * hidden from every serialization; read them only through GatewaySettings, which decrypts in memory.
 */
class PaymentGatewaySetting extends Model
{
    public const MODE_SANDBOX = 'sandbox';

    public const MODE_LIVE = 'live';

    public const MODES = [self::MODE_SANDBOX, self::MODE_LIVE];

    protected $fillable = [
        'gateway', 'enabled', 'mode', 'sandbox_merchant_id', 'sandbox_password_encrypted', 'live_merchant_id',
        'live_password_encrypted', 'charge_percent', 'customer_pays_charge', 'timeout_seconds',
        'sandbox_test_passed_at', 'sandbox_tested_merchant_id',
        // Brief F point 17(b): the last passing live connection test.
        'live_test_passed_at', 'live_tested_merchant_id',
    ];

    /** Never serialized, logged or returned. */
    protected $hidden = ['sandbox_password_encrypted', 'live_password_encrypted', 'sandbox_merchant_id', 'live_merchant_id', 'sandbox_tested_merchant_id', 'live_tested_merchant_id'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'customer_pays_charge' => 'boolean',
            'timeout_seconds' => 'integer',
            'charge_percent' => 'decimal:2',
            'sandbox_test_passed_at' => 'datetime',
            'live_test_passed_at' => 'datetime',
        ];
    }
}
