<?php

namespace App\Modules\Orders\Models;

use Illuminate\Database\Eloquent\Model;

/** Task 27 (OD-034): one gateway offered by one event. Written only by EventGatewaySelection. */
class EventPaymentGateway extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['event_id', 'gateway'];
}
