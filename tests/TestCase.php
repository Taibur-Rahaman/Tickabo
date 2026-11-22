<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\BuildsTickabo;

abstract class TestCase extends BaseTestCase
{
    use BuildsTickabo;

    protected function setUp(): void
    {
        parent::setUp();
        // Secrets are generated per run so no secret value is ever committed, even a test one.
        config([
            'tickabo.payments.simulated.secret' => bin2hex(random_bytes(32)),
            'tickabo.tickets.qr_secret' => bin2hex(random_bytes(32)),
            'tickabo.offline.snapshot_signing_secret_key' => base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())),
        ]);
        $this->app->forgetInstance(\App\Modules\Orders\Payments\PaymentGateway::class);
    }
}
