<?php

namespace App\Modules\Orders\Payments;

use RuntimeException;

/** Thrown by RefundsPayments::refund() when the provider refuses or cannot confirm the refund. */
final class RefundFailed extends RuntimeException {}
