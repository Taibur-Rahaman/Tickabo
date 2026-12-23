<?php

namespace Tests\Feature\Auth;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Support\BuildsTickabo;
use Tests\TestCase;

/**
 * PATCH-13 (MISMATCH-049, -041, -045; MISMATCH-010 root cause): login-shell + token handoff.
 *
 * Owner decision 2026-11-30: every panel page is a login-only shell for an anonymous visitor; the sign-in hands the
 * bearer token to the app without ever putting it in a URL, in HTML served to an anonymous visitor, or in a log;
 * the app keeps it encrypted (IndexedDB, AES-GCM, non-extractable key — the scanner's scheme) so reloads, other
 * panels and other tabs stay signed in; sign-out revokes it on the server. The scanner and public pages are untouched.
 *
 * One test per acceptance criterion of the build brief (§6), numbered AC1..AC7.
 */
class PanelLoginShellTest extends TestCase
{
    use BuildsTickabo;
    use RefreshDatabase;

    /** route name => [the page's own script, the id of one element that must exist only in the signed-in answer] */
    private const PANEL_ROUTES = [
        'account.index' => ['/account-assets/account.js', 'orderList'],
        'account.tickets.show' => ['/account-assets/account-ticket.js', 'ticketFrame'],
        'refund.requests.page' => ['/refund-assets/refund-queue.js', 'queueTable'],
        'payout.requests.page' => ['/payout-assets/payout-requests.js', 'payoutTable'],
        'admin.dashboard.page' => ['/admin-assets/admin-dashboard.js', 'section-queues'],
        'admin.event-approvals.page' => ['/approval-assets/event-approvals.js', 'queueBody'],
        'organizer.events.approval.page' => ['/approval-assets/event-approval.js', 'requestForm'],
        'admin.organizer-applications.page' => ['/applicant-assets/organizer-application-queue.js', 'queueTable'],
        'admin.homepage.page' => ['/admin-assets/homepage.js', 'textGroups'],
        'organizer-application.page' => ['/applicant-assets/organizer-application.js', 'uploadForm'],
        'organizer.history.page' => ['/history-assets/history.js', 'filters'],
        'organizer.dashboard.page' => ['/organizer-assets/dashboard.js', 'createForm'],
        'organizer.dashboard.event.page' => ['/organizer-assets/dashboard.js', 'createForm'],
        'organizer.event-theme.page' => ['/organizer-assets/event-theme.js', 'themeGrid'],
        // Phase 4 (Brief B §3A): the admin placement of the same Studio component.
        'admin.event-theme.page' => ['/organizer-assets/event-theme.js', 'themeGrid'],
        'admin.payment-gateways.page' => ['/admin-assets/payment-gateways.js', 'editForm'],
    ];

    private User $customer;

    private User $owner;

    private User $super;

