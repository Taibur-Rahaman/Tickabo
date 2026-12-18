<?php

namespace Tests\Feature\Marketplace;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Phase 5 / Brief C (owner correction 2026-11-29 ~12:45): "when a customer logs in they log in JUST AS A PROFILE, like
 * e-commerce" — after sign-in the customer still sees the marketplace home page, now with a side profile menu:
 * Profile / My Tickets / Order History / Sign out (brief §3.1.1, §4.1).
 *
 * The home page stays one public, cookie-free page for everyone. The menu is never in its HTML: the shared PATCH-13
 * session (session.js) mounts it from GET /account/menu, which answers it only to a valid bearer token of an active
 * account. Customer links only, whatever the account's role; never an admin or panel URL.
 */
class HomeProfileMenuTest extends TestCase
{
    use RefreshDatabase;

    private const MENU_LINKS = ['/account#profile', '/account#tickets', '/account#orders'];

    private function signIn(User $user): string
    {
        $this->app['auth']->forgetGuards();
        $token = (string) $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();

        return $token;
    }

    /** What session.js sends from the home page: its tickabo-mount URL, the token in the Authorization header. */
    private function menu(?string $token, string $lang = 'bn'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $res = $this->withHeaders(array_filter(['Authorization' => $token !== null ? 'Bearer '.$token : null, 'X-Tickabo-Panel' => 'mount']))
            ->get('/account/menu?lang='.$lang);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $res;
    }

    private function assertShell(TestResponse $res, string $why): void
    {
        $html = $res->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="tickabo-session" content="shell">', $html, $why);
        $this->assertStringContainsString('<div id="accountMenu" data-panel-part></div>', $html, "{$why}: the slot stays empty");
        $this->assertStringNotContainsString('href=', $html, $why);
    }

    // ------------------------------------------------------------------ signed out: the public page, unchanged

    public function test_signed_out_home_page_is_the_public_page_with_no_profile_menu_and_no_panel_url(): void
    {
        [$event] = $this->publishedEvent($this->organizer('Dhaka Live'));
        $this->withUnencryptedCookie('tickabo_locale', 'bn');
        $res = $this->get('/')->assertOk();
        $html = $res->getContent();

        $this->assertStringContainsString($event->title, $html, 'the real home page');
        $this->assertEmpty($res->headers->getCookies(), 'still cookie-free');
        $this->assertStringContainsString('<div id="accountMenu" data-panel-part class="account-slot" hidden></div>', $html, 'an empty slot, nothing in it');
        foreach (['data-account-menu', 'account-panel', 'data-account-signout', '/account#', 'tickabo-session', 'Bearer'] as $absent) {
            $this->assertStringNotContainsString($absent, $html, "no {$absent} in the public HTML");
        }
        $this->assertDoesNotMatchRegularExpression('#/admin(?![a-z-])#', $html, 'never the admin URL');
        $this->assertDoesNotMatchRegularExpression('#href="/(organizer|scanner|refund-requests|payout-requests)(?:/|")#', $html, 'no panel URL');
        // The signed-out header is what it was: log in + create account (in a layout-neutral wrapper).
        $this->assertStringContainsString('<a class="btn btn-ghost hide-sm" href="/login">লগইন</a>', $html); // Brief K unified login
        $this->assertStringContainsString('<a class="btn btn-purple" href="/organizers">অ্যাকাউন্ট তৈরি</a>', $html);
        $this->assertSame(2, substr_count($html, 'data-auth-out'), 'header + phone menu');

        // Wiring: the shared session script runs first, the menu comes from /account/menu in the page language.
        preg_match_all('#<script src="([^"?]+)[^"]*" defer></script>#', $html, $scripts);
        $this->assertSame(['/panel-assets/session.js', '/marketplace-assets/home.js'], $scripts[1]);
        $this->assertStringContainsString('<meta name="tickabo-mount" content="/account/menu?lang=bn">', $html);
        $this->assertStringContainsString('<meta name="tickabo-api" content="/api">', $html);
        // The page now reads the stored sign-in, so it gets the panels' script rule (docs/AUTH_RBAC.md).
        $csp = (string) $res->headers->get('Content-Security-Policy');
        foreach (["script-src 'self'", "connect-src 'self'", "object-src 'none'", "base-uri 'none'", "frame-ancestors 'none'"] as $rule) {
            $this->assertStringContainsString($rule, $csp);
        }
        $this->assertStringNotContainsString('unsafe-inline', $csp);
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, 'no inline script');
        $this->assertDoesNotMatchRegularExpression('#\sstyle="#', $html, 'no inline style for the CSP to refuse');
        // The demo preview is a different view and is not touched.
        $demo = $this->get('/?preview=demo')->assertOk();
        $this->assertNull($demo->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('session.js', $demo->getContent());
    }

