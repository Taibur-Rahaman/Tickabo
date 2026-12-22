<?php

namespace Tests\Feature\BriefK;

use App\Modules\Identity\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief K lane 2 (2026-12-19): login/session fixes + unified login (owner add-on).
 *  - session.js / login scripts are versioned, so the immutable one-year .htaccess cache
 *    cannot pin a browser to an old copy (the Brief J Studio fix never reached live Chrome).
 *  - session.js refreshes a sign-in with under half its life left (same portal, via
 *    POST /api/auth/portal) and never deletes a sign-in on a shell mount answer alone
 *    (behaviour covered by the node harness in PanelLoginShellTest).
 *  - ONE unified login for customer/organizer/admin: role detected after sign-in, landing
 *    on the correct panel, other portals seeded so Studio/panels share the sign-in.
 *    Old /admin/login redirects to it; no Admin/Organizer Login link on customer pages.
 *  - Scanner: TICKABO splash with a loading bar, formal আপনি wording, status-light legend,
 *    EN-default sign-in shell with বাংলা toggle, nothing but sign-in before login.
 */
class LoginSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_and_session_scripts_are_versioned_against_the_immutable_cache(): void
    {
        $login = $this->get('/login')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#/panel-assets/session\.js\?v=[0-9a-f]{16}#', $login);
        $this->assertMatchesRegularExpression('#/panel-assets/unified-login\.js\?v=[0-9a-f]{16}#', $login);

        $home = $this->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#/panel-assets/session\.js\?v=[0-9a-f]{16}#', $home, 'homepage session script versioned too');
    }

    public function test_unified_login_page_one_form_labels_show_password_forgot_and_toggle(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '<form'), 'one form for every role');
        $this->assertStringContainsString('Welcome back', $html);
        $this->assertStringContainsString('Sign in to continue to Tickabo.', $html); // login-design-spec skin
        $this->assertStringContainsString('for="loginEmail"', $html);
        $this->assertStringContainsString('for="loginPassword"', $html);
        $this->assertStringContainsString('autocomplete="username"', $html);
        $this->assertStringContainsString('autocomplete="current-password"', $html);
        $this->assertStringContainsString('id="showPasswordBtn"', $html);
        $this->assertStringContainsString('Forgot password?', $html);
        $this->assertStringContainsString('href="/locale/bn?next=/login"', $html, 'EN default, বাংলা toggle present');
        $this->assertStringNotContainsString('/admin', $html, 'no admin address on the frontend page');

        $js = file_get_contents(public_path('panel-assets/unified-login.js'));
        $this->assertStringContainsString('portal: activeTab', $js, 'Brief M: the selected tab is the portal');
        $this->assertStringContainsString('Wrong email or password.', $js);
        $this->assertStringNotContainsString('/admin', $js, 'nor in its script');
    }

    public function test_each_role_signs_in_via_unified_and_lands_on_the_correct_panel(): void
    {
        $org = $this->organizer();
        $cases = [
            [$this->user(Role::CUSTOMER), 'customer', '/account', ['customer']],
            [$this->user(Role::ORGANIZER, $org->id), 'organizer', '/organizer', ['organizer', 'customer']],
            [$this->user(Role::ADMIN), 'admin', '/admin', ['admin', 'customer']],
            [$this->user(Role::SUPER_ADMIN), 'admin', '/admin', ['admin', 'customer']],
        ];
        foreach ($cases as [$user, $portal, $home, $portals]) {
            $this->app['auth']->forgetGuards();
            $this->postJson('/api/auth/login', [
                'email' => $user->email, 'password' => 'password', 'portal' => 'unified', 'token_name' => 'unified-login',
            ])->assertOk()
                ->assertJsonPath('portal', $portal)
                ->assertJsonPath('home', $home)
                ->assertJsonPath('portals', $portals);
        }

        // Multi-role owner: lands on admin, and organizer+customer are seeded from the same sign-in
        // (Studio is an organizer-portal page, so it opens on this session).
        $owner = $this->user(Role::SUPER_ADMIN);
        \App\Modules\Identity\Models\UserRoleAssignment::create([
            'user_id' => $owner->id, 'role_id' => Role::idFor(Role::ORGANIZER),
            'scope_type' => \App\Modules\Identity\Models\UserRoleAssignment::SCOPE_ORGANIZER, 'scope_id' => $org->id,
        ]);
        $this->app['auth']->forgetGuards();
        $login = $this->postJson('/api/auth/login', [
            'email' => $owner->email, 'password' => 'password', 'portal' => 'unified',
        ])->assertOk()->assertJsonPath('portal', 'admin')->assertJsonPath('home', '/admin')
            ->assertJsonPath('portals', ['admin', 'organizer', 'customer']);
        $this->app['auth']->forgetGuards();
        $this->withToken($login->json('token'))->postJson('/api/auth/portal', ['portal' => 'organizer'])
            ->assertOk()->assertJsonPath('portal', 'organizer')->assertJsonPath('home', '/organizer');
        $this->withoutToken();
    }

    public function test_old_admin_sign_in_redirects_to_unified_login(): void
    {
        $this->get('/admin/login')->assertRedirect('/login');
        $this->get('/admin/login?next=/admin/payment-gateways')
            ->assertRedirect('/login?next='.urlencode('/admin/payment-gateways'));
        // An unsafe next is dropped, never carried into an open redirect.
        $this->get('/admin/login?next=https://evil.example')->assertRedirect('/login');
        $this->assertSame('admin/login', \Illuminate\Support\Facades\Route::getRoutes()->getByName('admin.login.page')->uri(), 'route name kept');
        $this->assertSame('login', \Illuminate\Support\Facades\Route::getRoutes()->getByName('portal.login.page')->uri(), 'route name kept');
    }

    public function test_no_admin_organizer_login_link_on_customer_pages(): void
    {
        [$event] = $this->publishedEvent();
        foreach (['/', '/events', '/events/'.$event->public_code, '/events/'.$event->public_code.'/checkout'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('Admin / Organizer Login', $html, $url);
            $this->assertStringNotContainsString('side=organizer', $html, $url);
            $this->assertStringNotContainsString('/admin', $html, 'no admin address on '.$url);
        }
        $home = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('href="/login"', $home, 'the unified Log in is there instead');
    }

    public function test_same_portal_refresh_issues_a_fresh_token_and_wrong_portal_stays_refused(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $organizer = $this->user(Role::ORGANIZER, $this->organizer()->id);
        $customer = $this->user(Role::CUSTOMER);

        foreach ([[$admin, 'admin'], [$organizer, 'organizer'], [$customer, 'customer']] as [$user, $portal]) {
            $this->app['auth']->forgetGuards();
            $token = $this->postJson('/api/auth/login', [
                'email' => $user->email, 'password' => 'password', 'portal' => $portal === 'customer' ? null : $portal,
            ])->assertOk()->json('token');

            // The sliding refresh session.js performs: same portal, fresh token back.
            $this->app['auth']->forgetGuards();
            $refreshed = $this->withToken($token)->postJson('/api/auth/portal', [
                'portal' => $portal, 'token_name' => 'session-refresh',
            ])->assertOk()->assertJsonPath('portal', $portal)->json('token');
            $this->assertNotSame($token, $refreshed);
            $this->withoutToken();
        }

        // Brief E separation is untouched: an organizer token cannot refresh into admin.
        $this->app['auth']->forgetGuards();
        $orgToken = $this->postJson('/api/auth/login', [
            'email' => $organizer->email, 'password' => 'password', 'portal' => 'organizer',
        ])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($orgToken)->postJson('/api/auth/portal', ['portal' => 'admin'])
            ->assertForbidden()->assertJsonMissingPath('token');
        $this->withoutToken();
    }

    public function test_wrong_password_is_refused_with_no_token_for_every_portal(): void
    {
        $admin = $this->user(Role::SUPER_ADMIN);
        $organizer = $this->user(Role::ORGANIZER, $this->organizer()->id);
        $customer = $this->user(Role::CUSTOMER);

        foreach ([[$admin, 'admin'], [$organizer, 'organizer'], [$customer, null], [$admin, 'unified']] as [$user, $portal]) {
            $this->app['auth']->forgetGuards();
            $this->postJson('/api/auth/login', array_filter([
                'email' => $user->email, 'password' => 'wrong-password', 'portal' => $portal,
            ]))->assertUnauthorized()->assertJsonMissingPath('token');
        }
    }

    public function test_scanner_splash_legend_formal_wording_and_en_default_shell(): void
    {
        $html = $this->withUnencryptedCookie('tickabo_staff_shell', '1')->get('/scanner')->assertOk()->getContent();

        // TICKABO, not TICKABOO; a loading bar so the splash never looks stuck.
        $this->assertStringNotContainsString('<span>O</span><span>O</span>', $html);
        $this->assertStringContainsString('flash-progress', $html);

        // EN default shell with বাংলা toggle, legend for the status light, labeled fields.
        $this->assertStringContainsString('<html lang="en">', $html);
        $this->assertStringContainsString('href="/locale/bn?next=/scanner"', $html);
        $this->assertStringContainsString('Red: action needed', $html);
        $this->assertStringContainsString('Green: ready', $html);
        $this->assertStringContainsString('for="loginEmail"', $html);
        $this->assertStringContainsString('Staff email', $html);

        // Still sign-in only before login: no scan UI in the anonymous shell.
        $this->assertStringNotContainsString('id="view-scan"', $html);
        $this->assertStringNotContainsString('id="manualInput"', $html);

        // Formal আপনি wording throughout the scanner script and app shell; no informal তুমি/করো.
        foreach ([public_path('scanner-assets/app.js'), resource_path('views/scanner-app.blade.php')] as $file) {
            $src = file_get_contents($file);
            foreach (['তুমি', 'তোমার', 'তোমাকে', 'করো', 'আটকে আছো'] as $informal) {
                $this->assertStringNotContainsString($informal, $src, basename($file)." still says {$informal}");
            }
        }
        $js = file_get_contents(public_path('scanner-assets/app.js'));
        $this->assertStringContainsString('const fresh = Promise.allSettled([loadAssignments(), pollConnect()]);', $js,
            'enterApp defines fresh (it used to throw a ReferenceError on every sign-in)');
        $this->assertStringContainsString('const SPLASH_MS = 350;', $js);
    }

    public function test_admin_dashboard_title_and_labels(): void
    {
        // The dashboard shell signed out IS a sign-in page; its title no longer says "dashboard".
        $dash = $this->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('<title>Tickabo · Admin</title>', $dash);
        $this->assertStringContainsString('for="loginEmail"', $dash);
        $this->assertStringContainsString('Admin email', $dash);
    }
}
