<?php

namespace Tests\Feature\Payments;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Models\PaymentGatewaySetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Brief F point 17: live credentials did not work. The save now flips the mode to Live when live
 * credentials are typed in the save (and the sandbox test has passed), and a live-connection test exists.
 * Every credential here is an obviously fake placeholder, never a published value; the provider is
 * Http::fake() only (stray requests are refused).
 */
class PaymentGatewayLiveTest extends TestCase
{
    use RefreshDatabase;

    private const DB_MERCHANT = 'test-db-merchant-02';

    private const DB_PASSWORD = 'test-db-password-02';

    private const LIVE_MERCHANT = 'test-live-merchant-03';

    private const LIVE_PASSWORD = 'test-live-password-03';

    /** live merchant ids the fake live host accepts on Transaction Status */
    private array $goodLiveMerchants = [];

    private bool $liveDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://tickabo.test', 'tickabo.payments.drivers.paystation' => null]);
        Http::preventStrayRequests();
        Http::fake([
            'sandbox.paystation.com.bd/transaction-status' => function (HttpRequest $r) {
                return Http::response(['status_code' => '2001', 'status' => 'failed', 'message' => 'Transaction not found.']);
            },
            'api.paystation.com.bd/transaction-status' => function (HttpRequest $r) {
                if ($this->liveDown) {
                    throw new ConnectionException('timed out');
                }
                if (! in_array($r->header('merchantId')[0] ?? null, $this->goodLiveMerchants, true)) {
                    return Http::response(['status_code' => '2001', 'status' => 'failed', 'message' => 'Invalid Token.']);
                }

                return Http::response(['status_code' => '2001', 'status' => 'failed', 'message' => 'Transaction not found.']);
            },
        ]);
    }

    private function admin(): User
    {
        return $this->user(Role::SUPER_ADMIN);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function putGateway(User $u, array $body, string $gateway = 'paystation')
    {
        return $this->as($u)->putJson("/api/admin/payment-gateways/{$gateway}", $body);
    }

    private function saveSandbox(User $admin): void
    {
        $this->putGateway($admin, ['sandbox_merchant_id' => self::DB_MERCHANT, 'sandbox_password' => self::DB_PASSWORD,
            'enabled' => true])->assertOk();
    }

    private function passSandboxTest(User $admin): void
    {
        $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection')->assertOk();
    }

    // --------------------------------------------------------------- 17(a) the flip

    public function test_saving_live_credentials_flips_the_mode_to_live(): void
    {
        config(['tickabo.rate_limits.gateway_test_per_minute' => 50]);
        $admin = $this->admin();
        $this->saveSandbox($admin);
        $this->passSandboxTest($admin);

        // Exactly what the owner's browser sends: mode left at "sandbox", live credentials typed.
        $this->putGateway($admin, ['mode' => 'sandbox', 'live_merchant_id' => self::LIVE_MERCHANT, 'live_password' => self::LIVE_PASSWORD])
            ->assertOk()->assertJsonPath('data.mode', 'live')
            ->assertJsonPath('data.modes.live.password_configured', true)
            ->assertJsonPath('data.modes.live.merchant_id_configured', true)
            ->assertJsonPath('data.live_ready', true)
            ->assertJsonPath('data.live_blocked_reason', null);
        $row = PaymentGatewaySetting::query()->first();
        $this->assertSame('live', $row->mode);
        $this->assertSame(self::LIVE_MERCHANT, $row->live_merchant_id);
        $this->assertSame(self::LIVE_PASSWORD, Crypt::decryptString($row->live_password_encrypted));
    }

    public function test_live_save_without_a_sandbox_test_keeps_sandbox_and_says_why(): void
    {
        $admin = $this->admin();
        $this->saveSandbox($admin);
        // No sandbox test has passed yet.

        $res = $this->putGateway($admin, ['live_merchant_id' => self::LIVE_MERCHANT, 'live_password' => self::LIVE_PASSWORD])
            ->assertOk()->assertJsonPath('data.mode', 'sandbox')
            ->assertJsonPath('data.live_blocked_reason', 'live_requires_sandbox_test')
            ->assertJsonPath('data.live_ready', false);
        // The credentials DID persist (the old bug was a silent no-op); only the flip is blocked.
        $res->assertJsonPath('data.modes.live.password_configured', true);
        $this->assertSame('sandbox', PaymentGatewaySetting::query()->first()->mode);
    }

    public function test_live_save_with_a_missing_merchant_id_keeps_sandbox_and_says_why(): void
    {
        config(['tickabo.rate_limits.gateway_test_per_minute' => 50]);
        $admin = $this->admin();
        $this->saveSandbox($admin);
        $this->passSandboxTest($admin);

        $this->putGateway($admin, ['live_password' => self::LIVE_PASSWORD])->assertOk()
            ->assertJsonPath('data.mode', 'sandbox')
            ->assertJsonPath('data.live_blocked_reason', 'live_credentials_missing');
    }

    public function test_an_ordinary_save_never_flips_on_stored_credentials_alone(): void
    {
        config(['tickabo.rate_limits.gateway_test_per_minute' => 50]);
        $admin = $this->admin();
        $this->saveSandbox($admin);
        // Stage the live credentials while the sandbox test has not passed yet: no flip.
        $this->putGateway($admin, ['live_merchant_id' => self::LIVE_MERCHANT, 'live_password' => self::LIVE_PASSWORD])->assertOk()
            ->assertJsonPath('data.mode', 'sandbox');
        $this->passSandboxTest($admin);

        // Now the gateway is live-ready — but a save that types no live password must NOT flip it.
        $this->putGateway($admin, ['charge_percent' => 2])->assertOk()->assertJsonPath('data.mode', 'sandbox');
        $this->putGateway($admin, ['timeout_seconds' => 20])->assertOk()->assertJsonPath('data.mode', 'sandbox');
        $this->assertSame('sandbox', PaymentGatewaySetting::query()->first()->mode);
    }

    // --------------------------------------------------------------- 17(b) the live test

    public function test_live_connection_test_is_live_only_never_charges_and_records_only_a_pass(): void
    {
        config(['tickabo.rate_limits.gateway_test_per_minute' => 50]);
        $admin = $this->admin();
        $this->saveSandbox($admin);
        $this->putGateway($admin, ['live_merchant_id' => self::LIVE_MERCHANT, 'live_password' => self::LIVE_PASSWORD])->assertOk();

        // Bad live merchant: 422 with the provider code only, nothing recorded.
        $bad = $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection-live')->assertUnprocessable()
            ->assertJsonPath('reason', 'test_failed')->assertJsonPath('data.provider_code', '2001')->assertJsonPath('data.passed', false)
            ->assertJsonPath('data.checked', 'reachability_and_merchant_id_live')->assertJsonPath('data.password_checked', false);
        $this->assertNull(PaymentGatewaySetting::query()->first()->live_test_passed_at);

        // Unreachable live host: fails cleanly.
        $this->liveDown = true;
        $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection-live')->assertUnprocessable()
            ->assertJsonPath('data.provider_code', 'unreachable');
        $this->liveDown = false;

        // Good live merchant: a "not found" answer for a synthetic invoice is a pass.
        $this->goodLiveMerchants = [self::LIVE_MERCHANT];
        $good = $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection-live')->assertOk()
            ->assertJsonPath('data.passed', true)->assertJsonPath('data.password_checked', false)
            ->assertJsonPath('data.checked', 'reachability_and_merchant_id_live');
        $row = PaymentGatewaySetting::query()->first();
        $this->assertNotNull($row->live_test_passed_at);
        $this->assertSame(self::LIVE_MERCHANT, $row->live_tested_merchant_id);

        // Only the live status call, never initiate-payment and never the sandbox host.
        // (The unreachable attempt throws before it is recorded, as in the sandbox test.)
        $requests = collect(Http::recorded())->map(fn ($p) => $p[0]);
        $this->assertCount(2, $requests);
        foreach ($requests as $r) {
            $this->assertSame('https://api.paystation.com.bd/transaction-status', $r->url());
            $this->assertMatchesRegularExpression('/^TKBTEST-[0-9A-F]{12}$/', $r['invoice_number']);
            $this->assertArrayNotHasKey('password', $r->data());
            $this->assertSame([self::LIVE_MERCHANT], $r->header('merchantId'));
        }
        $this->assertSame(0, Order::query()->count() + Payment::query()->count());

        // The live test does not flip the mode and does not touch the sandbox test record.
        $this->assertSame('sandbox', PaymentGatewaySetting::query()->first()->mode);
        $this->assertNull(PaymentGatewaySetting::query()->first()->sandbox_test_passed_at);

        $tested = DB::table('audit_logs')->where('action', 'payment_gateway.tested')->orderBy('id')->get()
            ->map(fn ($a) => json_decode($a->metadata, true));
        $this->assertSame(['failed', 'failed', 'passed'], $tested->pluck('result')->all());
        $this->assertSame(['live', 'live', 'live'], $tested->pluck('mode')->all());

        $haystack = $bad->getContent().$good->getContent();
        $this->assertStringNotContainsString(self::LIVE_PASSWORD, $haystack);
        $this->assertStringNotContainsString(self::LIVE_MERCHANT, $haystack);
    }

    public function test_live_test_needs_live_credentials_and_a_driver(): void
    {
        $admin = $this->admin();
        $this->saveSandbox($admin);
        // No live credentials at all.
        $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection-live')->assertUnprocessable()
            ->assertJsonPath('reason', 'live_credentials_missing');
        // A slot gateway has no verified non-charging call.
        $this->as($admin)->postJson('/api/admin/payment-gateways/sslcommerz/test-connection-live')->assertUnprocessable()
            ->assertJsonPath('reason', 'test_not_available');
    }

    public function test_live_test_is_super_admin_only_and_rate_limited(): void
    {
        config(['tickabo.rate_limits.gateway_test_per_minute' => 2, 'cache.default' => 'array']);
        $admin = $this->admin();
        $this->saveSandbox($admin);
        $this->putGateway($admin, ['live_merchant_id' => self::LIVE_MERCHANT, 'live_password' => self::LIVE_PASSWORD])->assertOk();
        $this->goodLiveMerchants = [self::LIVE_MERCHANT];

        $this->as($this->user(Role::ADMIN))->postJson('/api/admin/payment-gateways/paystation/test-connection-live')->assertForbidden();
        $this->as($this->user(Role::CUSTOMER))->postJson('/api/admin/payment-gateways/paystation/test-connection-live')->assertForbidden();

        $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection-live')->assertOk();
        $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection-live')->assertOk();
        $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection-live')->assertStatus(429);
    }

    // --------------------------------------------------------------- 17(c) page defects

    public function test_gateway_page_has_live_test_button_and_fixed_labels(): void
    {
        $blade = file_get_contents(resource_path('views/admin-payment-gateways.blade.php'));
        $this->assertStringContainsString('testLiveBtn', $blade);
        $this->assertStringContainsString('liveTestResult', $blade);
        $this->assertStringContainsString('cred-label', $blade);

        $js = file_get_contents(public_path('admin-assets/payment-gateways.js'));
        $this->assertStringContainsString('test-connection-live', $js);
        // The live-password placeholder is set from the stored state, not hard-coded "required to go live".
        $this->assertStringContainsString("livePassword').placeholder", $js);
        $this->assertStringContainsString("password_configured ? 're-enter to change' : 'required to go live'", $js);

        $css = file_get_contents(public_path('admin-assets/payment-gateways.css'));
        $this->assertStringContainsString('.cred-label', $css);
        $this->assertStringContainsString('white-space: nowrap', $css);
        $this->assertStringContainsString('max-width: calc(100% - 8px)', $css);
    }

    // --------------------------------------------------------------- Brief G item 19 (§L.1): the live test must be
    // labelled on the page with exactly what it checks — read-only live-host reachability + live merchant id,
    // no password check, no charge, no mode change — so an admin knows what a pass does and does not prove.

    public function test_gateway_page_labels_what_the_live_test_checks(): void
    {
        $blade = file_get_contents(resource_path('views/admin-payment-gateways.blade.php'));
        $this->assertStringContainsString('id="liveTestNote"', $blade);
        $this->assertStringContainsString('aria-describedby="liveTestNote"', $blade);
        $this->assertStringContainsString('read-only', $blade);
        $this->assertStringContainsString('transaction-status lookup against the live host', $blade);
        $this->assertStringContainsString('accepts the live merchant', $blade);
        $this->assertStringContainsString('does not check the live password', $blade);
        $this->assertStringContainsString('never charges anything', $blade);
        $this->assertStringContainsString('never changes the mode', $blade);
        $this->assertStringContainsString('button stays', $blade);
    }

    public function test_fee_panel_has_the_per_event_discount_form(): void
    {
        $blade = file_get_contents(resource_path('views/admin-dashboard.blade.php'));
        $this->assertStringContainsString('section-event-fee', $blade);
        $this->assertStringContainsString('eventFeeForm', $blade);
        $this->assertStringContainsString('eventFeePercent', $blade);
        $this->assertStringContainsString('eventFeeAmount', $blade);

        $js = file_get_contents(public_path('admin-assets/admin-dashboard.js'));
        $this->assertStringContainsString('platform-fee', $js);
        $this->assertStringContainsString('loadEventFee', $js);
    }
}