    // ------------------------------------------------------------------ the menu: only for a valid token

    public function test_the_menu_comes_only_with_a_valid_token_of_an_active_account(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $customer->forceFill(['name' => 'Rahim Uddin'])->save();
        $token = $this->signIn($customer);

        $res = $this->menu($token)->assertOk();
        $html = $res->getContent();
        $this->assertStringContainsString('<meta name="tickabo-session" content="signed-in">', $html);
        foreach (['প্রোফাইল', 'আমার টিকিট', 'অর্ডার হিস্ট্রি', 'সাইন আউট', 'Rahim Uddin', e($customer->email)] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString('<span class="account-avatar" aria-hidden="true">R</span>', $html);
        $this->assertStringContainsString('<span class="account-first" aria-hidden="true">Rahim</span>', $html);
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'), 'never cached');
        $this->assertStringContainsString('Authorization', (string) $res->headers->get('Vary'), 'caches keep the answers apart');
        $this->assertEmpty($res->headers->getCookies());
        $this->assertStringNotContainsString(explode('|', $token)[1], $html, 'the token is never written into the menu');

        // Anything less than a valid token of an active account is the empty shell (session.js then drops it).
        $this->assertShell($this->menu(null), 'no token');
        $this->assertShell($this->menu('not-a-real-token'), 'garbage');
        $this->assertShell($this->menu('1|'.str_repeat('a', 40)), 'unknown token');
        $other = $this->user(Role::CUSTOMER);
        $suspended = $this->signIn($other);
        $other->forceFill(['status' => User::STATUS_SUSPENDED])->save();
        $this->assertShell($this->menu($suspended), 'suspended account');
        DB::table('personal_access_tokens')->update(['expires_at' => now()->subMinute()]);
        $this->assertShell($this->menu($token), 'expired token');
    }

    public function test_menu_links_are_customer_only_whatever_the_role_and_each_opens_an_account_view(): void
    {
        $org = $this->organizer('Dhaka Live');
        $accounts = [
            'customer' => $this->user(Role::CUSTOMER),
            'organizer' => $this->user(Role::ORGANIZER, $org->id),
            'admin' => $this->user(Role::ADMIN),
            'super admin' => $this->user(Role::SUPER_ADMIN),
        ];
        foreach ($accounts as $who => $user) {
            $html = $this->menu($this->signIn($user))->assertOk()->getContent();
            preg_match_all('#href="([^"]+)"#', $html, $links);
            $this->assertSame(self::MENU_LINKS, $links[1], "{$who}: Profile / My Tickets / Order History only");
            $this->assertSame(1, substr_count($html, 'data-account-signout'), "{$who}: one sign-out");
            $this->assertDoesNotMatchRegularExpression('#/admin(?![a-z-])|/organizer|/scanner|/refund-requests|/payout-requests#', $html, "{$who}: no panel URL");
        }
        $account = $this->panelPage('/account', $accounts['customer'])->assertOk()->getContent();
        foreach (self::MENU_LINKS as $link) {
            $view = substr($link, strlen('/account#'));
            $this->assertStringContainsString('<section id="'.$view.'" class="acct-tab" data-tab="'.$view.'"', $account, "{$link} opens a view");
        }
    }

    public function test_the_menu_speaks_the_home_pages_language_and_counts_only_usable_upcoming_tickets(): void
    {
        $org = $this->organizer('Dhaka Live');
        [, , $type] = $this->publishedEvent($org);
        [$past, , $pastType] = $this->publishedEvent($org);
        $customer = $this->user(Role::CUSTOMER);
        $this->paidTicket($type, $customer);
        $this->paidTicket($type, $customer);
        [$used] = $this->paidTicket($type, $customer);
        $used->forceFill(['status' => Ticket::STATUS_CONSUMED, 'consumed_at' => now()])->save();
        $this->paidTicket($pastType, $customer);
        $past->forceFill(['starts_at' => now()->subDays(2), 'ends_at' => now()->subDays(2)->addHours(3)])->save();
        // The account's stored language is English; the menu still follows the page it is mounted into.
        $customer->forceFill(['locale' => 'en'])->save();
        $token = $this->signIn($customer);

        $bn = $this->menu($token, 'bn')->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="bn">', $bn);
        $this->assertStringContainsString('<span class="account-count" aria-hidden="true">২</span><span class="sr-only">২টি আসন্ন</span>', $bn, 'two usable tickets for events not over yet');

        $en = $this->menu($token, 'en')->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="en">', $en);
        foreach (['>Profile<', '>My tickets<', '>Order history<', '>Sign out<'] as $word) {
            $this->assertStringContainsString($word, $en);
        }
        $this->assertStringContainsString('<span class="account-count" aria-hidden="true">2</span><span class="sr-only">2 upcoming</span>', $en);
        $this->assertDoesNotMatchRegularExpression('/[\x{0980}-\x{09FF}]/u', $en, 'one page, one language');
    }

    public function test_the_menu_words_are_admin_editable_home_page_texts(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($super, 'sanctum')->putJson('/api/admin/homepage/texts', ['texts' => ['account.orders' => 'আমার অর্ডারগুলো']])->assertOk();
        $this->app['auth']->forgetGuards();
        $customer = $this->user(Role::CUSTOMER);
        $token = $this->signIn($customer);

        $this->assertStringContainsString('>আমার অর্ডারগুলো<', $this->menu($token, 'bn')->getContent());
        $this->assertStringContainsString('>Order history<', $this->menu($token, 'en')->getContent(), 'English shows the shipped English copy');
        $groups = $this->actingAs($super, 'sanctum')->getJson('/api/admin/homepage')->assertOk()->json('data.groups');
        $account = collect($groups)->firstWhere('key', 'account');
        $this->assertSame('Signed-in profile menu (header)', $account['title']);
        $this->assertSame(['account.menu_label', 'account.profile', 'account.tickets', 'account.upcoming', 'account.orders', 'account.signout'], array_column($account['fields'], 'key'));
    }

    public function test_a_plain_navigation_to_the_menu_url_goes_to_the_account_page(): void
    {
        $this->get('/account/menu')->assertRedirect(route('account.index'));
        $token = $this->signIn($this->user(Role::CUSTOMER));
        $this->withToken($token)->get('/account/menu?lang=bn')->assertRedirect(route('account.index'));
        $this->withoutToken();
    }

    // ------------------------------------------------------------------ the browser side

    public function test_the_home_script_uses_the_one_shared_sign_in_and_keeps_no_token_of_its_own(): void
    {
        $js = preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(public_path('marketplace-assets/home.js')));
        // Brief E §4: the upload panel (and its sign-in) left the home page; the header menu still uses the shared session.
        foreach (['Session.resume()', 'Session.signOut()'] as $call) {
            $this->assertStringContainsString($call, $js, "the shared session: {$call}");
        }
        $this->assertStringContainsString("a.setAttribute('href', '/account?next=%2F')", $js, '"Log in" comes back to the home page');
        $this->assertStringNotContainsString("token_name: 'homepage-artwork'", $js, 'no sign-in form on the home page any more');
        $this->assertDoesNotMatchRegularExpression('/localStorage|sessionStorage|indexedDB|crypto\.subtle/', $js, 'the token store is session.js alone');
        $this->assertDoesNotMatchRegularExpression('/[?&](access_|bearer_)?token=/i', $js, 'never a token in a URL');
        $this->assertDoesNotMatchRegularExpression('/document\.cookie\s*=\s*\'(?!tickabo_locale=)/', $js, 'no cookie except the language preference');
    }

