<?php

namespace Tests\Feature\BriefE;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Events\Models\GateCode;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Marketplace\Services\BrandTheme;
use App\Modules\Orders\Payments\Drivers\PayStationGateway;
use App\Modules\Orders\Payments\PaymentGateway;
use App\Modules\Orders\Payments\PaymentGatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Brief E (2026-12-08): role-separated portals (§5), the combined Admin / Organizer login (§4), the admin's site
 * colours (§3), gate assignment that unblocks publishing (§6), always-visible gate codes (§7), event-scoped ticket
 * categories (§8) and the admin-only home page hero (§9).
 */
class BriefETest extends TestCase
{
    use RefreshDatabase;

    private function login(User $u, ?string $portal)
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/auth/login', array_filter(['email' => $u->email, 'password' => 'password', 'portal' => $portal]));
    }

    private function bearer(string $token, string $method, string $uri, array $body = [], array $headers = [])
    {
        $this->app['auth']->forgetGuards();
        $res = $this->withToken($token)->json($method, $uri, $body, $headers);
        $this->withoutToken();
        $this->app['auth']->forgetGuards();

        return $res;
    }

    // ------------------------------------------------------------------ §5 role separation

    public function test_admin_account_cannot_sign_in_to_the_organizer_portal_and_organizer_cannot_sign_in_to_admin(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $organizer = $this->user(Role::ORGANIZER, $this->organizer('Org A')->id);

        // Wrong side: refused, plain words, no token issued, audited.
        $this->login($admin, 'organizer')->assertForbidden()->assertJsonMissingPath('token')
            ->assertJsonPath('message', 'This is not an organizer account. Switch to the correct tab above and sign in again.');
        $this->login($organizer, 'admin')->assertForbidden()->assertJsonMissingPath('token')
            ->assertJsonPath('message', 'This is not an admin account. Switch to the correct tab above and sign in again.');
        $this->assertSame(0, DB::table('personal_access_tokens')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login', 'result' => 'failure', 'actor_user_id' => $admin->id]);

        // Right side: a token for that portal only, and the start page named in the answer.
        $a = $this->login($admin, 'admin')->assertOk()->assertJsonPath('portal', 'admin')->assertJsonPath('home', '/admin');
        $o = $this->login($organizer, 'organizer')->assertOk()->assertJsonPath('portal', 'organizer')->assertJsonPath('home', '/organizer');
        $this->assertSame(['portal:admin'], json_decode(DB::table('personal_access_tokens')->where('tokenable_id', $admin->id)->value('abilities'), true));

        // The tokens open their own portal only (API and page mount).
        $this->bearer($a->json('token'), 'GET', '/api/admin/stats')->assertOk();
        $this->bearer($a->json('token'), 'GET', '/api/organizer/events')->assertForbidden();
        $this->bearer($o->json('token'), 'GET', '/api/organizer/events')->assertOk();
        $this->bearer($o->json('token'), 'GET', '/api/admin/stats')->assertForbidden();
        $this->bearer($o->json('token'), 'GET', '/admin', [], ['X-Tickabo-Panel' => 'mount', 'Accept' => 'text/html'])->assertForbidden();
        $this->bearer($a->json('token'), 'GET', '/organizer', [], ['X-Tickabo-Panel' => 'mount', 'Accept' => 'text/html'])->assertForbidden();
        $this->assertDatabaseHas('audit_logs', ['action' => 'portal.denied', 'actor_user_id' => $organizer->id]);
    }

    public function test_a_multi_role_account_must_pick_a_portal_and_never_crosses_over(): void
    {
        // The owner's account today: Super Admin + Organizer + Customer.
        $org = $this->organizer('Owner Org');
        $owner = $this->user(Role::ORGANIZER, $org->id);
        UserRoleAssignment::create(['user_id' => $owner->id, 'role_id' => Role::idFor(Role::SUPER_ADMIN), 'scope_type' => null, 'scope_id' => null]);

        $adminToken = $this->login($owner, 'admin')->assertOk()->json('token');
        $orgToken = $this->login($owner, 'organizer')->assertOk()->json('token');
        $customerToken = $this->login($owner, null)->assertOk()->assertJsonPath('portal', 'customer')->json('token');

        // Both portals stay reachable for the owner, each through its own sign-in…
        $this->bearer($adminToken, 'GET', '/api/admin/stats')->assertOk();
        $this->bearer($orgToken, 'GET', '/api/organizer/stats')->assertOk();
        // …but the admin sign-in never becomes an organizer session, nor the other way round, nor a customer one either.
        $this->bearer($adminToken, 'GET', '/api/organizer/stats')->assertForbidden();
        $this->bearer($orgToken, 'GET', '/api/admin/stats')->assertForbidden();
        $this->bearer($customerToken, 'GET', '/api/admin/stats')->assertForbidden();
        $this->bearer($customerToken, 'GET', '/api/organizer/stats')->assertForbidden();
        // /api/auth/me tells the page which portal its sign-in is for.
        $this->bearer($adminToken, 'GET', '/api/auth/me')->assertOk()->assertJsonPath('data.portal', 'admin');
        // An organizer registers its own devices through the shared device endpoints (OD-013): still allowed.
        $this->bearer($orgToken, 'GET', '/api/admin/devices')->assertOk();
    }

    public function test_the_unified_login_page_has_one_form_and_no_admin_address(): void
    {
        // Brief K unified login supersedes the two-side page: one form, role detected server-side.
        $res = $this->get('/login')->assertOk();
        $html = $res->getContent();
        $this->assertStringContainsString('Welcome back', $html);
        $this->assertSame(1, substr_count($html, '<form'));
        $this->assertStringNotContainsString('/admin', $html, 'no admin address on the page');
        $this->assertStringNotContainsString('/admin', (string) file_get_contents(public_path('panel-assets/unified-login.js')), 'nor in its script');
        $this->assertStringNotContainsString('unsafe-inline', (string) $res->headers->get('Content-Security-Policy'));
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html);
        $this->assertEmpty($res->headers->getCookies());
        // The home page header carries the one unified Log in entry.
        $this->assertStringContainsString('href="/login"', $this->get('/')->getContent());
    }

    // ------------------------------------------------------------------ §3 site colours

    public function test_admin_changes_the_site_colours_they_persist_reach_every_page_and_reset(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $organizer = $this->user(Role::ORGANIZER, $this->organizer()->id);

        $css = $this->get('/theme.css')->assertOk()->assertHeader('Content-Type', 'text/css; charset=utf-8')->getContent();
        $this->assertStringContainsString('--tk-accent: #6941C6;', $css);
        $this->assertStringContainsString('--tk-primary: #101828;', $css);

        $this->actingAs($organizer, 'sanctum')->putJson('/api/admin/brand-theme', ['colors' => ['accent' => '#0E7490']])->assertForbidden();
        $this->actingAs($super, 'sanctum')->putJson('/api/admin/brand-theme', ['colors' => ['accent' => 'teal']])->assertUnprocessable()->assertJsonValidationErrors('accent');
        $this->actingAs($super, 'sanctum')->putJson('/api/admin/brand-theme', ['colors' => ['primary' => '#F8FAFC']])->assertUnprocessable()->assertJsonValidationErrors('primary');

        $before = BrandTheme::version();
        $this->actingAs($super, 'sanctum')->putJson('/api/admin/brand-theme', ['colors' => ['accent' => '#0e7490', 'accent_soft' => '#ECFEFF']])->assertOk()
            ->assertJsonPath('data.colors.accent', '#0E7490')->assertJsonPath('data.is_default', false);
        $this->assertDatabaseHas('platform_settings', ['key' => BrandTheme::KEY]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'brand_theme.updated', 'actor_user_id' => $super->id]);
        $this->assertNotSame($before, BrandTheme::version());

        $css = $this->get('/theme.css')->getContent();
        $this->assertStringContainsString('--tk-accent: #0E7490;', $css);
        $this->assertStringContainsString('--tk-accent-soft: #ECFEFF;', $css);
        // Every themed page links the new version: home, the login pages, admin, organizer, customer, scanner.
        $this->app['auth']->forgetGuards();
        // /admin/login redirects to /login (Brief K), so it is not a themed page any more.
        foreach (['/', '/login', '/admin', '/organizer', '/account', '/events', '/organizers'] as $page) {
            $this->assertStringContainsString('/theme.css?v='.BrandTheme::version(), $this->get($page)->getContent(), $page);
        }
        // Brief M2: scanner shell only after staff sign-in (flag cookie).
        $this->assertStringContainsString('/theme.css?v='.BrandTheme::version(), $this->withUnencryptedCookie('tickabo_staff_shell', '1')->get('/scanner')->getContent(), '/scanner');
        foreach ([] as $page) {
        }
        // The stylesheets read the brand colour from the variable (the purple is only the fallback).
        foreach (['panel-assets/console.css', 'marketplace-assets/home.css', 'scanner-assets/app.css', 'css/tickabo-ui.css'] as $file) {
            $this->assertStringContainsString('var(--tk-accent', (string) file_get_contents(public_path($file)), $file);
        }

        $this->actingAs($super, 'sanctum')->deleteJson('/api/admin/brand-theme')->assertOk()->assertJsonPath('data.is_default', true);
        $this->assertStringContainsString('--tk-accent: #6941C6;', $this->get('/theme.css')->getContent());
    }

    // ------------------------------------------------------------------ §6 gate assignment unblocks publish (EV-ZAMRNA)

    public function test_ev_zamrna_style_draft_gets_its_gates_assigned_and_then_publishes(): void
    {
        // Staging-style setup: PayStation sandbox credentials in config only; nothing is sold or paid here.
        config(['tickabo.payments.drivers.paystation' => [
            'class' => PayStationGateway::class, 'merchant_id' => 'test-merchant', 'password' => 'test-password-not-real',
            'base_url' => 'https://sandbox.paystation.com.bd', 'timeout_seconds' => 5,
        ]]);
        $this->app->forgetInstance(PaymentGatewayManager::class);
        $this->app->forgetInstance(PaymentGateway::class);
        Http::preventStrayRequests();

        $org = $this->organizer('Winter Nights');
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $starts = now()->addDays(11)->setTime(18, 0);
        $id = $this->actingAs($owner, 'sanctum')->postJson('/api/organizer/events', [
            'organizer_id' => $org->id, 'title' => 'Dhaka Winter Music Night', 'venue' => 'Bangabandhu International Conference Center, Dhaka',
            'starts_at' => $starts->toIso8601String(), 'ends_at' => $starts->copy()->addHours(4)->toIso8601String(),
        ])->assertCreated()->json('data.id');
        $event = Event::findOrFail($id);
        foreach ([['General', 50000, 100], ['VIP', 150000, 50]] as [$name, $price, $qty]) {
            $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$id}/ticket-types", [
                'name' => $name, 'price_minor' => $price, 'total_quantity' => $qty,
                'sale_starts_at' => now()->toIso8601String(), 'sale_ends_at' => $starts->toIso8601String(),
            ])->assertCreated();
        }
        $this->actingAs($owner, 'sanctum')->putJson("/api/organizer/events/{$id}/payment-gateways", ['gateways' => ['paystation']])->assertOk();
        $gateId = $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$id}/gates", ['name' => 'Main Gate'])->assertCreated()->json('data.id');
        $code = $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$id}/gate-codes", ['gate_id' => $gateId])->assertCreated()->json('data.code');
        $this->requestAndApprove($owner, $event);

        // The live state on 2026-12-08: publish blocked, General and VIP have no gate.
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$id}/publish")->assertUnprocessable()
            ->assertJsonValidationErrors('ticket_type_gates')
            ->assertJsonFragment(['Every ticket category needs at least one gate before publishing. Assign gates to: General, VIP.']);

        // The new step: General → Main Gate and VIP → Main Gate (what "Use Main Gate for all tickets" sends).
        $bindings = TicketType::query()->where('event_id', $id)->orderBy('name')->get()
            ->map(fn (TicketType $t) => ['ticket_type_id' => $t->id, 'gate_ids' => [$gateId]])->all();
        $this->actingAs($owner, 'sanctum')->putJson("/api/organizer/events/{$id}/ticket-type-gates", ['bindings' => $bindings])->assertOk()
            ->assertJsonPath('data.0.ticket_type.name', 'General')->assertJsonPath('data.0.gates.0.name', 'Main Gate')
            ->assertJsonPath('data.1.ticket_type.name', 'VIP')->assertJsonPath('data.1.gates.0.name', 'Main Gate');

        // Publish now succeeds.
        $this->actingAs($owner, 'sanctum')->postJson("/api/organizer/events/{$id}/publish")->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertSame(Event::STATUS_PUBLISHED, $event->fresh()->status);
        $this->assertSame(0, DB::table('orders')->count(), 'no order or payment during this test');

        // §7: the Main Gate code is still readable by the organizer afterwards, any time.
        $this->actingAs($owner, 'sanctum')->getJson("/api/organizer/events/{$id}/gate-codes")->assertOk()->assertJsonPath('data.0.code', $code);
        // The page carries the assignment UI the brief asked for.
        $html = $this->panelPage('/organizer/events/'.$event->public_code, $owner)->assertOk()->getContent();
        foreach (['id="assignForm"', 'id="assignGrid"', 'Which tickets use which gate', 'id="assignAllBtn"'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $js = (string) file_get_contents(public_path('organizer-assets/dashboard.js'));
        $this->assertStringContainsString("api(eventApi('/ticket-type-gates'), { method: 'PUT', body: { bindings } })", $js);
    }

    // ------------------------------------------------------------------ §7 gate codes always visible

    public function test_an_active_code_is_always_listed_and_a_replaced_or_revoked_one_never_is(): void
    {
        [$event, $gate] = $this->publishedEvent();
        $owner = $this->user(Role::ORGANIZER, $event->organizer_id);
        $base = "/api/organizer/events/{$event->id}/gate-codes";
        $first = $this->actingAs($owner, 'sanctum')->postJson($base, ['gate_id' => $gate->id])->assertCreated()->json('data');
        $second = $this->actingAs($owner, 'sanctum')->postJson($base, ['gate_id' => $gate->id])->assertCreated()->json('data');

        $list = collect($this->actingAs($owner, 'sanctum')->getJson($base)->assertOk()->json('data'))->keyBy('id');
        $this->assertSame($second['code'], $list[$second['id']]['code']);
        $this->assertNull($list[$first['id']]['code'], 'a replaced code is never shown again');
        $this->assertNotSame(str_replace('-', '', $second['code']), GateCode::query()->find($second['id'])->getRawOriginal('code_encrypted'), 'stored encrypted');

        $this->actingAs($owner, 'sanctum')->postJson("{$base}/{$second['id']}/revoke", ['reason' => 'Lost phone'])->assertOk()->assertJsonPath('data.code', null);
        // Another organizer never sees them.
        $stranger = $this->user(Role::ORGANIZER, $this->organizer('Other')->id);
        $this->actingAs($stranger, 'sanctum')->getJson($base)->assertForbidden();
    }

    // ------------------------------------------------------------------ §8 categories are event-scoped

    public function test_ticket_categories_and_themes_never_show_another_events_categories(): void
    {
        $org = $this->organizer('Two Events');
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $super = $this->user(Role::SUPER_ADMIN);
        [$a] = $this->publishedEvent($org); // has "General"
        [$b] = $this->publishedEvent($org);
        TicketType::query()->where('event_id', $b->id)->update(['name' => 'Backstage Pass']);
        TicketType::create(['event_id' => $b->id, 'name' => 'Student', 'price_minor' => 10000, 'currency' => 'BDT', 'total_quantity' => 5, 'max_per_order' => 2, 'status' => 'on_sale']);

        $classesA = $this->actingAs($owner, 'sanctum')->getJson("/api/organizer/events/{$a->id}/ticket-theme")->assertOk()->json('data.classes');
        $classesB = $this->actingAs($owner, 'sanctum')->getJson("/api/organizer/events/{$b->id}/ticket-theme")->assertOk()->json('data.classes');
        $this->assertSame(['General'], $classesA);
        $this->assertSame(['Backstage Pass', 'Student'], $classesB);
        foreach (['VIP', 'VVIP', 'Premium', 'Early Bird', 'Backstage Pass', 'Student'] as $foreign) {
            $this->assertNotContains($foreign, $classesA, "{$foreign} leaked into event A");
        }
        // The admin Studio reads the same scoped list.
        $this->actingAs($super, 'sanctum')->getJson("/api/admin/events/{$b->id}/ticket-theme")->assertOk()->assertJsonPath('data.classes', ['Backstage Pass', 'Student']);
        // Gate assignment lists only this event's categories.
        $names = array_column(array_column($this->actingAs($owner, 'sanctum')->getJson("/api/organizer/events/{$a->id}/ticket-type-gates")->assertOk()->json('data'), 'ticket_type'), 'name');
        $this->assertSame(['General'], $names);
    }

    // ------------------------------------------------------------------ §11a DECISION-5 server block (fix patch)

    public function test_organizer_ticket_theme_put_is_refused_server_side_while_admin_put_still_works(): void
    {
        $org = $this->organizer('Theme Org');
        $owner = $this->user(Role::ORGANIZER, $org->id);
        [$event] = $this->publishedEvent($org);
        $super = $this->user(Role::SUPER_ADMIN);

        // The organizer's own PUT is refused even on their own event — hiding the save
        // button in the UI is not the gate; a direct API call must fail too.
        $this->actingAs($owner, 'sanctum')->putJson("/api/organizer/events/{$event->id}/ticket-theme", ['theme' => 'red-black'])
            ->assertForbidden();
        $this->assertNull($event->fresh()->ticket_theme, 'the refused save did not land');
        $this->assertDatabaseHas('audit_logs', ['action' => 'ticket_theme', 'result' => 'denied', 'actor_user_id' => $owner->id]);

        // The admin PUT still works on the same event, same body.
        $this->actingAs($super, 'sanctum')->putJson("/api/admin/events/{$event->id}/ticket-theme", ['theme' => 'red-black'])
            ->assertOk()->assertJsonPath('data.theme.key', 'red-black');
        $this->assertSame('red-black', $event->fresh()->ticket_theme);
    }

    // ------------------------------------------------------------------ §9 hero image

    public function test_the_hero_is_the_admins_image_never_a_published_events_banner(): void
    {
        [$event] = $this->publishedEvent();
        $event->forceFill(['artwork_header_path' => 'event-artwork/'.$event->id.'/header/'.str_repeat('a', 32).'.jpg'])->save();
        $html = $this->get('/')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<img class="main" src="([^"]+)"#', $html, $m));
        $this->assertStringNotContainsString('/artwork/'.$event->public_code, $m[1]);
        $this->assertStringContainsString('default-header.svg', $m[1], 'no admin upload yet: the built-in picture');
    }
}
