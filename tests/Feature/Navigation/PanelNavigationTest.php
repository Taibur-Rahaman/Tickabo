<?php

namespace Tests\Feature\Navigation;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Phase 3.6 (OD-037): role-aware in-panel navigation.
 *
 * Owner rule: links between panels exist ONLY inside a role's own area. Organizer pages link to organizer pages,
 * admin pages to admin pages, the scanner links nowhere, and nothing links across roles.
 *
 * Exception (owner rule 2026-11-30, PATCH-14): Home ('/') is the public main website, not another role's area,
 * so every panel nav links it — Home inside a dashboard takes the user back to the main website. The ban that
 * remains is on /account (customer area) and on links into another role's panel.
 *
 * The staff shells are public and data-free, and the bearer token lives in the page's memory. So "signed in on the
 * page" means what the browser does after sign-in: it asks for the same page with the bearer token, and the server
 * answers with the nav of that user's own area. These tests make that request with a real token.
 */
class PanelNavigationTest extends TestCase
{
    use RefreshDatabase;

    private const HISTORY = '/organizer/history';

    private const GATEWAYS = '/admin/payment-gateways';

    private const QUEUE = '/refund-requests';

    private const PAYOUTS = '/payout-requests';

    /** Phase 4 (shared nav): the two main dashboards now carry the shared nav too. */
    private const ADMIN_DASHBOARD = '/admin';

    private const ORGANIZER_DASHBOARD = '/organizer';

    /** The staff shells whose nav depends on who is signed in. */
    private const GATED_SHELLS = [self::HISTORY, self::GATEWAYS, self::QUEUE, self::PAYOUTS];

    private User $organizer;

    private User $superAdmin;

    private User $admin;

    private User $staff;

    private User $customer;

    private Event $event;

    private Ticket $ticket;

