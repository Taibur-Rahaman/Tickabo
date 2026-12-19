<?php

namespace Tests\Feature\Payments;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Payment;
use App\Modules\Orders\Models\PaymentGatewaySetting;
use App\Modules\Orders\Payments\Drivers\PayStationGateway;
use App\Modules\Orders\Payments\GatewaySettings;
use App\Modules\Orders\Payments\InvalidPaymentDriver;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use App\Modules\Orders\Payments\UnknownPaymentDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Task 27 (OD-034): the Super Admin payment-gateway panel. The provider is Http::fake() only (stray requests are
 * refused); every credential here is an obviously fake placeholder, never a published sandbox value.
 */
class PaymentGatewayPanelTest extends TestCase
{
    use RefreshDatabase;

    private const ENV_MERCHANT = 'test-env-merchant-01';
    private const ENV_PASSWORD = 'test-env-password-not-real';
    private const DB_MERCHANT = 'test-db-merchant-02';
    private const DB_PASSWORD = 'test-db-password-not-real';
    private const NEW_PASSWORD = 'test-new-password-not-real';
    private const LIVE_MERCHANT = 'test-live-merchant-03';
    private const LIVE_PASSWORD = 'test-live-password-not-real';

    /** merchant ids the fake sandbox accepts on Transaction Status */
    private array $goodMerchants = [];

    private bool $sandboxDown = false;