    public function test_session_script_mounts_the_menu_on_the_home_page_only_after_sign_in(): void
    {
        if ((new ExecutableFinder)->find('node') === null) {
            $this->markTestSkipped('node not installed: session.js was not run (the server-side tests above still ran).');
        }
        $this->publishedEvent($this->organizer('Dhaka Live'));
        $customer = $this->user(Role::CUSTOMER);
        $login = $this->postJson('/api/auth/login', ['email' => $customer->email, 'password' => 'password'])->assertOk();
        $token = (string) $login->json('token');
        $this->app['auth']->forgetGuards();

        $this->withUnencryptedCookie('tickabo_locale', 'bn');
        $home = $this->get('/')->assertOk()->getContent();
        $menu = '/account/menu?lang=bn';
        $pages = [
            ['path' => '/', 'shell' => $home, 'signed' => $home], // the home page itself is the same for everyone
            ['path' => '/account', 'shell' => $this->get('/account')->getContent(), 'signed' => $this->menuOr('/account', $token)],
            ['path' => $menu, 'shell' => $this->menu(null)->getContent(), 'signed' => $this->menu($token)->getContent()],
        ];

        $p = new Process(['node', base_path('tests/Support/Panel/run-panel-session.js')]);
        $p->setInput(json_encode([
            'script' => public_path('panel-assets/session.js'),
            'api' => '/api', // the home page's tickabo-api: its sign-out goes to /api/auth/logout
            'login' => ['token' => $token, 'expires_at' => $login->json('expires_at'), 'portal' => 'customer'],
            'pages' => $pages,
            'tokenKey' => 'token:customer',
            'forbidden' => null,
        ]));
        $p->mustRun();
        $out = json_decode($p->getOutput(), true);
        $steps = collect($out['steps'])->groupBy('step');

        $first = $steps['first-visit'][0];
        $this->assertSame([null, 0, true], [$first['token'], $first['calls'], $first['empty']], 'a visitor: no request, the menu slot empty');
        $in = $steps['sign-in'][0];
        $this->assertSame(200, $in['status']);
        $this->assertContains('accountMenu', $in['filled'], 'signed in: the profile menu is mounted into the home page');
        $this->assertTrue($in['stored']);
        $this->assertFalse($in['plaintextStored']);
        $reload = $steps['reload'][0];
        $this->assertSame([200, true], [$reload['status'], $reload['sameToken']]);
        $this->assertContains('accountMenu', $reload['filled'], 'still there after a reload, no second sign-in');
        $account = collect($steps['navigate'])->firstWhere('path', '/account');
        $this->assertContains('view-account', $account['filled'], 'the same sign-in opens the account page');
        $outStep = $steps['sign-out'][0];
        $this->assertSame([true, false, true], [$outStep['revoked'], $outStep['stored'], $outStep['empty']], 'sign-out revokes, forgets and removes the menu');
        $this->assertSame([null, 0], [$steps['after-sign-out'][0]['token'], $steps['after-sign-out'][0]['calls']]);
        $rejected = $steps['rejected-token'][0];
        $this->assertSame([401, null, false, true], [$rejected['status'], $rejected['token'], $rejected['stored'], $rejected['empty']], 'a token the server refuses is dropped, no menu');

        // Brief K: exclude the /auth/me verify GET (after a shell mount answer) from the mounts.
        $mounts = array_values(array_filter($out['calls'], fn (array $c) => $c['method'] === 'GET' && ! str_contains($c['url'], '/auth/me')));
        $this->assertNotEmpty($mounts);
        foreach ($out['calls'] as $call) {
            $this->assertStringNotContainsString(explode('|', $token)[1], $call['url'], 'never a token in a URL');
            $this->assertSame('omit', $call['credentials']);
        }
        foreach ($mounts as $call) {
            $this->assertTrue($call['mount']);
        }
        $this->assertContains($menu, array_column($mounts, 'url'), 'the home page mounts from /account/menu');
        $this->assertSame([], $out['storage'], 'no Web Storage');
        $this->assertFalse($out['cookie'], 'no cookie');
    }

    /** The signed-in answer of a panel page for this token (as session.js mounts it). */
    private function menuOr(string $url, string $token): string
    {
        $this->app['auth']->forgetGuards();
        $html = $this->withHeaders(['Authorization' => 'Bearer '.$token, 'X-Tickabo-Panel' => 'mount'])->get($url)->assertOk()->getContent();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $html;
    }
}
