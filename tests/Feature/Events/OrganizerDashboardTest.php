<?php

namespace Tests\Feature\Events;

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\Gate;
use App\Modules\Identity\Models\Device;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Phase 3.3: the organizer dashboard (GET /organizer) and the event manage view (GET /organizer/events/{code}).
 *
 * The pages are shells: every number and name on them comes from the existing /api/organizer/* endpoints, so the
 * tests below drive those endpoints the way public/organizer-assets/dashboard.js does, and check that the page
 * and its script really carry each section. Organizer A must never see or reach organizer B's events.
 */
class OrganizerDashboardTest extends TestCase
{
    use RefreshDatabase;

    /** Organizer pricing terms must never reach a public page (owner rule, 2026-11-26). Same list as HomePageTest. */
    private const FORBIDDEN_PATTERNS = [
        '/commission/iu',
        '/\bfees?\b/iu',
        '/কমিশন/u',
        '/(?<![\x{0980}-\x{09FF}])ফি(?![\x{0980}-\x{09FF}])/u',
        '/সার্ভিস চার্জ|প্ল্যাটফর্ম চার্জ/u',
    ];

    /** Not applied to stylesheets, where percentages are layout values. */
    private const FORBIDDEN_PERCENT = '/(?:10|১০)\s?%/u';

    private const ASSETS = ['organizer-assets/dashboard.js', 'organizer-assets/dashboard.css'];

    private User $hostA;

    private User $hostB;

    private Event $eventA;

    private Event $eventB;

    private Gate $gateA;

    private TicketType $typeA;

    private TicketType $typeB;

    private string $orgA;

