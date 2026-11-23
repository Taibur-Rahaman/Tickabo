<?php

namespace App\Modules\Orders\Payments;

use InvalidArgumentException;

/** PAYMENT_DRIVER (or a payment's provider) names a driver that is not registered. Never falls back silently. */
final class UnknownPaymentDriver extends InvalidArgumentException {}