    /** password => accepted by the fake initiate-payment */
    private array $initiatePasswords = [];

    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://tickabo.test', 'tickabo.payments.drivers.paystation' => null]);
        $this->forget();
        Events::listen(MessageLogged::class, function (MessageLogged $m) {
            $this->logged[] = $m->message.json_encode($m->context);
        });
        Http::preventStrayRequests();
        Http::fake([
            'sandbox.paystation.com.bd/transaction-status' => function (HttpRequest $r) {
                if ($this->sandboxDown) {
                    throw new \Illuminate\Http\Client\ConnectionException('timed out');
                }
                if (! in_array($r->header('merchantId')[0] ?? null, $this->goodMerchants, true)) {
                    return Http::response(['status_code' => '2001', 'status' => 'failed', 'message' => 'Invalid Token.']);
                }

                return Http::response(['status_code' => '2001', 'status' => 'failed', 'message' => 'Transaction not found.']);
            },
            'sandbox.paystation.com.bd/initiate-payment' => function (HttpRequest $r) {
                if (! in_array($r['password'], $this->initiatePasswords, true)) {
                    return Http::response(['status_code' => '1002', 'status' => 'failed', 'message' => 'Invalid credentials.']);
                }

                return Http::response(['status_code' => '200', 'status' => 'success', 'payment_amount' => (string) $r['payment_amount'],
                    'invoice_number' => $r['invoice_number'], 'payment_url' => 'https://sandbox.paystation.com.bd/checkout/'.$r['invoice_number']]);
            },
            'api.paystation.com.bd/*' => fn () => Http::response(['status_code' => '500'], 500),
        ]);
    }

    private function forget(): void
    {
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentGateway::class);
    }

    private function envBlock(array $over = []): void
    {
        config(['tickabo.payments.drivers.paystation' => array_merge([
            'class' => PayStationGateway::class, 'merchant_id' => self::ENV_MERCHANT, 'password' => self::ENV_PASSWORD,
            'base_url' => 'https://sandbox.paystation.com.bd',
            'allowed_hosts' => ['sandbox.paystation.com.bd', 'api.paystation.com.bd'], 'production_host' => 'api.paystation.com.bd',
            'customer_pays_charge' => false, 'timeout_seconds' => 5,
        ], $over)]);
        $this->forget();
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

    /** Sandbox credentials saved through the panel, plus the customer phone the driver needs. */
    private function saveSandbox(User $admin, string $merchant = self::DB_MERCHANT, string $password = self::DB_PASSWORD): void
    {
        $this->putGateway($admin, ['sandbox_merchant_id' => $merchant, 'sandbox_password' => $password,
            'enabled' => true])->assertOk();
    }

    private function everything(): string
    {
        return json_encode(DB::table('audit_logs')->get()).json_encode(DB::table('payments')->get()).implode("\n", $this->logged);
    }

    private function assertNoSecrets(string $haystack, array $secrets): void
    {
        foreach ($secrets as $s) {
            $this->assertStringNotContainsString($s, $haystack);
        }
        $this->assertDoesNotMatchRegularExpression('/eyJpdiI6/', $haystack, 'an encrypted blob leaked');
    }

    public function test_only_super_admin_reaches_any_gateway_route_and_denials_are_audited(): void
    {
        $org = $this->organizer();
        [$event] = $this->publishedEvent($org);
        $others = [
            'organizer' => $this->user(Role::ORGANIZER, $org->id),
            'customer' => $this->user(Role::CUSTOMER),
            'staff' => $this->user(Role::STAFF, $org->id),
            'admin' => $this->user(Role::ADMIN),
            'admin_with_grants' => $this->user(Role::ADMIN, null, ['admin.users.view', 'admin.roles.manage', 'events.update']),
        ];
        foreach ($others as $label => $u) {
            $this->as($u)->getJson('/api/admin/payment-gateways')->assertForbidden();
            $this->as($u)->getJson('/api/admin/payment-gateways/paystation')->assertForbidden();
            $this->putGateway($u, ['enabled' => true, 'sandbox_merchant_id' => 'x', 'sandbox_password' => 'y'])->assertForbidden();
            $this->as($u)->postJson('/api/admin/payment-gateways/paystation/test-connection')->assertForbidden();
            $this->as($u)->putJson("/api/admin/events/{$event->id}/payment-gateways", ['gateways' => []])->assertForbidden();
            $this->assertSame(5, DB::table('audit_logs')->where('action', 'admin.payment_gateways')->where('result', 'denied')
                ->where('actor_user_id', $u->id)->count(), $label);
        }
        $this->assertSame(0, PaymentGatewaySetting::query()->count());
        $this->assertCount(0, Http::recorded(), 'no provider call for a refused test');

        // The page is a shell: no gateway data, strict headers; the API is what refuses.
        $res = $this->get('/admin/payment-gateways')->assertOk();
        $this->assertStringContainsString("script-src 'self'", $res->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('sandbox.paystation.com.bd', $res->getContent());
        $this->assertStringNotContainsString('PayStation', $res->getContent());
        $this->assertFileExists(public_path('admin-assets/payment-gateways.js'));
        $this->assertFileExists(public_path('admin-assets/payment-gateways.css'));
        $this->assertDoesNotMatchRegularExpression('/(localStorage|sessionStorage)\s*\./', file_get_contents(public_path('admin-assets/payment-gateways.js')));

        $this->as($this->admin())->getJson('/api/admin/payment-gateways')->assertOk();
        $this->as($this->admin())->getJson('/api/admin/payment-gateways/stripe')->assertNotFound();
    }

    public function test_list_shows_every_known_gateway_slots_not_configured_and_booleans_only(): void
    {
        $admin = $this->admin();
        $this->saveSandbox($admin);
        $res = $this->as($admin)->getJson('/api/admin/payment-gateways')->assertOk();
        $this->assertSame(['paystation', 'sslcommerz', 'eps', 'bkash', 'nagad', 'bangla_qr'], array_column($res->json('data'), 'key'));

        $ps = $res->json('data.0');
        $this->assertSame(['configured', true, true, 'sandbox', true, 'db', false], [
            $ps['state'], $ps['configured'], $ps['enabled'], $ps['mode'], $ps['password_configured'], $ps['password_source'], $ps['password_needs_reentry'],
        ]);
        foreach (array_slice($res->json('data'), 1) as $slot) {
            $this->assertSame(['not_configured', false, false, false, false], [
                $slot['state'], $slot['configured'], $slot['enabled'], $slot['driver_available'], $slot['test_available'],
            ], $slot['key']);
            $this->assertNotEmpty($slot['note']);
        }

        $detail = $this->as($admin)->getJson('/api/admin/payment-gateways/paystation')->assertOk();
        $detail->assertJsonPath('data.modes.sandbox.password_configured', true)->assertJsonPath('data.modes.sandbox.merchant_id_source', 'db')
            ->assertJsonPath('data.modes.live.password_configured', false)
            ->assertJsonPath('data.sandbox_host', 'sandbox.paystation.com.bd')->assertJsonPath('data.live_host', 'api.paystation.com.bd');
        $this->as($admin)->getJson('/api/admin/payment-gateways/eps')->assertOk()->assertJsonPath('data.state', 'not_configured');

        $this->assertNoSecrets($res->getContent().$detail->getContent(), [self::DB_PASSWORD, self::DB_MERCHANT]);
    }

    /** Brief G item 20(c): the list shows which merchant id the masked password belongs to — last 4 only. */
    public function test_list_shows_last_four_of_the_stored_merchant_id_and_never_the_full_id(): void
    {
        $admin = $this->admin();
        $this->saveSandbox($admin);
        $res = $this->as($admin)->getJson('/api/admin/payment-gateways')->assertOk();
        // 'test-db-merchant-02' ends in 't-02'; the full id must not appear anywhere in the list payload.
        $this->assertSame('…t-02', $res->json('data.0.merchant_id_hint'));
        foreach (array_slice($res->json('data'), 1) as $slot) {
            $this->assertNull($slot['merchant_id_hint'], $slot['key']);
        }
        $this->assertStringNotContainsString(self::DB_MERCHANT, $res->getContent());
        $detail = $this->as($admin)->getJson('/api/admin/payment-gateways/paystation')->assertOk();
        $this->assertSame('…t-02', $detail->json('data.merchant_id_hint'));
        $this->assertStringNotContainsString(self::DB_MERCHANT, $detail->getContent());
    }

    /** Brief G item 20(a)(b): the edit header's last-test line is its own element, the table carries the
     * layout hooks, and the panel script renders the merchant hint and the constrained note column. */
    public function test_gateway_page_splits_the_edit_header_note_and_constrains_the_note_column(): void
    {
        // The edit/list sections render only for a signed-in session (PanelShell shares $signedIn).
        $html = $this->as($this->admin())->get('/admin/payment-gateways')->assertOk()->getContent();
        $this->assertStringContainsString('<p id="editTestNote" class="muted small"></p>', $html);
        $this->assertStringContainsString('<table class="table gw-table">', $html);
        $js = file_get_contents(public_path('admin-assets/payment-gateways.js'));
        $this->assertStringContainsString("g.merchant_id_hint ? base + ' · merchant ' + g.merchant_id_hint : base", $js);
        $this->assertStringContainsString("\$('editTestNote').textContent", $js);
        $this->assertStringContainsString("td.className = 'muted small note'", $js);
        $this->assertStringContainsString("span.className = 'note-text'", $js);
        $css = file_get_contents(public_path('admin-assets/payment-gateways.css'));
        $this->assertStringContainsString('#editNote, #editTestNote { overflow-wrap: anywhere; }', $css);
        $this->assertStringContainsString('.gw-table td.note .note-text { display: inline-block; max-width: 420px; overflow-wrap: anywhere; }', $css);
        $this->assertStringContainsString('.gw-table td.nowrap { white-space: nowrap; }', $css);
    }

    public function test_passwords_are_write_only_encrypted_and_replaced_only_when_sent(): void
    {
        $admin = $this->admin();
        $this->initiatePasswords = [self::DB_PASSWORD];
        $save = $this->putGateway($admin, ['sandbox_merchant_id' => self::DB_MERCHANT, 'sandbox_password' => self::DB_PASSWORD,
            'enabled' => true])->assertOk();
        $row = PaymentGatewaySetting::query()->where('gateway', 'paystation')->firstOrFail();
        $this->assertNotSame(self::DB_PASSWORD, $row->sandbox_password_encrypted);
        $this->assertSame(self::DB_PASSWORD, Crypt::decryptString($row->sandbox_password_encrypted));

        // Omitted password: kept.
        $keep = $this->putGateway($admin, ['charge_percent' => 1.5])->assertOk();
        $this->assertSame(self::DB_PASSWORD, app(GatewaySettings::class)->effectiveConfig('paystation')['password']);

        // Changing the merchant id needs the password re-entered; nothing changes on refusal.
        $this->putGateway($admin, ['sandbox_merchant_id' => 'test-other-merchant'])->assertUnprocessable()
            ->assertJsonPath('reason', 'password_reentry_required');
        $this->assertSame(self::DB_MERCHANT, $row->fresh()->sandbox_merchant_id);

        // Hosts are never accepted from the panel; bad values are refused without echoing secrets.
        $bad = $this->putGateway($admin, ['base_url' => 'https://evil.example', 'sandbox_password' => self::NEW_PASSWORD])->assertUnprocessable();
        $range = $this->putGateway($admin, ['charge_percent' => 101, 'timeout_seconds' => 61, 'mode' => 'production', 'sandbox_password' => self::NEW_PASSWORD])
            ->assertUnprocessable()->assertJsonValidationErrors(['charge_percent', 'timeout_seconds', 'mode']);
        $this->assertSame(self::DB_PASSWORD, app(GatewaySettings::class)->effectiveConfig('paystation')['password']);
        $this->putGateway($admin, ['enabled' => true], 'sslcommerz')->assertUnprocessable()->assertJsonPath('reason', 'driver_not_available');
        $this->putGateway($admin, ['enabled' => true], 'stripe')->assertNotFound();

        // A real order uses the stored password; after a replacement the old one is never sent again.
        [$event, , $type] = $this->publishedEvent();
        $this->offerGateways($event, 'paystation');
        $customer = $this->user(Role::CUSTOMER);
        $this->as($customer)->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]]])->assertCreated();
        $replace = $this->putGateway($admin, ['sandbox_password' => self::NEW_PASSWORD])->assertOk();
        $this->as($customer)->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]]])->assertStatus(503);
        $this->initiatePasswords = [self::NEW_PASSWORD];
        $this->as($customer)->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]]])->assertCreated();
        $sent = collect(Http::recorded())->filter(fn ($p) => str_ends_with($p[0]->url(), '/initiate-payment'))->map(fn ($p) => $p[0]['password'])->values()->all();
        $this->assertSame([self::DB_PASSWORD, self::NEW_PASSWORD, self::NEW_PASSWORD], $sent);

        $audit = DB::table('audit_logs')->where('action', 'payment_gateway.updated')->orderBy('id')->get();
        $this->assertSame(['sandbox_merchant_id', 'sandbox_password'], array_slice(json_decode($audit[0]->metadata, true)['fields'], 0, 2));
        $this->assertSame($admin->id, $audit[0]->actor_user_id);
        $this->assertNoSecrets($this->everything().$save->getContent().$keep->getContent().$bad->getContent().$range->getContent().$replace->getContent(),
            [self::DB_PASSWORD, self::NEW_PASSWORD, self::DB_MERCHANT]);
    }

    public function test_db_values_win_per_field_env_is_the_fallback_and_changes_apply_to_the_next_order(): void
    {
        // Neither: not registered, loud.
        $this->assertFalse(app(PaymentGatewayManager::class)->has('paystation'));
        config(['tickabo.payments.driver' => 'paystation']);
        $this->forget();
        try {
            app(PaymentGateway::class);
            $this->fail('expected UnknownPaymentDriver');
        } catch (UnknownPaymentDriver) {
            $this->addToAssertionCount(1);
        }
        config(['tickabo.payments.driver' => 'simulated']);

        // .env only: exactly as before Task 27.
        $this->envBlock();
        $settings = app(GatewaySettings::class);
        $this->assertSame([self::ENV_MERCHANT, self::ENV_PASSWORD, 5], array_values(array_intersect_key($settings->effectiveConfig('paystation'), array_flip(['merchant_id', 'password', 'timeout_seconds']))));
        $this->assertTrue($settings->isEnabled('paystation'));

        // DB row with only a merchant id and a timeout: those two win, the password still comes from .env.
        PaymentGatewaySetting::create(['gateway' => 'paystation', 'enabled' => true, 'mode' => 'sandbox', 'sandbox_merchant_id' => self::DB_MERCHANT, 'timeout_seconds' => 9]);
        $cfg = $settings->effectiveConfig('paystation');
        $this->assertSame([self::DB_MERCHANT, self::ENV_PASSWORD, 9], [$cfg['merchant_id'], $cfg['password'], $cfg['timeout_seconds']]);
        $this->assertSame('db', $settings->describe('paystation', true)['modes']['sandbox']['merchant_id_source']);
        $this->assertSame('env', $settings->describe('paystation')['password_source']);

        // Next order, same process, no config recache: the row's current values are what the provider receives.
        [$event, , $type] = $this->publishedEvent();
        $this->offerGateways($event, 'paystation');
        $this->initiatePasswords = [self::ENV_PASSWORD, self::DB_PASSWORD];
        $customer = $this->user(Role::CUSTOMER);
        $this->as($customer)->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]]])->assertCreated();
        PaymentGatewaySetting::query()->where('gateway', 'paystation')->update(['sandbox_merchant_id' => 'test-changed-merchant',
            'sandbox_password_encrypted' => Crypt::encryptString(self::DB_PASSWORD)]);
        $this->as($customer)->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]]])->assertCreated();
        $sent = collect(Http::recorded())->filter(fn ($p) => str_ends_with($p[0]->url(), '/initiate-payment'))
            ->map(fn ($p) => [$p[0]['merchantId'], $p[0]['password']])->values()->all();
        $this->assertSame([[self::DB_MERCHANT, self::ENV_PASSWORD], ['test-changed-merchant', self::DB_PASSWORD]], $sent);
        $this->assertSame(['paystation', 'paystation'], Payment::query()->pluck('provider')->all());

        // The .env pair belongs to its own mode: a live row never borrows the sandbox .env password.
        PaymentGatewaySetting::query()->where('gateway', 'paystation')->update(['mode' => 'live', 'sandbox_test_passed_at' => now()]);
        $this->assertNull($settings->effectiveConfig('paystation'), 'no live merchant id: unregistered');
    }

    public function test_an_undecryptable_password_unregisters_the_gateway_without_500_or_fallback(): void
    {
        $this->envBlock(); // .env holds a usable pair for the same mode; it must NOT be used instead
        $admin = $this->admin();
        $this->saveSandbox($admin);
        [$event, , $type] = $this->publishedEvent();
        $this->offerGateways($event, 'paystation');
        PaymentGatewaySetting::query()->where('gateway', 'paystation')->update(['sandbox_password_encrypted' => 'eyJpdiI6IjEyMyJ9-damaged']);

        $this->assertFalse(app(PaymentGatewayManager::class)->has('paystation'));
        $this->as($admin)->getJson('/api/admin/payment-gateways/paystation')->assertOk()
            ->assertJsonPath('data.state', 'needs_reentry')->assertJsonPath('data.password_needs_reentry', true)
            ->assertJsonPath('data.modes.sandbox.password_needs_reentry', true)->assertJsonPath('data.configured', false);
        $this->as($this->user(Role::CUSTOMER))->postJson('/api/orders', ['buyer' => ['phone' => '01712345678'], 'items' => [['ticket_type_id' => $type->id, 'quantity' => 1]]])
            ->assertUnprocessable()->assertJsonPath('reason', 'no_gateway_for_event');
        $this->getJson("/api/events/{$event->public_code}")->assertJsonPath('data.payment_gateways', []);
        $this->assertSame([0, 0], [Order::query()->count(), $type->fresh()->reserved_quantity]);
        $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection')->assertUnprocessable()->assertJsonPath('reason', 'password_needs_reentry');
        $this->assertCount(0, collect(Http::recorded())->filter(fn ($p) => str_ends_with($p[0]->url(), '/initiate-payment')));
        $this->assertNotEmpty(array_filter($this->logged, fn ($l) => str_contains($l, 'cannot be decrypted')));

        // APP_KEY rotation: a blob written under the old key is treated the same way.
        $this->putGateway($admin, ['sandbox_password' => self::DB_PASSWORD])->assertOk();
        $this->assertTrue(app(PaymentGatewayManager::class)->has('paystation'));
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->app->forgetInstance('encrypter');
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('encrypter');
        $this->assertFalse(app(PaymentGatewayManager::class)->has('paystation'));
        $this->assertNoSecrets($this->everything(), [self::DB_PASSWORD, self::ENV_PASSWORD, self::DB_MERCHANT]);
    }

    public function test_connection_test_is_sandbox_only_never_charges_and_records_only_a_pass(): void
    {
        config(['tickabo.rate_limits.gateway_test_per_minute' => 50]); // the limit itself is tested separately
        $admin = $this->admin();
        $this->saveSandbox($admin);

        // Bad merchant: 422 with the provider code only, nothing recorded.
        $bad = $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection')->assertUnprocessable()
            ->assertJsonPath('reason', 'test_failed')->assertJsonPath('data.provider_code', '2001')->assertJsonPath('data.passed', false);
        $this->assertNull(PaymentGatewaySetting::query()->first()->sandbox_test_passed_at);

        // Unreachable sandbox: fails cleanly.
        $this->sandboxDown = true;
        $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection')->assertUnprocessable()->assertJsonPath('data.provider_code', 'unreachable');
        $this->sandboxDown = false;

        // Good merchant: a "not found" answer for a synthetic invoice is a pass (reachability + merchant id only).
        $this->goodMerchants = [self::DB_MERCHANT];
        $good = $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection')->assertOk()
            ->assertJsonPath('data.passed', true)->assertJsonPath('data.password_checked', false)->assertJsonPath('data.checked', 'reachability_and_merchant_id');
        $row = PaymentGatewaySetting::query()->first();
        $this->assertNotNull($row->sandbox_test_passed_at);
        $this->assertSame(self::DB_MERCHANT, $row->sandbox_tested_merchant_id);

        // Even in live mode the test uses the sandbox host and the sandbox merchant.
        $this->putGateway($admin, ['mode' => 'live', 'live_merchant_id' => self::LIVE_MERCHANT, 'live_password' => self::LIVE_PASSWORD])->assertOk();
        $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection')->assertOk();

        $requests = collect(Http::recorded())->map(fn ($p) => $p[0]); // the unreachable attempt never got an answer
        $this->assertCount(3, $requests);
        foreach ($requests as $r) {
            $this->assertSame('https://sandbox.paystation.com.bd/transaction-status', $r->url(), 'only the sandbox status call, never initiate-payment or the live host');
            $this->assertMatchesRegularExpression('/^TKBTEST-[0-9A-F]{12}$/', $r['invoice_number']);
            $this->assertArrayNotHasKey('password', $r->data());
            $this->assertSame([self::DB_MERCHANT], $r->header('merchantId'));
        }
        $this->assertSame(0, Order::query()->count() + Payment::query()->count());

        // No verified non-charging call: no test, and therefore never live.
        $this->as($admin)->postJson('/api/admin/payment-gateways/sslcommerz/test-connection')->assertUnprocessable()->assertJsonPath('reason', 'test_not_available');
        $this->as($admin)->postJson('/api/admin/payment-gateways/bangla_qr/test-connection')->assertUnprocessable()->assertJsonPath('reason', 'test_not_available');
        $this->assertCount(3, Http::recorded());

        $tested = DB::table('audit_logs')->where('action', 'payment_gateway.tested')->orderBy('id')->get()->map(fn ($a) => json_decode($a->metadata, true));
        $this->assertSame(['failed', 'failed', 'passed', 'passed', 'not_available', 'not_available'], $tested->pluck('result')->all());
        $this->assertSame('2001', $tested[0]['provider_code']);
        $this->assertNoSecrets($this->everything().$bad->getContent().$good->getContent(), [self::DB_PASSWORD, self::LIVE_PASSWORD, self::DB_MERCHANT, self::LIVE_MERCHANT]);
    }

    public function test_test_connection_is_rate_limited(): void
    {
        config(['tickabo.rate_limits.gateway_test_per_minute' => 2, 'cache.default' => 'array']);
        $admin = $this->admin();
        $this->saveSandbox($admin);
        $this->goodMerchants = [self::DB_MERCHANT];
        $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection')->assertOk();
        $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection')->assertOk();
        $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection')->assertStatus(429);
        $this->assertCount(2, Http::recorded());
    }

    public function test_live_needs_a_passing_sandbox_test_live_credentials_and_password_reentry(): void
    {
        $admin = $this->admin();
        $this->saveSandbox($admin);

        $this->putGateway($admin, ['mode' => 'live'])->assertUnprocessable()->assertJsonPath('reason', 'password_reentry_required');
        $this->putGateway($admin, ['mode' => 'live', 'live_merchant_id' => self::LIVE_MERCHANT, 'live_password' => self::LIVE_PASSWORD])
            ->assertUnprocessable()->assertJsonPath('reason', 'live_requires_sandbox_test');
        $this->assertSame('sandbox', PaymentGatewaySetting::query()->first()->mode);

        $this->goodMerchants = [self::DB_MERCHANT];
        $this->as($admin)->postJson('/api/admin/payment-gateways/paystation/test-connection')->assertOk();
        $this->putGateway($admin, ['mode' => 'live', 'live_password' => self::LIVE_PASSWORD])->assertUnprocessable()->assertJsonPath('reason', 'live_credentials_missing');
        $this->putGateway($admin, ['mode' => 'live', 'live_merchant_id' => self::LIVE_MERCHANT, 'live_password' => self::LIVE_PASSWORD])->assertOk()
            ->assertJsonPath('data.mode', 'live')->assertJsonPath('data.enabled', true)->assertJsonPath('data.modes.live.password_configured', true);
        $cfg = app(GatewaySettings::class)->effectiveConfig('paystation');
        $this->assertSame(['https://api.paystation.com.bd', self::LIVE_MERCHANT, self::LIVE_PASSWORD], [$cfg['base_url'], $cfg['merchant_id'], $cfg['password']]);
        $this->assertSame('paystation', app(PaymentGatewayManager::class)->driver('paystation')->name());

        // Re-enabling a live gateway is going live again: password re-entry required.
        $this->putGateway($admin, ['enabled' => false])->assertOk();
        $this->putGateway($admin, ['enabled' => true])->assertUnprocessable()->assertJsonPath('reason', 'password_reentry_required');
        $this->putGateway($admin, ['enabled' => true, 'live_password' => self::LIVE_PASSWORD])->assertOk();
        // Back to sandbox never needs a test or a password.
        $this->putGateway($admin, ['mode' => 'sandbox'])->assertOk()->assertJsonPath('data.mode', 'sandbox');
        $this->assertNoSecrets($this->everything(), [self::LIVE_PASSWORD, self::DB_PASSWORD, self::LIVE_MERCHANT]);
    }

    public function test_the_manager_refuses_a_production_host_without_a_recorded_sandbox_pass(): void
    {
        // .env alone pointing at the live host (what flipping PAYSTATION_BASE_URL + PAYMENT_DRIVER would do).
        $this->envBlock(['base_url' => 'https://api.paystation.com.bd']);
        try {
            app(PaymentGatewayManager::class)->driver('paystation');
            $this->fail('expected InvalidPaymentDriver');
        } catch (InvalidPaymentDriver $e) {
            $this->assertStringContainsString('sandbox test', $e->getMessage());
            $this->assertStringNotContainsString(self::ENV_PASSWORD, $e->getMessage());
        }
        config(['tickabo.payments.driver' => 'paystation']);
        $this->forget();
        $this->expectExceptionThrown(fn () => app(PaymentGateway::class), InvalidPaymentDriver::class);

        // The guard never blocks sandbox.
        $this->envBlock();
        $this->assertSame('paystation', app(PaymentGatewayManager::class)->driver('paystation')->name());

        // With a recorded pass the live host boots.
        $this->envBlock(['base_url' => 'https://api.paystation.com.bd']);
        PaymentGatewaySetting::create(['gateway' => 'paystation', 'enabled' => true, 'mode' => 'live', 'sandbox_test_passed_at' => now()]);
        $this->assertSame('paystation', app(PaymentGatewayManager::class)->driver('paystation')->name());
    }

    private function expectExceptionThrown(callable $fn, string $class): void
    {
        try {
            $fn();
            $this->fail("expected {$class}");
        } catch (\Throwable $e) {
            $this->assertInstanceOf($class, $e);
        }
    }

    /** P1 (panels audit finding 3): the sign-in block links to the reset page; a plain anchor, directly under the form. */
    public function test_the_sign_in_form_links_to_the_password_reset_page(): void
    {
        $html = $this->get('/admin/payment-gateways')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<section id="view-login" hidden>(.*?)</section>#s', $html, $signIn), 'the shell has one sign-in block');
        $this->assertMatchesRegularExpression(
            '#<form id="loginForm".*?</form>\s*<p[^>]*>\s*<a href="/reset-password">Forgot your password\?</a>\s*</p>\s*$#s',
            $signIn[1],
            'the link sits directly under the sign-in form'
        );
        $this->assertSame(1, preg_match_all('#<a\b[^>]*href="/reset-password"#', $html), 'exactly one reset link, nowhere else on the page');
    }
}
