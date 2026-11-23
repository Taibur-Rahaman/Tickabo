<?php

namespace App\Modules\Orders\Payments;

use LogicException;

/** A registered driver is mis-built or declares capabilities it cannot honour. A configuration bug: fail loudly. */
final class InvalidPaymentDriver extends LogicException {}