    private User $holder;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer('Dhaka Live');
        [$this->event, , $type] = $this->publishedEvent($org);
        $this->organizer = $this->user(Role::ORGANIZER, $org->id);
        $this->superAdmin = $this->user(Role::SUPER_ADMIN);
        $this->admin = $this->user(Role::ADMIN, null, ['orders.refund']);
        $this->staff = $this->user(Role::STAFF);
        $this->customer = $this->user(Role::CUSTOMER);
        [$this->ticket] = $this->paidTicket($type);
        $this->holder = User::findOrFail($this->ticket->holder_user_id);
    }

    // ------------------------------------------------------------------ helpers

    /** GET a page as a browser would: anonymous, or with a real bearer token (never a session). */
    /** $mount: the request /panel-assets/session.js makes to mount the signed-in page (PATCH-13). */
    private function page(string $path, ?User $as = null, ?string $token = null, bool $mount = false): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        if ($as !== null || $token !== null) {
            $this->withToken($token ?? $as->createToken('nav-test')->plainTextToken);
        }
        if ($mount) {
            $this->withHeader('X-Tickabo-Panel', 'mount');
        }

        // Brief M2: the scanner shell serves only after staff sign-in; these
        // navigation sweeps inspect that shell, so carry the flag cookie.
        if ($path === '/scanner') {
            $this->withUnencryptedCookie('tickabo_staff_shell', '1');
        }

        return $this->get($path);
    }

    private function ticketPath(): string
    {
        return '/account/tickets/'.$this->ticket->public_code;
    }

    /** @return list<string> every <a href> in the document */
    private function anchors(string $html): array
    {
        preg_match_all('#<a\b[^>]*\bhref="([^"]*)"#i', $html, $m);

        return $m[1];
    }

    /** @return list<string> every URL-carrying attribute (anchors, stylesheets, scripts, forms, images) */
    private function allUrls(string $html): array
    {
        preg_match_all('#\b(?:href|src|action|formaction|data-href)="([^"]*)"#i', $html, $m);

        return $m[1];
    }

    /** The path of a same-site URL ("/admin", "http://localhost/admin?x" → "/admin"); null for "#frag", mailto: etc. */
    private function pathOf(string $url): ?string
    {
        $url = html_entity_decode($url);
        if (preg_match('#^https?://[^/]+(/[^?\#]*)?#i', $url, $m)) {
            return $m[1] ?? '/';
        }
        if (! str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return null;
        }

        return preg_replace('/[?#].*$/', '', $url);
    }

    private function under(?string $path, string $prefix): bool
    {
        return $path !== null && ($path === $prefix || str_starts_with($path, $prefix.'/'));
    }

    /** @return array<string, string> label => href of the rendered panel nav ([] when there is none) */
    private function navLinks(string $html): array
    {
        if (preg_match('#<nav class="panel-nav"[^>]*>(.*?)</nav>#s', $html, $nav) !== 1) {
            return [];
        }
        preg_match_all('#<a class="panel-nav__link" href="([^"]*)"[^>]*>([^<]*)</a>#', $nav[1], $m, PREG_SET_ORDER);

        return array_column(array_map(fn ($a) => [trim(html_entity_decode($a[2])), $a[1]], $m), 1, 0);
    }

    private function navArea(string $html): ?string
    {
        return preg_match_all('#<nav class="panel-nav" data-panel-nav="([a-z]+)"#', $html, $m) === 1 ? $m[1][0] : null;
    }

    // Brief F point 7: the console pages (history, the admin queues, the home page editor) carry
    // their nav in the sidebar, not the old strip. Same questions, same answers.
    /** @return list<string> every side-link href in the console sidebar, in order */
    private function consoleLinks(string $html): array
    {
        preg_match_all('#<a class="side-link" href="([^"]*)"[^>]*>#', $html, $m);

        return $m[1];
    }

    private function consoleArea(string $html): ?string
    {
        return preg_match('#<aside class="sidebar" aria-label="([^"]+)">#', $html, $m) === 1 ? $m[1] : null;
    }

    private function assertNoNav(string $html, string $why): void
    {
        $this->assertStringNotContainsString('data-panel-nav', $html, $why);
        $this->assertStringNotContainsString('panel-nav__link', $html, $why);
        // The old strip, where a page still has one, is empty and hidden; the console pages
        // (Brief F) have no strip at all, which is also "no nav". (The console sidebar itself is
        // checked separately, per page — the dashboards still render theirs for any signed-in
        // account, a pre-existing gap outside this group.)
        if (str_contains($html, 'id="panelNav"')) {
            $this->assertMatchesRegularExpression('#<div id="panelNav"[^>]*\shidden>\s*</div>#', $html, "{$why}: the nav slot is empty and hidden");
        }
    }

    private function assertNoLinksInto(array $prefixes, string $html, string $why): void
    {
        foreach ($this->allUrls($html) as $url) {
            foreach ($prefixes as $prefix) {
                $this->assertFalse($this->under($this->pathOf($url), $prefix), "{$why}: found a link into {$prefix} ({$url})");
            }
        }
    }

    // ------------------------------------------------------------------ one role, one area

    public function test_an_organizer_signed_in_on_the_history_page_sees_organizer_links_only(): void
    {
        $res = $this->page(self::HISTORY, $this->organizer)->assertOk();
        $html = $res->getContent();

        // Brief F point 7: the history page lives in the organizer console now — its nav is the
        // dashboard's sidebar (15 links, 4 groups) plus the History button in the side foot, not
        // the old 4-link strip. The sidebar links are hash pages of the organizer dashboard.
        $this->assertSame('Organizer', $this->consoleArea($html));
        $this->assertSame(['/organizer#dashboard', '/organizer#analytics', '/organizer#events', '/organizer#create', '/organizer#types', '/organizer#studio', '/organizer#seating', '/organizer#orders', '/organizer#attendees', '/organizer#checkin', '/organizer#coupons', '/organizer#promotions', '/organizer#revenue', '/organizer#team', '/organizer#settings'], $this->consoleLinks($html));
        $this->assertStringContainsString('<a class="btn small" href="/organizer/history" aria-current="page">History</a>', $html, 'the current page is marked');
        $this->assertSame(1, substr_count($html, 'aria-current="page"'));
        $this->assertSame(1, substr_count($html, 'id="consoleSignOut"'), 'one sign-out control in the console');

        $this->assertNoLinksInto(['/admin', '/account', '/scanner'], $html, 'organizer on the history page');

        // The signed-in variant is private to that user.
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $this->assertStringContainsString('Authorization', (string) $res->headers->get('Vary'));
        $this->assertEmpty($res->headers->getCookies(), 'still no cookie and no session');
    }

    public function test_an_admin_signed_in_on_the_gateways_page_sees_admin_links_only(): void
    {
        foreach (['Super Admin' => $this->superAdmin, 'Admin' => $this->admin] as $label => $user) {
            $html = $this->page(self::GATEWAYS, $user)->assertOk()->getContent();

            $this->assertSame('admin', $this->navArea($html), $label);
            // /admin IS linked now: Phase 3.4 (admin dashboard) registered the page, and config already
            // listed it first. /admin/event-approvals IS linked now: Phase 3.1 (OD-037) registered the admin
            // queue page, and config already listed it. /admin/organizer-applications IS linked now: Phase 3.2
            // (OD-037) registered the review-queue page, and config already listed it.
            // Owner rule (2026-11-30, PATCH-14): Home ('/') is in every panel nav — back to the main
            // website. '/' is the public site, not another role's area.
            $this->assertSame(['Dashboard' => '/admin', 'Home' => '/', 'Payment gateways' => '/admin/payment-gateways', 'Event approvals' => '/admin/event-approvals', 'Organizer applications' => '/admin/organizer-applications', 'Home page' => '/admin/homepage', 'Refund requests' => '/admin/refund-requests', 'Payout requests' => '/admin/payout-requests'], $this->navLinks($html), $label);
            $this->assertStringContainsString('<a class="panel-nav__link" href="/admin/payment-gateways" aria-current="page"', $html);
            $this->assertNoLinksInto(['/organizer', '/account', '/scanner'], $html, "{$label} on the gateways page");
        }
    }

    public function test_the_two_dashboards_carry_the_shared_nav_of_their_own_area_only(): void
    {
        // Rebase note (9pm batch): + 'Payout requests' => '/payout-requests' — P2-05 added the payout
        // queue to the admin nav after P4-3 was written against cdc38e46; the tree's admin nav
        // (config/tickabo.php) renders it, so the dashboard's nav carries it too.
        $adminLinks = ['Dashboard' => '/admin', 'Home' => '/', 'Payment gateways' => '/admin/payment-gateways', 'Event approvals' => '/admin/event-approvals', 'Organizer applications' => '/admin/organizer-applications', 'Home page' => '/admin/homepage', 'Refund requests' => '/admin/refund-requests', 'Payout requests' => '/admin/payout-requests'];
        $organizerLinks = ['Dashboard' => '/organizer', 'Home' => '/', 'History' => '/organizer/history', 'Refund requests' => '/refund-requests'];

        foreach (['Super Admin' => $this->superAdmin, 'Admin' => $this->admin] as $label => $user) {
            $res = $this->page(self::ADMIN_DASHBOARD, $user)->assertOk();
            $html = $res->getContent();
            $this->assertSame('admin', $this->navArea($html), $label);
            $this->assertSame($adminLinks, $this->navLinks($html), $label);
            $this->assertStringContainsString('<a class="panel-nav__link" href="/admin" aria-current="page"', $html, 'the dashboard itself is the current page');
            $this->assertStringContainsString('Authorization', (string) $res->headers->get('Vary'), $label);
            $this->assertNoLinksInto(['/organizer', '/account', '/scanner'], $html, "{$label} on the admin dashboard");
        }

        $html = $this->page(self::ORGANIZER_DASHBOARD, $this->organizer)->assertOk()->getContent();
        $this->assertSame('organizer', $this->navArea($html));
        $this->assertSame($organizerLinks, $this->navLinks($html));
        $this->assertStringContainsString('<a class="panel-nav__link" href="/organizer" aria-current="page"', $html, 'the dashboard itself is the current page');
        $this->assertNoLinksInto(['/admin', '/account', '/scanner'], $html, 'organizer on the organizer dashboard');

        // Visitors see the sign-in shell with an empty, hidden nav slot — no links at all.
        foreach ([self::ADMIN_DASHBOARD, self::ORGANIZER_DASHBOARD] as $shell) {
            $this->assertNoNav($this->page($shell)->assertOk()->getContent(), "anonymous on {$shell}");
        }
        // Cross-role: an organizer on the admin dashboard gets no nav; an admin on the organizer
        // dashboard is refused the panel outright (403), so there is no page to leak links from.
        $this->assertNoNav($this->page(self::ADMIN_DASHBOARD, $this->organizer)->assertOk()->getContent(), 'organizer on the admin dashboard');
        $this->page(self::ORGANIZER_DASHBOARD, $this->admin)->assertForbidden();
        $this->page(self::ORGANIZER_DASHBOARD, $this->superAdmin)->assertForbidden();
    }

    public function test_the_refund_requests_page_shows_an_admin_the_admin_nav_and_an_organizer_the_organizer_nav(): void
    {
        // Rebase note: + 'Dashboard' => '/admin' — the admin dashboard (Phase 3.4) merged after
        // panel-navigation, so the admin nav now links it first (same pattern as the organizer note below).
        // Owner rule (2026-11-30, PATCH-14): + 'Home' => '/' in both navs — back to the main website.
        $adminLinks = ['Dashboard' => '/admin', 'Home' => '/', 'Payment gateways' => '/admin/payment-gateways', 'Event approvals' => '/admin/event-approvals', 'Organizer applications' => '/admin/organizer-applications', 'Home page' => '/admin/homepage', 'Refund requests' => '/admin/refund-requests', 'Payout requests' => '/admin/payout-requests'];
        // Rebase note: + 'Dashboard' => '/organizer' — the dashboard merged just before panel-navigation
        // in the serial, so the organizer nav now links it (same as the history-page test above).
        $organizerLinks = ['Dashboard' => '/organizer', 'Home' => '/', 'History' => '/organizer/history', 'Refund requests' => '/refund-requests'];

        foreach ([$this->superAdmin, $this->admin] as $user) {
            $html = $this->page(self::QUEUE, $user)->assertOk()->getContent();
            $this->assertSame('admin', $this->navArea($html));
            $this->assertSame($adminLinks, $this->navLinks($html));
            $this->assertNoLinksInto(['/organizer', '/account', '/scanner'], $html, 'admin on the refund queue');
        }

        $html = $this->page(self::QUEUE, $this->organizer)->assertOk()->getContent();
        $this->assertSame('organizer', $this->navArea($html));
        $this->assertSame($organizerLinks, $this->navLinks($html));
        $this->assertNoLinksInto(['/admin', '/account', '/scanner'], $html, 'organizer on the refund queue');
        $this->assertStringContainsString('<a class="panel-nav__link" href="/refund-requests" aria-current="page"', $html);

        // Someone who holds both roles gets ONE nav, never both: admin, like the page script's choice of list.
        $both = $this->user(Role::ORGANIZER, $this->organizer('Second Org')->id);
        UserRoleAssignment::create(['user_id' => $both->id, 'role_id' => Role::idFor(Role::SUPER_ADMIN), 'scope_type' => null, 'scope_id' => null]);
        $html = $this->page(self::QUEUE, $both)->assertOk()->getContent();
        $this->assertSame('admin', $this->navArea($html), 'exactly one nav');
        $this->assertSame($adminLinks, $this->navLinks($html));
        $this->assertNoLinksInto(['/organizer'], $html, 'both roles on the refund queue');
    }

    public function test_a_customer_on_the_account_ticket_page_sees_customer_links_only(): void
    {
        // PATCH-13: the page a visitor's browser loads is the login shell only: no nav, not even a hidden one.
        $anonymous = $this->page($this->ticketPath())->assertOk()->getContent();
        $this->assertNoNav($anonymous, 'anonymous on the account ticket page');
        // Brief N item 2: the panel logo goes to the account home (/account), not the website.
        $this->assertSame(['/account', '/locale/en?next=/account', '/locale/bn?next=/account', '/reset-password'], $this->anchors($anonymous), 'the shell links only to the account home (logo), the language toggle and the reset page'); // Brief K toggle
        // The holder's signed-in page (what session.js mounts) carries the customer nav, hidden until shown.
        $html = $this->page($this->ticketPath(), $this->holder, null, true)->assertOk()->getContent();
        $this->assertSame('customer', $this->navArea($html));
        // Rebase note: the original said the customer account page (/account) "is not in this base" — it
        // merged as PR #28 (customer account), so its link now renders.
        $this->assertSame(['My account' => '/account', 'Home' => '/'], $this->navLinks($html));
        $this->assertMatchesRegularExpression('#<div id="panelNav"[^>]*data-nav-source="page"[^>]*\shidden>#', $html, 'hidden until sign-in');
        $this->assertSame(1, substr_count($html, 'data-nav-signout'));
        $this->assertNoLinksInto(['/admin', '/organizer', '/refund-requests', '/scanner'], $html, 'account ticket page');
        // Rebase note: PR #31 (forgot-password) added a 'Forgot your password?' link to every sign-in shell,
        // so the account page now also carries /reset-password. It is shell content, not panel navigation.
        // Brief E §2: the logo (home) in the header and in the sidebar, then the nav links, then the reset link.
        // Brief K: + language toggle, My Tickets back link and the per-ticket PDF download.
        $anchors = $this->anchors($html);
        // Brief N item 2: both logos (header + nav) go to the account home, not the website.
        $this->assertSame(['/account', '/account', '/account', '/', '/locale/en?next=/account', '/locale/bn?next=/account', '/reset-password', '/account#tickets'], array_slice($anchors, 0, 8), 'the logo + account + home + toggle + reset + tickets links are the links on the page');
        $this->assertMatchesRegularExpression('#/api/ticket-files/tickets/[^/]+/pdf\?expires=\d+&amp;signature=[0-9a-f]+$#', $anchors[8] ?? '', 'the per-ticket PDF download link');

        // Unchanged from Task 24: with the holder's token this URL is the ticket itself. No panel links in it.
        $ticket = $this->page($this->ticketPath(), $this->holder)->assertOk()->getContent();
        $this->assertStringContainsString($this->ticket->public_code, $ticket);
        $this->assertStringNotContainsString('panel-nav', $ticket);
        $this->assertNoLinksInto(['/admin', '/organizer', '/refund-requests', '/scanner'], $ticket, 'the rendered ticket');
    }

    // ------------------------------------------------------------------ nobody else gets a nav

    public function test_visitors_and_accounts_outside_a_pages_area_get_no_nav(): void
    {
        foreach (self::GATED_SHELLS as $shell) {
            $res = $this->page($shell)->assertOk();
            $this->assertNoNav($res->getContent(), "anonymous on {$shell}");
            $this->assertStringContainsString('id="loginForm"', $res->getContent());
            $this->assertStringContainsString('Authorization', (string) $res->headers->get('Vary'));

            foreach (['customer' => $this->customer, 'staff' => $this->staff] as $label => $user) {
                $this->assertNoNav($this->page($shell, $user)->assertOk()->getContent(), "{$label} on {$shell}");
            }
            $this->assertNoNav($this->page($shell, null, 'not-a-real-token')->assertOk()->getContent(), "bad token on {$shell}");
        }

        // An organizer on an admin page and an admin on an organizer page: no nav either way.
        $this->assertNoNav($this->page(self::GATEWAYS, $this->organizer)->assertOk()->getContent(), 'organizer on the admin gateways page');
        $this->assertNoNav($this->page(self::HISTORY, $this->superAdmin)->assertOk()->getContent(), 'super admin on the organizer history page');
        $this->assertNoNav($this->page(self::HISTORY, $this->admin)->assertOk()->getContent(), 'admin on the organizer history page');

        // Brief F point 7: the history page's nav is the console sidebar, gated on the organizer
        // area — nobody outside it sees the sidebar at all.
        foreach ([null, $this->customer, $this->staff, $this->superAdmin, $this->admin] as $user) {
            $this->assertStringNotContainsString('class="side-link', $this->page(self::HISTORY, $user)->assertOk()->getContent(), 'no organizer sidebar outside the organizer area');
        }

        // A suspended account keeps a token until it expires; it gets no nav.
        $token = $this->organizer->createToken('nav-test')->plainTextToken;
        $this->organizer->forceFill(['status' => User::STATUS_SUSPENDED])->save();
        foreach ([self::HISTORY, self::QUEUE] as $shell) {
            $this->assertNoNav($this->page($shell, null, $token)->assertOk()->getContent(), "suspended organizer on {$shell}");
        }

        // A revoked role is gone at once (assignments are re-read on every request).
        $token = $this->admin->createToken('nav-test')->plainTextToken;
        UserRoleAssignment::query()->where('user_id', $this->admin->id)->update(['revoked_at' => now()]);
        app(AccessControl::class)->forget($this->admin); // its memo is per request; one test shares one app instance
        $this->assertNoNav($this->page(self::GATEWAYS, null, $token)->assertOk()->getContent(), 'admin whose role was revoked');
    }

    // ------------------------------------------------------------------ grep-style sweeps

    public function test_no_cross_role_href_exists_in_any_rendered_shell(): void
    {
        $shells = [...self::GATED_SHELLS, $this->ticketPath(), '/scanner', '/reset-password', '/refund-request'];
        $actors = [
            'anonymous' => null, 'customer' => $this->customer, 'ticket holder' => $this->holder, 'staff' => $this->staff,
            'organizer' => $this->organizer, 'admin' => $this->admin, 'super admin' => $this->superAdmin,
        ];
        $checked = 0;
        foreach ($shells as $shell) {
            foreach ($actors as $who => $user) {
                $res = $this->page($shell, $user);
                if ($res->status() === 404) {
                    continue; // another user's ticket: no page at all
                }
                $html = $res->assertOk()->getContent();
                $paths = array_map(fn ($u) => $this->pathOf($u), $this->allUrls($html));
                // Brief N item 2: the panel logo links to the shell's OWN dashboard home
                // (/admin, /organizer, /account or /scanner) even in the anonymous shell —
                // it is that page's own login, not a cross-role link. Drop that one exact
                // path; any deeper link into another area still fails below.
                foreach (['/admin', '/organizer', '/account', '/scanner'] as $ownHome) {
                    if ($this->under($shell, $ownHome) && ($i = array_search($ownHome, $paths, true)) !== false) {
                        unset($paths[$i]);
                        $paths = array_values($paths);
                    }
                }
                $admin = array_filter($paths, fn ($p) => $this->under($p, '/admin'));
                $organizer = array_filter($paths, fn ($p) => $this->under($p, '/organizer'));
                $account = array_filter($paths, fn ($p) => $this->under($p, '/account'));
                $where = "{$who} on {$shell}";

                $this->assertTrue($admin === [] || $organizer === [], "{$where}: admin and organizer links in one page");
                // Owner rule (2026-11-30, PATCH-14): '/' is the public main website, allowed on panel
                // shells — the "customer link" ban here is on /account only, never on Home.
                $this->assertTrue(($admin === [] && $organizer === []) || ($account === []), "{$where}: staff-area and customer links in one page");
                if (! in_array($who, ['admin', 'super admin'], true)) {
                    $this->assertSame([], $admin, "{$where}: link into /admin");
                }
                if ($who !== 'organizer') {
                    $this->assertSame([], $organizer, "{$where}: link into /organizer");
                }
                if (in_array($shell, self::GATED_SHELLS, true)) {
                    $this->assertSame([], $account, "{$where}: customer link on a staff page");
                }
                $this->assertLessThanOrEqual(1, substr_count($html, 'data-panel-nav='), "{$where}: more than one nav");
                $checked++;
            }
        }
        // 8 shells x 7 actors, minus the ticket page for the 5 signed-in accounts that do not hold the ticket (404).
        $this->assertSame(51, $checked, 'every shell was rendered for every actor');
    }

    public function test_no_public_page_links_into_any_panel(): void
    {
        $pages = ['/' => 'home', '/?preview=demo' => 'home (demo preview)', '/reset-password' => 'reset password', '/refund-request' => 'refund request'];
        foreach ($pages as $url => $name) {
            $html = $this->page($url)->assertOk()->getContent();
            $this->assertNoLinksInto(['/admin', '/organizer', '/refund-requests', '/scanner'], $html, $name);
            $this->assertStringNotContainsString('panel-nav', $html, "{$name}: the panel nav is not part of public pages");
            // Phase 5 / Brief C (owner correction 2026-11-29): the home page loads the shared panel session script, to
            // show a signed-in customer's profile menu (mounted from GET /account/menu), and nothing else from
            // /panel-assets/ — no panel nav script or style. Every other public page loads nothing from there.
            // Brief K: session.js is versioned (?v=content-hash) so the immutable cache cannot pin an old copy.
            $assets = $url === '/' ? preg_replace('#<script src="/panel-assets/session\.js(\?v=[0-9a-f]{16})?" defer></script>#', '', $html) : $html;
            $this->assertStringNotContainsString('/panel-assets/', $assets, $name);
        }
        $this->assertStringContainsString('Dhaka Live', $this->page('/')->getContent(), 'the home page really listed an event');

        // There is no HTML event page in this base; the public event data behind the home page has no panel URL either.
        foreach (['/api/events', '/api/events/'.$this->event->public_code, '/api/events/'.$this->event->public_code.'/ticket-types'] as $url) {
            $json = str_replace('\\/', '/', $this->page($url)->assertOk()->getContent());
            $this->assertDoesNotMatchRegularExpression('#/(admin|organizer|refund-requests|scanner)(?![\w-])#', $json, $url);
        }
    }

    public function test_the_scanner_has_no_navigation_at_all(): void
    {
        // P3A-2: GET /scanner is the sign-in-only shell now — no tab strip here any more.
        // The reset link is still its only anchor, and there is still no panel nav or panel asset.
        foreach ([null, $this->staff, $this->organizer, $this->superAdmin] as $user) {
            $html = $this->page('/scanner', $user)->assertOk()->getContent();
            // Rebase note: PR #31 (forgot-password) added a 'Forgot your password?' link to the scanner's sign-in
            // shell. It is shell content, not navigation: still no panel nav, no panel assets, sign-out only.
            // Brief K: plus the language toggle (EN default / বাংলা).
            // Brief N item 2: plus the logo, which goes to the scanner home itself.
            $this->assertSame(['/scanner', '/locale/bn?next=/scanner', '/reset-password'], $this->anchors($html), 'the scanner links nowhere except its own logo, the language toggle and reset link');
            $this->assertSame(0, preg_match_all('#<nav\b[^>]*>#i', $html, $navs), 'the sign-in shell has no nav at all');
            $this->assertStringNotContainsString('panel-nav', $html);
            $this->assertStringNotContainsString('/panel-assets/', $html);
            $this->assertSame(0, substr_count($html, 'id="logoutBtn"'), 'sign-out lives in the app UI, not the login shell');
            $this->assertStringContainsString('id="loginForm"', $html, 'the sign-in form is the shell');
        }
        // The app UI (staff, bearer token): its one <nav> is the in-page Scan / Queue / Recent / Setup
        // tab strip (buttons that switch views), as before — and sign-out is there, with no other links.
        // Rebase note (Phase 3A login gate): the sign-in form — and its reset link — moved to the login
        // shell, so the app UI links nowhere now.
        $app = $this->page('/scanner/app', $this->staff)->assertOk()->getContent();
        $this->assertSame([], $this->anchors($app), 'the app UI links nowhere');
        $this->assertSame(1, preg_match_all('#<nav\b[^>]*>#i', $app, $navs));
        $this->assertSame('<nav class="tabs">', $navs[0][0]);
        $this->assertStringNotContainsString('panel-nav', $app);
        $this->assertStringNotContainsString('/panel-assets/', $app);
        $this->assertSame(1, substr_count($app, 'id="logoutBtn"'), 'sign-out only, as before');
        foreach (['resources/views/scanner.blade.php', 'resources/views/scanner-app.blade.php', 'public/scanner-assets/app.js', 'public/scanner-assets/core.js'] as $file) {
            $this->assertStringNotContainsString('PanelNav', file_get_contents(base_path($file)), "{$file} is untouched by the nav");
        }
    }

    // ------------------------------------------------------------------ sign-out

    public function test_sign_out_revokes_the_token_and_returns_to_the_panel_sign_in(): void
    {
        $token = $this->postJson('/api/auth/login', ['email' => $this->organizer->email, 'password' => 'password', 'token_name' => 'history', 'portal' => 'organizer'])
            ->assertOk()->json('token');

        $this->assertSame('Organizer', $this->consoleArea($this->page(self::HISTORY, null, $token)->assertOk()->getContent()));

        // What the nav's "Sign out" does: revoke the token on the server, then forget it in the page.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/auth/logout')->assertOk();
        $this->assertSame(0, $this->organizer->tokens()->count(), 'the token is gone');

        $html = $this->page(self::HISTORY, null, $token)->assertOk()->getContent();
        $this->assertNoNav($html, 'after sign-out');
        $this->assertMatchesRegularExpression('#<section id="view-login" hidden>#', $html, 'back at the panel sign-in form');
        $this->assertStringContainsString('id="loginForm"', $html);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_each_shell_script_shows_the_nav_after_sign_in_and_clears_token_and_nav_on_sign_out(): void
    {
        $scripts = [
            'history-assets/history.js' => 'signedOut',
            'admin-assets/payment-gateways.js' => 'signedOut',
            'admin-assets/admin-dashboard.js' => 'signedOut',
            'refund-assets/refund-queue.js' => 'signedOut',
            'account-assets/account-ticket.js' => 'showLogin',
        ];
        foreach ($scripts as $file => $backToSignIn) {
            $js = file_get_contents(public_path($file));
            $this->assertSame(1, substr_count($js, 'window.TickaboPanelNav.show(S.token, logout)'), "{$file}: the nav's sign-out is the page's own logout()");
            // Returning to the sign-in form forgets the token and removes the nav in the same function.
            // P4-4 note: admin-dashboard.js stops its 30 s sync poll first (stopSyncPoll();) before
            // clearing the token — the token-clear / show-login / nav-hide sequence is unchanged.
            $this->assertMatchesRegularExpression(
                '/function '.$backToSignIn.'\(\w*\) \{\s*(?:if \(!msg[^\n]*\n\s*)?(?:stopSyncPoll\(\);\s*)?S\.token = null;[^}]*view-login\'\)\.hidden = false;[^}]*TickaboPanelNav\.hide\(\);/s', $js, $file
            );
            // logout() revokes the token on the server (best effort) and then goes back to the sign-in form.
            // PATCH-13: the revoke is the shared session's signOut(), which POSTs /auth/logout (checked below).
            $this->assertMatchesRegularExpression('/async function logout\(\) \{.*?TickaboSession\.signOut\(\).*?'.$backToSignIn.'\(/s', $js, $file);
            $this->assertDoesNotMatchRegularExpression('/(localStorage|sessionStorage)\s*\./', $js, "{$file}: the token never goes to Web Storage");
        }

        $session = file_get_contents(public_path('panel-assets/session.js'));
        $this->assertMatchesRegularExpression('/async signOut\(\) \{.*?revoke\(s\.token\)/s', $session, 'signOut() revokes the token');
        $this->assertMatchesRegularExpression("/async function revoke\(token\) \{.*?'\/auth\/logout'.*?method: 'POST'.*?Authorization: 'Bearer ' \+ token/s", $session, 'the revoke is POST /auth/logout with the token in the header');
        $this->assertDoesNotMatchRegularExpression('/localStorage|sessionStorage|document\.cookie/', preg_replace('#/\*.*?\*/#s', '', $session), 'session.js never uses Web Storage or cookies');

        $nav = file_get_contents(public_path('panel-assets/nav.js'));
        $this->assertDoesNotMatchRegularExpression('/localStorage|sessionStorage|document\.cookie|indexedDB/', preg_replace('#/\*.*?\*/#s', '', $nav), 'nav.js keeps nothing');
        $this->assertStringContainsString("Authorization: 'Bearer ' + token", $nav);
        $this->assertStringContainsString('window.location.pathname', $nav, 'the token goes in a header to this same page, never in a URL');
        $this->assertStringContainsString("credentials: 'omit'", $nav);
        $this->assertFileExists(public_path('panel-assets/nav.css'));
    }

    // ------------------------------------------------------------------ links follow the pages that exist

    public function test_a_link_appears_only_when_its_page_exists(): void
    {
        // Every link rendered in this base goes to a registered GET page: no dead links.
        // Brief F point 7: the history page's links are the console sidebar's hash pages plus its
        // History button, not the old 4-link strip.
        $rendered = array_unique(array_merge(
            array_merge($this->consoleLinks($this->page(self::HISTORY, $this->organizer)->getContent()), ['/organizer/history']),
            array_values($this->navLinks($this->page(self::GATEWAYS, $this->superAdmin)->getContent())),
            array_values($this->navLinks($this->page($this->ticketPath(), $this->holder, null, true)->getContent())),
        ));
        // Rebase note: the original list predates two merges — the dashboard (/organizer, Phase 3.3,
        // just before this item in the serial) and the customer account page (/account, PR #28) — so
        // both links render now. The "no dead links" rule below still holds for every rendered href.
        // Second rebase note: /admin (admin dashboard, Phase 3.4) merged after panel-navigation, so
        // its Dashboard link renders too, first in the admin nav order.
        // OD-046 note: + /admin/homepage — the home page editor is an admin page, listed in the admin
        // nav after the organizer applications (config tickabo.navigation.admin).
        // Owner rule (2026-11-30, PATCH-14): '/' is second now, not last — Home is the second link
        // in the organizer nav, so it renders before History in the merged set.
        $this->assertSame(['/organizer#dashboard', '/organizer#analytics', '/organizer#events', '/organizer#create', '/organizer#types', '/organizer#studio', '/organizer#seating', '/organizer#orders', '/organizer#attendees', '/organizer#checkin', '/organizer#coupons', '/organizer#promotions', '/organizer#revenue', '/organizer#team', '/organizer#settings', '/organizer/history', '/admin', '/', '/admin/payment-gateways', '/admin/event-approvals', '/admin/organizer-applications', '/admin/homepage', '/admin/refund-requests', '/admin/payout-requests', '/account'], array_values($rendered));
        foreach ($rendered as $href) {
            $this->page($href)->assertOk();
        }

        // When a later task registers a page that config already lists, its link shows up with no other change.
        // (The history page's nav is the console sidebar and does not follow config at all, so it is
        // unchanged by the new routes; the gateways page below carries the original point.)
        Route::get('/organizer', fn () => 'dashboard')->withoutMiddleware('web');
        Route::get('/admin/event-approvals', fn () => 'approvals')->withoutMiddleware('web');
        Route::get('/account', fn () => 'account')->withoutMiddleware('web');

        $this->assertSame(
            ['/organizer#dashboard', '/organizer#analytics', '/organizer#events', '/organizer#create', '/organizer#types', '/organizer#studio', '/organizer#seating', '/organizer#orders', '/organizer#attendees', '/organizer#checkin', '/organizer#coupons', '/organizer#promotions', '/organizer#revenue', '/organizer#team', '/organizer#settings'],
            $this->consoleLinks($this->page(self::HISTORY, $this->organizer)->getContent())
        );
        $this->assertSame(
            // Rebase note: + 'Dashboard' => '/admin' — the admin dashboard (Phase 3.4) merged after
            // panel-navigation, so its link renders first here too.
            // Owner rule (2026-11-30, PATCH-14): + 'Home' => '/' in both navs.
            // Portal QA #14: + 'Payout requests' — the payout queue page is listed in the admin nav.
            ['Dashboard' => '/admin', 'Home' => '/', 'Payment gateways' => '/admin/payment-gateways', 'Event approvals' => '/admin/event-approvals', 'Organizer applications' => '/admin/organizer-applications', 'Home page' => '/admin/homepage', 'Refund requests' => '/admin/refund-requests', 'Payout requests' => '/admin/payout-requests'],
            $this->navLinks($this->page(self::GATEWAYS, $this->superAdmin)->getContent())
        );
        $this->assertSame(['My account' => '/account', 'Home' => '/'], $this->navLinks($this->page($this->ticketPath(), $this->holder, null, true)->getContent()));
    }

    public function test_the_payout_requests_page_shows_an_admin_the_admin_nav_with_its_link(): void
    {
        // Portal QA #14: the payout queue had no nav at all, so no admin page could link to it.
        // Rebase note (cdc38e46): + 'Home' => '/' — PATCH-14 put Home second in every panel nav.
        $adminLinks = ['Dashboard' => '/admin', 'Home' => '/', 'Payment gateways' => '/admin/payment-gateways', 'Event approvals' => '/admin/event-approvals', 'Organizer applications' => '/admin/organizer-applications', 'Home page' => '/admin/homepage', 'Refund requests' => '/admin/refund-requests', 'Payout requests' => '/admin/payout-requests'];
        foreach ([$this->superAdmin, $this->admin] as $user) {
            $html = $this->page(self::PAYOUTS, $user)->assertOk()->getContent();
            $this->assertSame('admin', $this->navArea($html));
            $this->assertSame($adminLinks, $this->navLinks($html));
            $this->assertNoLinksInto(['/organizer', '/account', '/scanner'], $html, 'admin on the payout queue');

            // Brief F point 14: the queue lives inside /admin now; on the console page the
            // Payout Requests sidebar item is the one marked current.
            $console = $this->page('/admin/payout-requests', $user)->assertOk()->getContent();
            $this->assertStringContainsString('<a class="side-link" href="/admin/payout-requests" aria-current="page">', $console);
        }

        // The queue is admin-only: an organizer gets no nav on it.
        $this->assertNoNav($this->page(self::PAYOUTS, $this->organizer)->assertOk()->getContent(), 'organizer on the payout queue');
    }

    public function test_a_misconfigured_link_into_another_area_is_never_rendered(): void
    {
        $bad = [
            ['label' => 'Gateways', 'path' => '/admin/payment-gateways'],   // another role's area
            ['label' => 'Scanner', 'path' => '/scanner'],                   // staff area
            ['label' => 'Elsewhere', 'path' => '//elsewhere.example/organizer/history'],
            ['label' => 'Script', 'path' => 'javascript:alert(1)'],
            ['label' => 'Query', 'path' => '/organizer/history?next=/admin'],
            ['label' => 'History', 'path' => '/organizer/history'],
        ];
        config(['tickabo.navigation.organizer.links' => $bad]);
        // Brief F point 7: the history page's nav is the console sidebar, which does not read config
        // at all — a misconfigured config list cannot put a bad link on this page.
        $this->assertSame(['/organizer#dashboard', '/organizer#analytics', '/organizer#events', '/organizer#create', '/organizer#types', '/organizer#studio', '/organizer#seating', '/organizer#orders', '/organizer#attendees', '/organizer#checkin', '/organizer#coupons', '/organizer#promotions', '/organizer#revenue', '/organizer#team', '/organizer#settings'], $this->consoleLinks($this->page(self::HISTORY, $this->organizer)->getContent()));

        config(['tickabo.navigation.admin.links' => [['label' => 'History', 'path' => '/organizer/history'], ['label' => 'Payment gateways', 'path' => '/admin/payment-gateways']]]);
        $this->assertSame(['Payment gateways' => '/admin/payment-gateways'], $this->navLinks($this->page(self::GATEWAYS, $this->superAdmin)->getContent()));

        config(['tickabo.navigation.customer.links' => [['label' => 'Refund queue', 'path' => '/refund-requests'], ['label' => 'Gateways', 'path' => '/admin/payment-gateways'], ['label' => 'Home', 'path' => '/']]]);
        $this->assertSame(['Home' => '/'], $this->navLinks($this->page($this->ticketPath(), $this->holder, null, true)->getContent()));
    }

    public function test_the_nav_keeps_every_shell_inside_its_strict_content_security_policy(): void
    {
        $views = [
            self::GATEWAYS => [$this->superAdmin, '/admin-assets/payment-gateways.js'],
            self::QUEUE => [$this->admin, '/refund-assets/refund-queue.js'],
            // Phase 4 (shared nav): the two main dashboards are shells under the same CSP.
            self::ADMIN_DASHBOARD => [$this->admin, '/admin-assets/admin-dashboard.js'],
            self::ORGANIZER_DASHBOARD => [$this->organizer, '/organizer-assets/dashboard.js'],
            $this->ticketPath() => [$this->holder, '/account-assets/account-ticket.js'],
        ];
        foreach ($views as $shell => [$user, $pageScript]) {
            $res = $this->page($shell, $user, null, true)->assertOk(); // PATCH-13: the signed-in (mounted) page
            $html = $res->getContent();
            $this->assertNotNull($this->navArea($html), $shell);
            $this->assertStringContainsString("script-src 'self'", (string) $res->headers->get('Content-Security-Policy'));
            $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, "{$shell}: no inline script");
            preg_match('#<nav class="panel-nav".*?</nav>#s', $html, $nav);
            $this->assertDoesNotMatchRegularExpression('#\sstyle=|\son[a-z]+=#i', $nav[0], "{$shell}: no inline style or handler in the nav");
            // nav.js is loaded before the page script that calls it (both deferred, so they run in this order).
            $this->assertSame(1, substr_count($html, '<script src="/panel-assets/nav.js?v='), $shell);
            $this->assertLessThan(strpos($html, $pageScript), strpos($html, '/panel-assets/nav.js'), $shell);
            $this->assertStringContainsString('<link rel="stylesheet" href="/panel-assets/nav.css?v=', $html);
        }

        // Brief F point 7: the history page is a console shell now — no old nav strip, no nav.js or
        // nav.css. It keeps the same strict CSP and no inline script, and loads console.css instead.
        $res = $this->page(self::HISTORY, $this->organizer, null, true)->assertOk();
        $html = $res->getContent();
        $this->assertStringContainsString("script-src 'self'", (string) $res->headers->get('Content-Security-Policy'));
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, 'history: no inline script');
        $this->assertStringContainsString('<link rel="stylesheet" href="/panel-assets/console.css?v=', $html);
        $this->assertStringNotContainsString('/panel-assets/nav.js', $html, 'history: no old nav script');
        $this->assertStringNotContainsString('panel-nav', $html, 'history: no old nav strip');
    }
}