    private string $orgB;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->eventA, $this->gateA, $this->typeA] = $this->publishedEvent($a = $this->organizer('Host A'));
        [$this->eventB, , $this->typeB] = $this->publishedEvent($b = $this->organizer('Host B'));
        $this->eventA->forceFill(['title' => 'Alpha Night'])->save();
        $this->eventB->forceFill(['title' => 'Bravo Fest'])->save();
        [$this->orgA, $this->orgB] = [$a->id, $b->id];
        $this->hostA = $this->user(Role::ORGANIZER, $a->id);
        $this->hostB = $this->user(Role::ORGANIZER, $b->id);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function guest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this;
    }

    private function eventPage(Event $e): string
    {
        return '/organizer/events/'.$e->public_code;
    }

    private function metaOf(string $html, string $name): ?string
    {
        return preg_match('#<meta name="'.preg_quote($name, '#').'" content="([^"]*)">#', $html, $m) ? $m[1] : null;
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new DOMXPath($doc);
    }

    private function asset(string $file): string
    {
        return file_get_contents(public_path($file));
    }

    private function denials(User $u, string $action): int
    {
        return AuditLog::query()->where('action', 'organizer.access_denied')->where('result', 'denied')
            ->where('actor_user_id', $u->id)->get()->filter(fn ($row) => ($row->metadata['action'] ?? null) === $action)->count();
    }

    private function assertNoPricingTerms(string $text, string $where, bool $isStylesheet = false): void
    {
        $patterns = $isStylesheet ? self::FORBIDDEN_PATTERNS : [...self::FORBIDDEN_PATTERNS, self::FORBIDDEN_PERCENT];
        foreach ($patterns as $pattern) {
            $this->assertDoesNotMatchRegularExpression($pattern, $text, "Pricing term {$pattern} found in {$where}");
        }
    }

    // ------------------------------------------------------------------ the shell

    public function test_signed_out_visitor_gets_a_sign_in_shell_with_no_data_no_cookie_and_strict_headers(): void
    {
        foreach (['/organizer', $this->eventPage($this->eventA), '/organizer/events/EV-ZZZZZZ'] as $url) {
            $res = $this->guest()->get($url)->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');
            $csp = $res->headers->get('Content-Security-Policy');
            $this->assertStringContainsString("script-src 'self'", $csp);
            $this->assertStringContainsString("connect-src 'self'", $csp);
            $this->assertStringNotContainsString('unsafe-eval', $csp);
            $res->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'no-referrer');
            $this->assertEmpty($res->headers->getCookies(), 'the organizer pages set no cookies (bearer token only)');

            $html = $res->getContent();
            $this->assertStringContainsString('id="loginForm"', $html);
            $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, 'no inline scripts (CSP)');
            $this->assertNull($this->metaOf($html, 'tickabo-signed-in'));
            $this->assertNull($this->metaOf($html, 'tickabo-event-id'), 'a signed-out visitor never learns whether the event exists');
            foreach (['Alpha Night', 'Bravo Fest', $this->eventA->id, $this->eventB->id, $this->orgA, 'Host A'] as $needle) {
                $this->assertStringNotContainsString($needle, $html);
            }
        }
        // A code that is not an EV code is not a page at all.
        $this->guest()->get('/organizer/events/not-a-code')->assertNotFound();
        $this->guest()->get('/organizer/events/'.$this->eventA->id)->assertNotFound();
        // The history page next door is untouched.
        $this->guest()->get('/organizer/history')->assertOk()->assertSee('Organizer history');
    }

    public function test_dashboard_carries_the_shared_organizer_nav_slot_and_wires_it_after_sign_in(): void
    {
        // Phase 4 (shared nav): the organizer dashboard and its event page are on the same shared nav as
        // the organizer history page. A visitor gets the sign-in shell with an empty, hidden nav slot.
        $html = $this->guest()->get('/organizer')->assertOk()->getContent();
        $this->assertStringContainsString('id="panelNav"', $html);
        $this->assertStringContainsString('data-nav-source="server"', $html);
        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/panel-assets/nav\.css\?v=[0-9a-f]{16}">#', $html);
        $this->assertMatchesRegularExpression('#<script src="/panel-assets/nav\.js\?v=[0-9a-f]{16}" defer></script>#', $html);
        $this->assertStringNotContainsString('data-panel-nav', $html, 'no nav renders for a visitor');

        // A signed-in organizer gets the organizer nav on both the dashboard and the event page — and
        // no link into the admin panel anywhere.
        foreach (['/organizer', $this->eventPage($this->eventA)] as $url) {
            $signedIn = $this->as($this->hostA)->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('data-panel-nav="organizer"', $signedIn, $url);
            $this->assertStringContainsString('<a class="panel-nav__link" href="/organizer"', $signedIn, $url);
            $this->assertStringContainsString('<a class="panel-nav__link" href="/"', $signedIn, $url);
            $this->assertStringContainsString('<a class="panel-nav__link" href="/organizer/history"', $signedIn, $url);
            $this->assertStringContainsString('<a class="panel-nav__link" href="/refund-requests"', $signedIn, $url);
            $this->assertStringNotContainsString('href="/admin', $signedIn, "{$url}: no link into the admin panel");
            $this->assertStringNotContainsString('href="/account', $signedIn, "{$url}: no link into the customer area");
        }

        // The script shows the nav once the sign-in survives render() and hides it again on sign-out.
        $js = $this->asset('organizer-assets/dashboard.js');
        $this->assertStringContainsString('window.TickaboPanelNav.show(S.token, logout)', $js);
        $this->assertStringContainsString('window.TickaboPanelNav.hide()', $js);
    }

    public function test_page_assets_exist_and_keep_the_token_out_of_web_storage_and_urls(): void
    {
        $html = $this->guest()->get('/organizer')->getContent();
        $this->assertMatchesRegularExpression('#<link rel="stylesheet" href="/organizer-assets/dashboard\.css\?v=[0-9a-f]{16}">#', $html);
        $this->assertMatchesRegularExpression('#<script src="/organizer-assets/dashboard\.js\?v=[0-9a-f]{16}" defer></script>#', $html);
        foreach (self::ASSETS as $file) {
            $this->assertFileExists(public_path($file));
        }
        $js = $this->asset('organizer-assets/dashboard.js');
        $this->assertDoesNotMatchRegularExpression('/localStorage|sessionStorage|indexedDB|document\.cookie/', $js);
        $this->assertDoesNotMatchRegularExpression('#https?://#', $js, 'no external URLs in the script');
        $this->assertDoesNotMatchRegularExpression('#https?://#', $this->asset('organizer-assets/dashboard.css'), 'no external fonts or images');
        $this->assertStringContainsString("credentials: 'omit'", $js);
    }

    // ------------------------------------------------------------------ dashboard

    public function test_dashboard_opens_for_an_organizer_and_lists_only_their_own_events(): void
    {
        $html = $this->as($this->hostA)->get('/organizer')->assertOk()->getContent();
        $this->assertSame('1', $this->metaOf($html, 'tickabo-signed-in'));
        $this->assertStringContainsString('id="eventList"', $html);
        // Still a shell: the list itself comes from the API below.
        $this->assertStringNotContainsString('Alpha Night', $html);
        // Phase 4 (D-O10): the Staff Connection Requests inbox lives on this page, read-only — no data in it
        // either; dashboard.js reads it from the inbox endpoint below.
        foreach (['inboxCard', 'inboxFind', 'inboxCode', 'inboxRefresh', 'inboxBody', 'inboxInfo'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, "inbox element {$id}");
        }
        $this->assertStringContainsString("api('/organizer/connect-requests'", $this->asset('organizer-assets/dashboard.js'));

        // What dashboard.js reads to draw the list: title, EV code, date range, venue, status.
        $this->assertStringContainsString("api('/organizer/events')", $this->asset('organizer-assets/dashboard.js'));
        $list = $this->as($this->hostA)->getJson('/api/organizer/events')->assertOk()->json('data');
        $this->assertSame([$this->eventA->public_code], array_column($list, 'public_code'));
        $this->assertSame('Alpha Night', $list[0]['title']);
        $this->assertSame('ICCB', $list[0]['venue']);
        $this->assertSame('published', $list[0]['status']);
        $this->assertNotNull($list[0]['starts_at']);
        $this->assertNotNull($list[0]['ends_at']);
        $json = json_encode($list);
        foreach (['Bravo Fest', $this->eventB->public_code, $this->eventB->id, $this->orgB] as $needle) {
            $this->assertStringNotContainsString($needle, $json);
        }

        // And B sees B, never A.
        $b = json_encode($this->as($this->hostB)->getJson('/api/organizer/events')->assertOk()->json('data'));
        $this->assertStringContainsString('Bravo Fest', $b);
        $this->assertStringNotContainsString('Alpha Night', $b);
        $this->assertSame(0, AuditLog::query()->where('action', 'organizer.access_denied')->count());
    }

    public function test_customer_staff_and_admins_get_403_and_an_audit_row_on_both_pages(): void
    {
        $accounts = [
            'customer' => $this->user(Role::CUSTOMER),
            'staff' => $this->user(Role::STAFF),
            'admin' => $this->user(Role::ADMIN),
            'super admin' => $this->user(Role::SUPER_ADMIN),
        ];
        // Staff who really work this event's gate are still not let in (OD-037).
        $this->assign($accounts['staff'], $this->eventA, $this->gateA, $this->device(Device::STATUS_APPROVED, $this->orgA)['device']);

        foreach ($accounts as $who => $user) {
            $res = $this->as($user)->get('/organizer')->assertForbidden();
            $this->assertStringNotContainsString('loginForm', $res->getContent(), "{$who}: a refused account gets no page");
            $this->assertSame(1, $this->denials($user, 'dashboard.view'), "{$who}: dashboard denial is audited");

            $this->as($user)->get($this->eventPage($this->eventA))->assertForbidden();
            $this->assertSame(1, $this->denials($user, 'dashboard.event'), "{$who}: event page denial is audited");
        }

        // A suspended organizer is refused too.
        $suspended = $this->user(Role::ORGANIZER, $this->orgA);
        $suspended->forceFill(['status' => 'suspended'])->save();
        $this->as($suspended)->get('/organizer')->assertForbidden();
    }

    public function test_create_event_form_creates_a_draft_for_the_signed_in_organizer(): void
    {
        $html = $this->as($this->hostA)->get('/organizer')->assertOk()->getContent();
        foreach (['createForm', 'createTitle', 'createVenue', 'createStarts', 'createEnds', 'createOrg'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html);
        }
        $this->assertStringContainsString("api('/organizer/events', { method: 'POST'", $this->asset('organizer-assets/dashboard.js'));

        // The form takes its organizer from the caller's own memberships (GET /api/auth/me).
        $memberships = $this->as($this->hostA)->getJson('/api/auth/me')->assertOk()->json('data.organizer_memberships');
        $this->assertSame([$this->orgA], array_column($memberships, 'id'));

        // Sent the way the page sends it: UTC ISO strings from <input type="datetime-local">.
        $payload = [
            'organizer_id' => $memberships[0]['id'],
            'title' => 'Charlie Gala',
            'venue' => 'Radisson, Dhaka',
            'starts_at' => now()->addDays(30)->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'ends_at' => now()->addDays(30)->addHours(4)->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ];
        $created = $this->as($this->hostA)->postJson('/api/organizer/events', $payload)->assertCreated()->json('data');
        $this->assertSame('draft', $created['status']);
        $this->assertMatchesRegularExpression('/^EV-[A-HJKMNP-Z2-9]{6}$/', $created['public_code']);
        $this->assertSame(Event::STATUS_DRAFT, Event::findOrFail($created['id'])->status);

        // It shows on the creator's dashboard list, opens as an event page, and stays invisible to the public and to B.
        $this->assertContains($created['public_code'], array_column($this->as($this->hostA)->getJson('/api/organizer/events')->json('data'), 'public_code'));
        $page = $this->as($this->hostA)->get('/organizer/events/'.$created['public_code'])->assertOk()->getContent();
        $this->assertSame($created['id'], $this->metaOf($page, 'tickabo-event-id'));
        $this->guest()->getJson('/api/events/'.$created['public_code'])->assertNotFound();
        $this->assertNotContains($created['public_code'], array_column($this->as($this->hostB)->getJson('/api/organizer/events')->json('data'), 'public_code'));

        // Nobody creates an event for someone else's organizer.
        $this->as($this->hostA)->postJson('/api/organizer/events', ['organizer_id' => $this->orgB] + $payload)->assertForbidden();
    }

    // ------------------------------------------------------------------ event manage view

    public function test_event_page_gives_the_owner_the_event_id_refuses_other_organizers_and_404s_unknown_codes(): void
    {
        $html = $this->as($this->hostA)->get($this->eventPage($this->eventA))->assertOk()->getContent();
        $this->assertSame('1', $this->metaOf($html, 'tickabo-signed-in'));
        $this->assertSame($this->eventA->id, $this->metaOf($html, 'tickabo-event-id'));
        $this->assertSame($this->eventA->public_code, $this->metaOf($html, 'tickabo-event-code'));
        $this->assertStringNotContainsString('Alpha Night', $html, 'still a shell: the event itself comes from the API');

        // Another organizer's event: 403 + audit, and nothing about it in the reply.
        $res = $this->as($this->hostA)->get($this->eventPage($this->eventB))->assertForbidden();
        $this->assertStringNotContainsString($this->eventB->id, $res->getContent());
        $row = AuditLog::query()->where('action', 'organizer.access_denied')->where('actor_user_id', $this->hostA->id)->sole();
        $this->assertSame('denied', $row->result);
        $this->assertSame('event', $row->resource_type);
        $this->assertSame($this->eventB->id, $row->resource_id);
        $this->assertSame('dashboard.event', $row->metadata['action']);

        // Unknown (well-formed) code for a signed-in organizer: 404.
        $this->as($this->hostA)->get('/organizer/events/EV-ZZZZZZ')->assertNotFound();
    }

    public function test_event_page_carries_all_eight_sections_and_the_script_calls_each_existing_endpoint(): void
    {
        $html = $this->as($this->hostA)->get($this->eventPage($this->eventA))->assertOk()->getContent();
        $x = $this->xpath($html);
        // Brief E §10–§11: plain names; the main steps in the tab row, the extras under Advanced settings.
        $sections = ['types' => 'Tickets', 'gates' => 'Gates', 'codes' => 'Gate codes', 'staff' => 'Staff',
            'orders' => 'Orders', 'scans' => 'Scans', 'theme' => 'Ticket design', 'gateways' => 'Payment', 'artwork' => 'Pictures'];
        foreach ($sections as $key => $label) {
            $tab = $x->query('//section[@id="view-event"]//button[@data-tab="'.$key.'"]');
            $this->assertSame(1, $tab->length, "tab {$key}");
            $this->assertSame($label, trim($tab->item(0)->textContent));
            $this->assertSame(1, $x->query('//*[@id="panel-'.$key.'"]')->length, "panel {$key}");
        }

        $js = $this->asset('organizer-assets/dashboard.js');
        foreach ([
            "'/inventory'", "'/ticket-types'", "'/ticket-types/' + type.id", "'/deactivate'",       // ticket types + inventory
            "'/gates'", "'/gates/' + g.id",                                                          // gates
            "'/gate-codes'", "'/gate-codes/' + c.id + '/revoke'",                                    // Gate Codes
            "'/staff?per_page=", "'/staff'", "'/staff/' + a.id + '/revoke'",                         // staff
            "'/organizer/orders?event='", "'/tickets?per_page=",                                     // orders + tickets
            "'/scans?per_page=", "'/validation-stats'",                                              // scans + stats
            "'/organizer/ticket-themes'", "'/ticket-theme'", "'/ticket-theme/banner'", "'/ticket-theme/preview'", // theme
            "'/payment-gateways'",                                                                   // per-event gateways
            "'/approval-request'", "'/publish'", "'/unpublish'",                                     // MISMATCH-047: publish wiring
        ] as $call) {
            $this->assertStringContainsString($call, $js, "dashboard.js calls {$call}");
        }
        // Every one of those is an existing route: this patch adds pages, not API endpoints.
        $api = collect(Route::getRoutes())->map(fn ($r) => $r->uri())->filter(fn ($u) => str_starts_with($u, 'api/'));
        $this->assertFalse($api->contains(fn ($u) => str_contains($u, 'dashboard')), 'no dashboard API route was added');
    }

    public function test_ticket_types_section_create_list_update_deactivate_and_inventory(): void
    {
        $base = "/api/organizer/events/{$this->eventA->id}";
        $created = $this->as($this->hostA)->postJson("{$base}/ticket-types", [
            'name' => 'VIP', 'price_minor' => 150000, 'total_quantity' => 40, 'max_per_order' => 4,
            'sale_starts_at' => now()->utc()->format('Y-m-d\TH:i:s.v\Z'),
            'sale_ends_at' => now()->addDays(9)->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ])->assertCreated()->json('data');
        $this->assertSame(150000, $created['price_minor']);

        $inventory = $this->as($this->hostA)->getJson("{$base}/inventory")->assertOk();
        $this->assertSame(['General', 'VIP'], array_column($inventory->json('data'), 'name'));
        $this->assertSame(140, $inventory->json('totals.total'));
        $this->assertSame(140, $inventory->json('totals.available'));

        $this->as($this->hostA)->patchJson("{$base}/ticket-types/{$created['id']}", ['total_quantity' => 60])->assertOk()->assertJsonPath('data.total_quantity', 60);
        $this->as($this->hostA)->postJson("{$base}/ticket-types/{$created['id']}/deactivate")->assertOk()->assertJsonPath('data.status', 'inactive');

        // B cannot add a type to A's event (existing rule: out of scope answers 404 here).
        $this->as($this->hostB)->postJson("{$base}/ticket-types", ['name' => 'X', 'price_minor' => 100, 'total_quantity' => 1])->assertNotFound();
        $this->as($this->hostB)->getJson("{$base}/inventory")->assertForbidden();
    }

    public function test_gates_section_create_list_rename_deactivate(): void
    {
        $base = "/api/organizer/events/{$this->eventA->id}/gates";
        $gate = $this->as($this->hostA)->postJson($base, ['name' => 'North entrance'])->assertCreated()->json('data');
        $this->assertSame('active', $gate['status']);
        $this->assertContains('North entrance', array_column($this->as($this->hostA)->getJson($base)->assertOk()->json('data'), 'name'));
        $this->as($this->hostA)->patchJson("{$base}/{$gate['id']}", ['name' => 'North gate'])->assertOk()->assertJsonPath('data.name', 'North gate');
        $this->as($this->hostA)->postJson("{$base}/{$gate['id']}/deactivate")->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->as($this->hostB)->postJson($base, ['name' => 'Sneaky'])->assertForbidden();
    }

    public function test_gate_codes_section_issue_shows_the_code_once_and_revoke_needs_a_reason(): void
    {
        $base = "/api/organizer/events/{$this->eventA->id}/gate-codes";
        $issued = $this->as($this->hostA)->postJson($base, ['gate_id' => $this->gateA->id])->assertCreated()->json('data');
        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{5}-[0-9A-HJKMNP-TV-Z]{5}$/', $issued['code']);
        $this->assertSame('active', $issued['status']);
        $this->assertStringEndsWith('/scanner', $issued['scanner_url']);

        $list = $this->as($this->hostA)->getJson($base)->assertOk()->json('data');
        $this->assertSame([$issued['id']], array_column($list, 'id'));
        // Brief E §7: the active code is always visible to its organizer (copy button in the panel).
        $this->assertSame($issued['code'], $list[0]['code'], 'the code is listed again, for the organizer');
        $this->assertArrayNotHasKey('code_hash', $list[0]);
        $this->assertArrayNotHasKey('code_encrypted', $list[0]);

        $this->as($this->hostA)->postJson("{$base}/{$issued['id']}/revoke", [])->assertStatus(422);
        $this->as($this->hostA)->postJson("{$base}/{$issued['id']}/revoke", ['reason' => 'Shift over'])->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->as($this->hostB)->postJson($base, ['gate_id' => $this->gateA->id])->assertForbidden();
    }

    public function test_staff_section_add_list_and_revoke_and_staff_get_nothing_new(): void
    {
        $base = "/api/organizer/events/{$this->eventA->id}/staff";
        $staff = $this->user(Role::STAFF);
        $device = $this->device(Device::STATUS_APPROVED, $this->orgA)['device'];

        // The device picker reads the organizer's own approved devices through the existing device list.
        $devices = $this->as($this->hostA)->getJson('/api/admin/devices?status=approved&per_page=100')->assertOk()->json('data');
        $this->assertSame([$device->id], array_column($devices, 'id'));

        $added = $this->as($this->hostA)->postJson($base, ['user_id' => $staff->id, 'gate_id' => $this->gateA->id, 'device_id' => $device->id])
            ->assertCreated()->json('data');
        $this->assertSame('active', $added['status']);
        $this->assertSame($staff->id, $added['user']['id']);

        $list = $this->as($this->hostA)->getJson("{$base}?per_page=50&page=1")->assertOk();
        $this->assertSame([$added['id']], array_column($list->json('data'), 'id'));
        $this->assertSame(1, $list->json('meta.total'));

        // Being assigned does not open the panel or any organizer endpoint to the staff member (OD-037).
        $this->as($staff)->get('/organizer')->assertForbidden();
        $this->as($staff)->get($this->eventPage($this->eventA))->assertForbidden();
        $this->as($staff)->getJson($base)->assertForbidden();
        $this->as($staff)->getJson("/api/organizer/events/{$this->eventA->id}/gates")->assertForbidden();

        $this->as($this->hostA)->postJson("{$base}/{$added['id']}/revoke", ['reason' => 'Left early'])->assertOk()->assertJsonPath('data.status', 'revoked');
        $this->as($this->hostB)->postJson($base, ['user_id' => $staff->id, 'gate_id' => $this->gateA->id, 'device_id' => $device->id])->assertForbidden();
    }

    public function test_orders_and_tickets_section_shows_own_events_only(): void
    {
        [$ticketA] = $this->paidTicket($this->typeA);
        [$ticketB] = $this->paidTicket($this->typeB);
        $orderA = Order::findOrFail($ticketA->order_id)->public_code;
        $orderB = Order::findOrFail($ticketB->order_id)->public_code;

        // The page always asks for one event (?event=<id>).
        $orders = $this->as($this->hostA)->getJson("/api/organizer/orders?event={$this->eventA->id}&per_page=25&page=1")->assertOk();
        $this->assertSame([$orderA], array_column($orders->json('data'), 'code'));
        $this->assertSame(1, $orders->json('meta.total'));
        $this->assertStringNotContainsString($orderB, json_encode($orders->json()));
        $this->assertSame([], $this->as($this->hostA)->getJson("/api/organizer/orders?event={$this->eventA->id}&status=refunded")->assertOk()->json('data'));

        $tickets = $this->as($this->hostA)->getJson("/api/organizer/events/{$this->eventA->id}/tickets?per_page=50&page=1")->assertOk();
        $this->assertSame([$ticketA->public_code], array_column($tickets->json('data'), 'code'));
        $this->assertStringNotContainsString($ticketB->public_code, json_encode($tickets->json()));

        // Asking for B's event is refused and audited; the unfiltered list is A's alone as well.
        $this->as($this->hostA)->getJson("/api/organizer/orders?event={$this->eventB->id}")->assertForbidden();
        $this->as($this->hostA)->getJson("/api/organizer/events/{$this->eventB->id}/tickets")->assertForbidden();
        $this->assertSame(2, AuditLog::query()->where('action', 'organizer.access_denied')->where('actor_user_id', $this->hostA->id)->count());
        $this->assertSame([$orderA], array_column($this->as($this->hostA)->getJson('/api/organizer/orders')->assertOk()->json('data'), 'code'));
    }

    public function test_scans_section_reads_scans_and_validation_stats_of_the_own_event(): void
    {
        $staff = $this->user(Role::STAFF);
        $device = $this->device(Device::STATUS_APPROVED, $this->orgA);
        $this->assign($staff, $this->eventA, $this->gateA, $device['device']);
        [$ticket, $credential] = $this->paidTicket($this->typeA);
        $this->scan($staff, $device, $this->eventA, $this->gateA, $credential)->assertOk();
        $this->scan($staff, $device, $this->eventA, $this->gateA, $credential)->assertOk(); // second scan: already used

        $stats = $this->as($this->hostA)->getJson("/api/organizer/events/{$this->eventA->id}/validation-stats")->assertOk()->json('data');
        $this->assertSame(2, $stats['total_scans']);
        $this->assertSame(1, $stats['tickets_admitted']);
        $this->assertSame(1, $stats['tickets_sold']);
        $this->assertSame(1, $stats['already_used']);
        foreach (['invalid', 'wrong_event', 'ticket_not_active', 'review_required', 'event_ended'] as $key) {
            $this->assertArrayHasKey($key, $stats, "the Scans tiles read {$key}");
        }
        $this->assertSame(1, collect($stats['per_gate'])->firstWhere('gate_id', $this->gateA->id)['admitted']);

        $scans = $this->as($this->hostA)->getJson("/api/organizer/events/{$this->eventA->id}/scans?per_page=50&page=1")->assertOk();
        $this->assertSame(2, $scans->json('meta.total'));
        $this->assertSame($ticket->public_code, $scans->json('data.0.ticket_code'));
        $used = $this->as($this->hostA)->getJson("/api/organizer/events/{$this->eventA->id}/scans?per_page=50&page=1&result=already_used&gate={$this->gateA->id}")->assertOk();
        $this->assertSame(['already_used'], array_column($used->json('data'), 'result'));

        $this->as($this->hostB)->getJson("/api/organizer/events/{$this->eventA->id}/scans")->assertForbidden();
        $this->as($this->hostB)->getJson("/api/organizer/events/{$this->eventA->id}/validation-stats")->assertForbidden();
    }

    public function test_ticket_theme_section_catalogue_pick_custom_and_preview(): void
    {
        $base = "/api/organizer/events/{$this->eventA->id}/ticket-theme";
        $catalogue = $this->as($this->hostA)->getJson('/api/organizer/ticket-themes')->assertOk()->json('data');
        $this->assertContains('purple-stub', array_column($catalogue['themes'], 'key'));
        $this->assertSame(['purple-stub', 'purple-full', 'maroon-gold', 'red-black', 'white-red'], array_column($catalogue['themes'], 'key'), 'the catalogue is the 5 design layouts');
        $this->assertNotEmpty($catalogue['custom']['layouts']);
        $this->assertArrayHasKey('max_kb', $catalogue['custom']['banner']);

        $this->as($this->hostA)->getJson($base)->assertOk()->assertJsonPath('data.explicit', false);
        // DECISION-5 (Brief E fix): theme saves go through the admin endpoint — the organizer
        // PUT refuses everyone without the `events.theme` grant. Same ThemeSave path, same body.
        $admin = $this->user(Role::SUPER_ADMIN);
        $adminBase = "/api/admin/events/{$this->eventA->id}/ticket-theme";
        $this->as($admin)->putJson($adminBase, ['theme' => 'purple-stub'])->assertOk()->assertJsonPath('data.theme.key', 'purple-stub')->assertJsonPath('data.explicit', true);
        $this->assertSame('purple-stub', $this->eventA->fresh()->ticket_theme);

        // Custom colours exactly as <input type="color"> gives them (lowercase hex).
        $this->as($admin)->putJson($adminBase, ['theme' => 'custom', 'primary' => '#0a0a0a', 'accent' => '#ff5500', 'layout' => 'stub'])
            ->assertOk()->assertJsonPath('data.theme.key', 'custom')->assertJsonPath('data.theme.primary', '#0A0A0A')->assertJsonPath('data.theme.has_banner', false);

        // The preview the page puts in its sandboxed iframe.
        $preview = $this->as($this->hostA)->get("{$base}/preview")->assertOk();
        $this->assertStringContainsString('text/html', $preview->headers->get('Content-Type'));
        $this->assertStringContainsString('data-theme="custom"', $preview->getContent());

        $this->as($this->hostB)->putJson($base, ['theme' => 'red-black'])->assertForbidden();
        $this->assertSame('custom', $this->eventA->fresh()->ticket_theme);
    }

    public function test_payment_gateways_section_reads_the_event_selection_and_saves_an_empty_list(): void
    {
        $base = "/api/organizer/events/{$this->eventA->id}/payment-gateways";
        $read = $this->as($this->hostA)->getJson($base)->assertOk()->json('data');
        $this->assertSame($this->eventA->id, $read['event_id']);
        foreach (['selected', 'offered', 'available'] as $key) {
            $this->assertIsArray($read[$key], "the page reads {$key}");
        }
        $this->assertSame([], $read['selected']);

        // Saving with nothing ticked is what the page sends when no gateway is chosen.
        $this->as($this->hostA)->putJson($base, ['gateways' => []])->assertOk()->assertJsonPath('data.selected', []);
        // A gateway that is not configured and enabled is refused; another organizer's event is hidden (404).
        $this->as($this->hostA)->putJson($base, ['gateways' => ['paystation']])->assertStatus(422);
        $this->as($this->hostB)->getJson($base)->assertNotFound();
    }

    // ------------------------------------------------------------------ coming-soon items

    public function test_event_card_wires_publish_and_approval_instead_of_a_coming_soon_card(): void
    {
        // MISMATCH-047: the "Request a new event" Coming Soon card is gone — the real approval
        // flow is wired into the event card and the Manage page instead (see PublishWorkflowTest
        // for the end-to-end flow). Nothing on this dashboard may promise a flow that is not wired.
        $html = $this->as($this->hostA)->get('/organizer')->assertOk()->getContent();
        $x = $this->xpath($html);
        $this->assertSame(0, $x->query('//*[@id="requestEventCard"]')->length, 'the Coming Soon card is gone');
        $this->assertStringNotContainsString('Coming soon', $html);
        $this->assertSame(1, $x->query('//*[@id="approvalCard"]')->length);

        $js = $this->asset('organizer-assets/dashboard.js');
        foreach (["'/approval-request'", "'/publish'", "'/unpublish'"] as $call) {
            $this->assertStringContainsString($call, $js, "dashboard.js calls {$call}");
        }
        // The Manage page carries the Publishing card with its status + actions slots.
        $page = $this->as($this->hostA)->get($this->eventPage($this->eventA))->assertOk()->getContent();
        foreach (['publishCard', 'publishStatus', 'publishActions'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $page, "Manage page carries #{$id}");
        }
    }

    public function test_payouts_card_is_a_real_card_wired_to_the_payout_requests_api(): void
    {
        $x = $this->xpath($this->as($this->hostA)->get('/organizer')->assertOk()->getContent());
        $card = $x->query('//*[@id="payoutCard"]');
        $this->assertSame(1, $card->length);
        $this->assertFalse($card->item(0)->hasAttribute('aria-disabled'));
        $this->assertStringNotContainsString('Coming soon', $card->item(0)->textContent);
        $this->assertSame('Payouts', trim($x->query('.//h2', $card->item(0))->item(0)->textContent));

        // A form that asks for a payout: amount, method, optional account details and event.
        $form = $x->query('.//form[@id="payoutForm"]', $card->item(0));
        $this->assertSame(1, $form->length);
        foreach (['payoutAmount' => 'input', 'payoutMethod' => 'input', 'payoutDetails' => 'input', 'payoutEvent' => 'select'] as $id => $tag) {
            $this->assertSame(1, $x->query('.//' . $tag . '[@id="' . $id . '"]', $card->item(0))->length, $id);
        }
        $buttons = $x->query('.//button[@type="submit"]', $card->item(0));
        $this->assertSame(1, $buttons->length);
        $this->assertFalse($buttons->item(0)->hasAttribute('disabled'), 'payout submit is enabled');
        $this->assertSame(1, $x->query('.//ul[@id="payoutList"]', $card->item(0))->length);
        $this->assertSame(1, $x->query('.//*[@id="payoutsEmpty"]', $card->item(0))->length);

        // The script reads the list and posts a request through the existing organizer endpoints.
        $script = $this->asset('organizer-assets/dashboard.js');
        $this->assertStringContainsString('/organizer/payout-requests', $script);
        $this->assertStringContainsString("method: 'POST'", $script);

        // The endpoints behind the card, driven the way the card drives them.
        $paid = Order::create(['event_id' => $this->eventA->id, 'status' => 'paid', 'buyer_name' => 'Buyer', 'buyer_email' => 'buyer@example.com', 'buyer_phone' => '01711000111', 'currency' => 'BDT', 'total_minor' => 2000000]);
        $paid->forceFill(['paid_at' => now()])->save();
        $created = $this->as($this->hostA)->postJson('/api/organizer/payout-requests', [
            'amount_minor' => 500000, 'method' => 'bKash 01711000111', 'event_id' => $this->eventA->id,
        ])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $list = $this->as($this->hostA)->getJson('/api/organizer/payout-requests')->assertOk()->json('data');
        $this->assertSame([$created], array_column($list, 'id'));
        $this->assertSame($this->eventA->id, $list[0]['event']['id']);
        $this->assertSame($this->eventA->public_code, $list[0]['event']['code']);
        // Another organizer's requests stay invisible.
        $this->as($this->hostB)->getJson('/api/organizer/payout-requests')->assertOk()->assertJsonPath('meta.total', 0);
    }

    // ------------------------------------------------------------------ pricing terms stay private

    public function test_no_commission_or_fee_wording_on_any_public_page_or_asset_of_the_panel(): void
    {
        // Everything a visitor can fetch without signing in: both shells, their script and stylesheet, and the home page.
        foreach (['/', '/organizer', $this->eventPage($this->eventA), '/organizer/events/EV-ZZZZZZ'] as $url) {
            $this->assertNoPricingTerms($this->guest()->get($url)->assertOk()->getContent(), $url);
        }
        $this->assertNoPricingTerms($this->asset('organizer-assets/dashboard.js'), 'dashboard.js');
        $this->assertNoPricingTerms($this->asset('organizer-assets/dashboard.css'), 'dashboard.css', isStylesheet: true);
        $this->assertNoPricingTerms(file_get_contents(resource_path('views/organizer-dashboard.blade.php')), 'organizer-dashboard.blade.php');

        // The signed-in shells are the same markup, so the same holds there.
        $this->assertNoPricingTerms($this->as($this->hostA)->get('/organizer')->assertOk()->getContent(), 'signed-in /organizer');
        $this->assertNoPricingTerms($this->as($this->hostA)->get($this->eventPage($this->eventA))->assertOk()->getContent(), 'signed-in event page');
    }

    public function test_home_goes_back_to_the_main_website_not_the_dashboard(): void
    {
        // Brief N item 2 (owner, 2026-12-23; reverses the 2026-11-30 PATCH-14 brand rule):
        // the panel logo goes to this account's dashboard home (/organizer), never the public
        // website. The explicit "Home" text link still goes back to the main website, and the
        // script must not hijack either ("All events" is the in-panel home instead).
        foreach (['/organizer', $this->eventPage($this->eventA)] as $url) {
            $x = $this->xpath($this->as($this->hostA)->get($url)->assertOk()->getContent());
            $brand = $x->query('//*[@id="homeLink"]')->item(0);
            $this->assertSame('/organizer', $brand->getAttribute('href'), "brand on {$url}");
            $home = $x->query('//a[@id="homeNavLink"]');
            $this->assertSame(1, $home->length, "explicit Home link on {$url}");
            $this->assertSame('/', $home->item(0)->getAttribute('href'));
            $this->assertSame('Home', trim($home->item(0)->textContent));
        }
        $js = $this->asset('organizer-assets/dashboard.js');
        $this->assertStringNotContainsString("panelLink('homeLink')", $js, 'the brand is a plain link now');
        $this->assertStringContainsString("panelLink('backLink')", $js, '"All events" still goes to the panel');
        $x = $this->xpath($this->as($this->hostA)->get($this->eventPage($this->eventA))->assertOk()->getContent());
        // backLink renders $panelUrl, an absolute URL — only its path is asserted.
        $this->assertStringEndsWith('/organizer', $x->query('//*[@id="backLink"]')->item(0)->getAttribute('href'));
    }
}
