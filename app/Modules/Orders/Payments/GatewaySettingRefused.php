<?php

namespace App\Modules\Orders\Payments;

use RuntimeException;

/** Task 27 (OD-034): a panel save or test the rules refuse (422). The message never contains a credential value. */
final class GatewaySettingRefused extends RuntimeException
{
    public const NOT_EDITABLE = 'not_editable';

    public const SLOT_NOT_AVAILABLE = 'driver_not_available';

    public const TEST_NOT_AVAILABLE = 'test_not_available';

    public const REENTRY_REQUIRED = 'password_reentry_required';

    public const LIVE_NEEDS_SANDBOX_TEST = 'live_requires_sandbox_test';

    public const LIVE_CREDENTIALS_MISSING = 'live_credentials_missing';

    public const SANDBOX_CREDENTIALS_MISSING = 'sandbox_credentials_missing';

    public const NEEDS_REENTRY = 'password_needs_reentry';

    public function __construct(public readonly string $reason, public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
