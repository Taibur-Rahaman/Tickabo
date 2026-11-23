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
            'tickabo.payments.drivers.simulated.secret' => $paymentSecret = bin2hex(random_bytes(32)),
            'tickabo.payments.simulated.secret' => $paymentSecret, // deprecated alias, mirrored like the real config
            'tickabo.tickets.qr_secret' => bin2hex(random_bytes(32)),
            'tickabo.offline.snapshot_signing_secret_key' => base64_encode(sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())),
        ]);
        $this->app->forgetInstance(\App\Modules\Orders\Payments\PaymentGateway::class);
        $this->app->forgetInstance(\App\Modules\Orders\Payments\PaymentGatewayManager::class);
    }

    /** OD-026: every payment created anywhere in the suite must record the driver that created it. */
    protected function tearDown(): void
    {
        if (isset($this->app) && \Illuminate\Support\Facades\Schema::hasTable('payments')) {
            $missing = \Illuminate\Support\Facades\DB::table('payments')->where(fn ($q) => $q->whereNull('provider')->orWhere('provider', ''))->count();
            $this->assertSame(0, $missing, 'A payment was created without its provider (OD-026).');
        }
        parent::tearDown();
    }
}