    private Event $event;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();
        $org = $this->organizer('Dhaka Live');
        [$this->event, , $type] = $this->publishedEvent($org);
        $this->owner = $this->user(Role::ORGANIZER, $org->id);
        $this->customer = $this->user(Role::CUSTOMER);
        [$this->ticket] = $this->paidTicket($type, $this->customer);
        $this->super = $this->user(Role::SUPER_ADMIN);
    }

    /** route name => [url, the account that may open it] */
    private function panels(): array
    {
        $e = $this->event;

        return [
            'account.index' => ['/account', $this->customer],
            'account.tickets.show' => ['/account/tickets/'.$this->ticket->public_code, $this->customer],
            'refund.requests.page' => ['/refund-requests', $this->super],
            'payout.requests.page' => ['/payout-requests', $this->super],
            'admin.dashboard.page' => ['/admin', $this->super],
            'admin.event-approvals.page' => ['/admin/event-approvals', $this->super],
            'organizer.events.approval.page' => ["/organizer/events/{$e->id}/approval", $this->owner],
            'admin.organizer-applications.page' => ['/admin/organizer-applications', $this->super],
            'admin.homepage.page' => ['/admin/homepage', $this->super],
            'organizer-application.page' => ['/organizer-application', $this->customer],
            'organizer.history.page' => ['/organizer/history', $this->owner],
            'organizer.dashboard.page' => ['/organizer', $this->owner],
            'organizer.dashboard.event.page' => ['/organizer/events/'.$e->public_code, $this->owner],
            'organizer.event-theme.page' => ["/organizer/events/{$e->id}/theme", $this->owner],
            'admin.event-theme.page' => ["/admin/events/{$e->id}/theme", $this->super],
            'admin.payment-gateways.page' => ['/admin/payment-gateways', $this->super],
        ];
    }

    /** Brief E §5: the portal a page belongs to. */
    private function portalFor(string $url): string
    {
        return match (true) {
            str_starts_with($url, '/admin'), $url === '/payout-requests', $url === '/refund-requests' => 'admin',
            str_starts_with($url, '/organizer/'), $url === '/organizer' => 'organizer',
            default => 'customer',
        };
    }

    /** Brief E §5: every browser sign-in names its portal; admin pages take an admin sign-in, organizer pages an organizer one. */
    private function signIn(User $user, string $portal = 'customer'): array
    {
        $this->app['auth']->forgetGuards();
        $res = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password', 'portal' => $portal])->assertOk();

        return [$res->json('token'), $res->json('expires_at'), $res];
    }

    /** What session.js sends to mount a page: the same URL, the token in the Authorization header. */
    private function mount(string $url, ?string $token): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $res = $this->withHeaders(array_filter(['Authorization' => $token ? 'Bearer '.$token : null, 'X-Tickabo-Panel' => 'mount']))->get($url);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $res;
    }

    /** @return array<string, string> id => inner HTML of every [data-panel-part] element (empty means empty) */
    private function parts(string $html): array
    {
        preg_match_all('#<(section|div|dialog) id="([^"]+)" data-panel-part[^>]*>#', $html, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        $out = [];
        foreach ($m as $open) {
            $tag = $open[1][0];
            $start = $open[0][1] + strlen($open[0][0]);
            $depth = 1;
            $pos = $start;
            while ($depth > 0 && preg_match('#<(/?)'.$tag.'\b[^>]*>#', $html, $n, PREG_OFFSET_CAPTURE, $pos)) {
                $depth += $n[1][0] === '/' ? -1 : 1;
                $pos = $n[0][1] + strlen($n[0][0]);
                if ($depth === 0) {
                    $out[$open[2][0]] = substr($html, $start, $n[0][1] - $start);
                }
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ AC2: anonymous gets the shell only

    public function test_ac2_every_panel_page_is_a_login_only_shell_for_an_anonymous_visitor(): void
    {
        $this->assertSame(array_keys(self::PANEL_ROUTES), array_keys($this->panels()));
        foreach ($this->panels() as $name => [$url]) {
            [$script, $marker] = self::PANEL_ROUTES[$name];
            $route = Route::getRoutes()->getByName($name);
            $this->assertContains('panel.shell', $route->gatherMiddleware(), "{$name} carries the login-shell middleware");
            $this->assertContains('web', $route->excludedMiddleware(), "{$name}: still no session/cookie/CSRF middleware");

            $res = $this->get($url)->assertOk();
            $html = $res->getContent();
            $this->assertStringContainsString('<meta name="tickabo-session" content="shell">', $html, $url);
            $this->assertStringContainsString('id="loginForm"', $html, "{$url}: the sign-in form");
            $this->assertEmpty($res->headers->getCookies(), "{$url}: no cookie");
            $this->assertStringContainsString('Authorization', (string) $res->headers->get('Vary'), "{$url}: caches keep the two answers apart");
            $this->assertStringNotContainsString('Bearer', $html, "{$url}: no token in the shell");
            if ($marker !== null) {
                $this->assertStringNotContainsString('id="'.$marker.'"', $html, "{$url}: no panel markup for a visitor");
                $parts = $this->parts($html);
                $this->assertNotEmpty($parts, "{$url} has panel slots");
                foreach ($parts as $id => $inner) {
                    $this->assertSame('', trim($inner), "{$url}: #{$id} is empty for a visitor");
                }
            }
            // session.js is the first script on the page, so the page's own (deferred) script can use it.
            preg_match_all('#<script src="([^"?]+)[^"]*" defer></script>#', $html, $scripts);
            $this->assertSame('/panel-assets/session.js', $scripts[1][0] ?? null, "{$url}: session.js loads first");
            $this->assertContains($script, $scripts[1], "{$url}: its own script");
            $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, "{$url}: no inline script (CSP)");
        }

        // Constraint 4 (MISMATCH-011): no admin URL anywhere on the customer-facing shells.
        foreach (['/account', '/account/tickets/'.$this->ticket->public_code, '/organizer-application'] as $url) {
            $this->assertStringNotContainsString('/admin', $this->get($url)->getContent(), $url);
        }
    }

    public function test_ac2_only_a_valid_token_of_an_active_account_gets_the_panel(): void
    {
        $tokens = []; // one sign-in per account (the login limiter is real here too)
        foreach ($this->panels() as $name => [$url, $user]) {
            [, $marker] = self::PANEL_ROUTES[$name];
            $portal = $this->portalFor($url);
            $token = $tokens[$user->id.$portal] ??= $this->signIn($user, $portal)[0];
            $res = $this->mount($url, $token)->assertOk();
            $html = $res->getContent();
            $this->assertStringContainsString('<meta name="tickabo-session" content="signed-in">', $html, $url);
            $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'), "{$url}: the signed-in answer is never cached");
            $this->assertStringContainsString('Authorization', (string) $res->headers->get('Vary'));
            $this->assertStringNotContainsString($token, $html, "{$url}: the token is never written into a page");
            $this->assertStringNotContainsString(explode('|', $token)[1], $html);
            $this->assertEmpty($res->headers->getCookies(), "{$url}: still no cookie");
            if ($marker !== null) {
                $this->assertStringContainsString('id="'.$marker.'"', $html, "{$url}: the panel markup comes with the token");
            }
        }

        // Anything less than a valid token of an active account is the shell.
        $url = '/refund-requests';
        $this->assertStringContainsString('content="shell"', $this->mount($url, 'not-a-real-token')->getContent());
        $this->assertStringContainsString('content="shell"', $this->mount($url, '1|'.str_repeat('a', 40))->getContent());
        [$expired] = $this->signIn($this->super, 'admin');
        DB::table('personal_access_tokens')->update(['expires_at' => now()->subMinute()]);
        $this->assertStringContainsString('content="shell"', $this->mount($url, $expired)->getContent(), 'expired token');
        [$suspended] = $this->signIn($this->owner, 'organizer');
        $this->owner->forceFill(['status' => User::STATUS_SUSPENDED])->save();
        $this->assertStringContainsString('content="shell"', $this->mount('/organizer/history', $suspended)->getContent(), 'suspended account');
    }

    public function test_ac2_role_and_ownership_rules_still_apply_to_the_mount_request(): void
    {
        // The organizer dashboard still refuses a non-organizer (403 + audit) and someone else's event.
        [$customerToken] = $this->signIn($this->customer);
        $this->mount('/organizer', $customerToken)->assertForbidden();
        $other = $this->user(Role::ORGANIZER, $this->organizer('Other Org')->id);
        [$otherToken] = $this->signIn($other, 'organizer');
        $this->mount('/organizer/events/'.$this->event->public_code, $otherToken)->assertForbidden();
        // The dashboard mounts from /organizer (tickabo-mount), so an event refusal cannot block the panel itself.
        $this->assertStringContainsString('<meta name="tickabo-mount" content="'.url('/organizer').'">', $this->get('/organizer/events/'.$this->event->public_code)->getContent());

        // A ticket page mounts only for its holder; without the mount header the holder gets the ticket itself.
        $path = '/account/tickets/'.$this->ticket->public_code;
        [$holderToken] = $this->signIn($this->customer);
        $mounted = $this->mount($path, $holderToken)->assertOk()->getContent();
        $this->assertStringContainsString('id="ticketFrame"', $mounted);
        $this->assertStringNotContainsString($this->ticket->public_code.'</', $mounted, 'the mounted page has no ticket data in it');
        $this->app['auth']->forgetGuards();
        $themed = $this->withToken($holderToken)->get($path)->assertOk()->getContent();
        $this->withoutToken();
        $this->assertStringNotContainsString('tickabo-session', $themed, 'a plain bearer request still gets the themed ticket (Task 24)');
        $this->mount($path, $otherToken)->assertNotFound();
    }

    // ------------------------------------------------------------------ AC3: the token never leaks

    public function test_ac3_the_token_travels_only_in_the_login_body_and_the_authorization_header(): void
    {
        $logged = [];
        Events::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message.' '.json_encode($e->context);
        });

        [$token, $expiresAt, $login] = $this->signIn($this->owner, 'organizer');
        $this->assertNotEmpty($expiresAt, 'the expiry the browser keeps beside the token');
        $this->assertStringContainsString('no-store', (string) $login->headers->get('Cache-Control'), 'the handoff body is never cached');
        $this->assertEmpty($login->headers->getCookies(), 'the handoff sets no cookie');
        $this->assertStringNotContainsString($token, (string) $login->headers->get('Location'));

        foreach (['/organizer/history', '/organizer', '/refund-requests'] as $url) {
            $this->mount($url, $token)->assertOk();
            $this->assertStringNotContainsString($token, $this->get($url)->getContent());
        }
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/auth/logout')->assertOk();
        $this->withoutToken();

        $secret = explode('|', $token)[1];
        foreach ($logged as $line) {
            $this->assertStringNotContainsString($secret, $line, 'no token in any log line');
        }
        foreach (DB::table('audit_logs')->get() as $row) {
            $this->assertStringNotContainsString($secret, json_encode($row), 'no token in the audit log');
        }

        // The browser side: no script builds a URL with a token, stores it in Web Storage or a cookie.
        $scripts = ['panel-assets/session.js', 'panel-assets/nav.js'];
        foreach (self::PANEL_ROUTES as [$script]) {
            $scripts[] = ltrim($script, '/');
        }
        foreach (array_unique($scripts) as $file) {
            $js = preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(public_path($file)));
            $this->assertDoesNotMatchRegularExpression('/[?&](access_|bearer_)?token=/i', $js, "{$file}: never a token in a URL");
            $this->assertDoesNotMatchRegularExpression('/localStorage|sessionStorage/', $js, "{$file}: never Web Storage");
            // Rebase note (v5, Phase 4 language): account.js sets only the tickabo_locale preference
            // cookie ('en'/'bn') — never the token. Any other cookie assignment still fails here.
            $this->assertDoesNotMatchRegularExpression('/document\.cookie\s*=\s*\'(?!tickabo_locale=)/', $js, "{$file}: never a cookie except the language preference");
        }
        $session = (string) file_get_contents(public_path('panel-assets/session.js'));
        $this->assertStringContainsString("{ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']", $session, 'non-extractable AES-GCM key, as on the scanner');
        $this->assertStringContainsString("meta('tickabo-mount') || (location.pathname + location.search)", $session, 'the mount asks for the page itself');
        $this->assertStringContainsString("Authorization: 'Bearer ' + token", $session);
        $this->assertStringContainsString("credentials: 'omit'", $session);
    }

    // ------------------------------------------------------------------ AC4: sign-out revokes on the server

    public function test_ac4_sign_out_revokes_the_token_and_the_shell_returns(): void
    {
        [$token] = $this->signIn($this->super, 'admin');
        $this->assertStringContainsString('content="signed-in"', $this->mount('/admin', $token)->getContent());

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/auth/logout')->assertOk(); // what session.js signOut() sends
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
        $this->withoutToken();
        $this->assertSame(0, $this->super->tokens()->count(), 'revoked on the server, not just forgotten in the page');
        $this->assertStringContainsString('content="shell"', $this->mount('/admin', $token)->getContent(), 'the login shell returns');

        // Sign out everywhere still revokes every token (the session-row delete there is a no-op: none exist).
        [$a] = $this->signIn($this->owner);
        [$b] = $this->signIn($this->owner);
        $this->app['auth']->forgetGuards();
        $this->withToken($a)->postJson('/api/auth/logout/all')->assertOk()->assertJsonPath('tokens_revoked', 2);
        $this->app['auth']->forgetGuards();
        $this->withToken($b)->getJson('/api/auth/me')->assertUnauthorized();
        $this->withoutToken();

        // Every panel script's sign-out goes through the shared revoke (no page only "forgets" the token any more).
        foreach (self::PANEL_ROUTES as [$script]) {
            $js = (string) file_get_contents(public_path(ltrim($script, '/')));
            $this->assertMatchesRegularExpression('/async function logout\(\) \{[^}]*TickaboSession\.signOut\(\)/', $js, "{$script}: sign-out revokes");
        }
    }

    // ------------------------------------------------------------------ AC1: one sign-in, in the real browser script

    public function test_ac1_one_sign_in_survives_reload_navigation_across_panels_and_tabs(): void
    {
        if ((new ExecutableFinder)->find('node') === null) {
            $this->markTestSkipped('node not installed: session.js was not run (the server-side ACs above still ran).');
        }
        // One account that may open admin, organizer, theme and customer pages.
        $both = $this->owner;
        UserRoleAssignment::create(['user_id' => $both->id, 'role_id' => Role::idFor(Role::SUPER_ADMIN), 'scope_type' => null, 'scope_id' => null]);
        // Brief E §5: one ADMIN sign-in: it opens every admin page; organizer pages need their own sign-in.
        [$token, $expiresAt] = $this->signIn($both, 'admin');

        $paths = ['/admin', '/admin/payment-gateways', '/payout-requests', '/refund-requests'];
        $pages = [];
        foreach ([...$paths, '/organizer'] as $path) {
            $shell = $this->get($path)->assertOk()->getContent();
            // The organizer portal refuses an admin-portal token outright (403); session.js never sends it there.
            $signed = $path === '/organizer' ? $this->mount($path, $token)->assertForbidden()->getContent() : $this->mount($path, $token)->assertOk()->getContent();
            $pages[] = ['path' => $path, 'shell' => $shell, 'signed' => $signed];
        }

        $p = new Process(['node', base_path('tests/Support/Panel/run-panel-session.js')]);
        $p->setInput(json_encode([
            'script' => public_path('panel-assets/session.js'),
            'api' => rtrim(url('/api'), '/'),
            'login' => ['token' => $token, 'expires_at' => $expiresAt, 'portal' => 'admin'],
            'pages' => $pages,
            'tokenKey' => 'token:admin',
            'otherPortal' => '/organizer',
        ]));
        $p->mustRun();
        $out = json_decode($p->getOutput(), true);
        $steps = collect($out['steps'])->groupBy('step');

        $first = $steps['first-visit'][0];
        $this->assertNull($first['token']);
        $this->assertSame(0, $first['calls'], 'a first visit asks the server nothing');
        $this->assertTrue($first['empty'] && $first['loginShown'], 'the login shell, panel slots empty');

        $in = $steps['sign-in'][0];
        $this->assertSame(200, $in['status']);
        $this->assertTrue($in['sameToken']);
        $this->assertContains('view-dashboard', $in['filled'], 'the admin dashboard mounted');
        $this->assertTrue($in['stored'], 'kept for the next page load');
        $this->assertFalse($in['plaintextStored'], 'kept encrypted, never as plain text');
        $this->assertFalse($in['keyExtractable'], 'the key cannot be read out');
        $this->assertSame('AES-GCM', $in['keyAlgorithm']);
        $this->assertSame($expiresAt, $in['exp']);

        $reload = $steps['reload'][0];
        $this->assertSame([200, true], [$reload['status'], $reload['sameToken']], 'reload: still signed in, same account');
        $this->assertContains('view-dashboard', $reload['filled']);
        $this->assertTrue($reload['loginHidden'], 'no second sign-in form');

        $navigated = collect($steps['navigate'])->keyBy('path');
        // Brief N item 7: payment gateways mounts one console slot (view-panel).
        foreach (['/admin/payment-gateways' => 'view-panel', '/payout-requests' => 'view-queue', '/refund-requests' => 'view-queue'] as $path => $part) {
            $this->assertSame(200, $navigated[$path]['status'], "{$path}: no re-sign-in");
            $this->assertTrue($navigated[$path]['sameToken'], $path);
            $this->assertContains($part, $navigated[$path]['filled'], "{$path}: panel mounted");
        }

        // The organizer portal does not use the admin sign-in: its own login shell, no request, admin sign-in kept.
        $other = $steps['other-portal'][0];
        $this->assertSame([null, 0, true, true], [$other['token'], $other['calls'], $other['kept'], $other['loginShown']]);

        $out1 = $steps['sign-out'][0];
        $this->assertTrue($out1['revoked'], 'POST /api/auth/logout with the token');
        $this->assertFalse($out1['stored'], 'forgotten in the browser');
        $this->assertTrue($out1['empty'], 'panel removed from the page');
        $this->assertNull($out1['token']);

        $after = $steps['after-sign-out'][0];
        $this->assertSame([null, 0], [$after['token'], $after['calls']], 'the next load is the login shell again');

        $rejected = $steps['rejected-token'][0];
        $this->assertSame([401, null, false], [$rejected['status'], $rejected['token'], $rejected['stored']], 'a token the server no longer accepts is dropped');

        $expired = $steps['expired'][0];
        $this->assertSame([null, 0, false], [$expired['token'], $expired['calls'], $expired['stored']], 'an expired sign-in is dropped without a request');

        // Brief K: a mount answered with the anonymous shell (cache/proxy) does not delete a sign-in
        // the API still accepts; the next load mounts normally.
        $shell = $steps['shell-answer'][0];
        $this->assertSame([0, true, true], [$shell['status'], $shell['sameToken'], $shell['stored']], 'shell answer keeps the sign-in');
        $retry = $steps['shell-answer-retry'][0];
        $this->assertSame(200, $retry['status']);
        $this->assertTrue($retry['sameToken']);

        // Brief K: a sign-in with under half its life left refreshes on resume; the old token is revoked.
        $refresh = $steps['refresh'][0];
        $this->assertSame([200, true, true, true], [$refresh['status'], $refresh['refreshed'], $refresh['stored'], $refresh['oldRevoked']], 'sliding refresh on resume');

        // Where the token went: only ever in an Authorization header, never in a URL; no Web Storage, no cookie.
        foreach ($out['calls'] as $call) {
            $this->assertStringNotContainsString(explode('|', $token)[1], $call['url']);
            $this->assertSame('omit', $call['credentials']);
            if ($call['method'] === 'GET' && ! str_contains($call['url'], '/auth/me')) {
                // Brief K: the one non-mount GET is the /auth/me verify after a shell mount answer.
                $this->assertTrue($call['mount'], 'every page request it makes is a mount');
                $this->assertMatchesRegularExpression('#^(/|'.preg_quote(url('/'), '#').')#', $call['url'], 'same-origin: the page itself');
            }
        }
        $this->assertSame([], $out['storage'], 'no Web Storage');
        $this->assertFalse($out['cookie'], 'no cookie');
    }

    // ------------------------------------------------------------------ AC5 + AC6: scanner and public pages untouched

    public function test_ac5_ac6_scanner_and_public_pages_stay_as_they_were(): void
    {
        foreach (['scanner.page', 'scanner.manifest', 'scanner.sw', 'organizer.history.csv'] as $name) {
            $this->assertNotContains('panel.shell', Route::getRoutes()->getByName($name)->gatherMiddleware(), $name);
        }
        $scanner = $this->withUnencryptedCookie('tickabo_staff_shell', '1')->get('/scanner')->assertOk();
        $this->assertStringNotContainsString('session.js', $scanner->getContent(), 'the scanner keeps its own bearer + device flow');
        $this->assertStringNotContainsString('tickabo-session', $scanner->getContent());
        $this->assertEmpty($scanner->headers->getCookies());
        foreach (['scanner-assets/app.js', 'scanner-assets/core.js'] as $file) {
            $js = (string) file_get_contents(public_path($file));
            $this->assertStringNotContainsString('TickaboSession', $js, "{$file} is untouched");
            // Brief M supersedes this point for app.js only: a Staff-tab sign-in on /login is
            // adopted once from tickabo-session so staff land straight in the scanner. Still no
            // session.js / TickaboSession on the scanner (asserted above).
            if ($file !== 'scanner-assets/app.js') {
                $this->assertStringNotContainsString("'tickabo-session'", $js, "{$file}: its own IndexedDB, not the panels'");
            }
        }
        $this->get('/scanner/manifest.webmanifest')->assertOk();
        $this->get('/scanner/sw.js')->assertOk();

        $public = ['/', '/events', '/events/'.$this->event->public_code, '/organizers', '/tickets/lookup', '/reset-password', '/refund-request', '/scanner/manifest.webmanifest', '/scanner/sw.js'];
        foreach ($public as $url) {
            $res = $this->get($url)->assertOk();
            $this->assertEmpty($res->headers->getCookies(), "{$url}: no cookie");
            // Phase 5 / Brief C (owner correction 2026-11-29: a signed-in customer still sees the marketplace home page,
            // with a profile menu) supersedes this one point for the home page only: GET / loads session.js to read the
            // browser's own stored sign-in and mounts the menu from GET /account/menu. It stays a public page: no
            // cookie (above), never a login shell of its own (no tickabo-session state, below), no data in its HTML
            // (tests/Feature/Marketplace/HomeProfileMenuTest.php). Every other public page stays session-free.
            if ($url !== '/') {
                $this->assertStringNotContainsString('/panel-assets/session.js', $res->getContent(), "{$url}: no panel session on a public page");
            }
            $this->assertStringNotContainsString('tickabo-session', $res->getContent(), $url);
        }
    }

    // ------------------------------------------------------------------ AC7: PATCH-04 signed PDF link intact

    public function test_ac7_the_mounted_account_page_carries_the_signed_pdf_link_and_it_still_works(): void
    {
        [$token] = $this->signIn($this->customer);
        $html = $this->mount('/account', $token)->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<a href="([^"]+/tickets\.pdf/signed\?[^"]+)">Download tickets \(PDF\)</a>#', $html, $m), 'the paid order shows the signed link');
        $link = html_entity_decode($m[1]);
        $this->assertStringNotContainsString(explode('|', $token)[1], $link, 'the signed link is not the bearer token');
        $this->assertMatchesRegularExpression('/[?&]expires=\d+/', $link);

        $this->app['auth']->forgetGuards();
        $pdf = $this->get($link)->assertOk(); // a plain anchor: no Authorization header at all
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
        $tampered = preg_replace_callback('/signature=([0-9a-f]+)/', fn ($s) => 'signature='.substr($s[1], 0, -1).(str_ends_with($s[1], 'a') ? 'b' : 'a'), $link);
        $this->assertNotSame($link, $tampered);
        $this->get($tampered)->assertForbidden();
        $this->get(strtok($link, '?'))->assertForbidden(); // unsigned
        $this->travel(121)->minutes();
        $this->get($link)->assertForbidden(); // 2h expiry
    }
}
