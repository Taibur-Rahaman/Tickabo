<?php

namespace App\Modules\Validation\Services;

use RuntimeException;

/** @internal Signals that another scan consumed the ticket first. */
final class LostRace extends RuntimeException {}
