<?php

namespace Tests\Feature\Marketplace;

use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\GateCode;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\OrganizerApplication;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Task 25 (OD-039): the public organizer landing page at GET /organizers, with sign-up on the same page.
 * Organizer accounts are admin-approved: sign-up creates a Customer, and nothing in this task can grant a role.
 */
class OrganizerLandingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Brief K: English is the public default; this suite asserts the English rendering
        // (lane 4 organizers EN + lane 5 translations, EN default).
    }

    private const PASSWORD = 'Dhaka-Concert-2026';

    /** The same owner rule and patterns as HomePageTest: organizer pricing terms never reach a public page. */
    private const FORBIDDEN_PATTERNS = [
        '/commission/iu',
        '/\bfees?\b/iu',
        '/কমিশন/u',
        '/(?<![\x{0980}-\x{09FF}])ফি(?![\x{0980}-\x{09FF}])/u',   // the word ফি, not syllables inside other words
        '/সার্ভিস চার্জ|প্ল্যাটফর্ম চার্জ|চার্জ/u',
        '/(?:10|১০)\s?(?:%|percent|শতাংশ|ভাগ)/iu',
    ];

    /** This page states no price, share or amount of any kind, so no percent or taka sign belongs in its text or script. */
    private const FORBIDDEN_IN_TEXT = ['%', '৳', 'শতাংশ', 'BDT', 'Tk'];

    private const PAGE_ASSETS = ['organizers.css', 'organizers.js'];

    private function page(): string
    {
        return $this->get('/organizers')->assertOk()->getContent();
    }

    private function dom(string $html): DOMXPath
    {
        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);

        return new DOMXPath($doc);
    }

    private function signupForm(DOMXPath $xp): DOMElement
    {
        $forms = $xp->query('//form');
        $this->assertSame(1, $forms->length, 'the page has exactly one form');

        return $forms->item(0);
    }

    /** @return array<string, string> every data-* attribute of the sign-up form, as the browser gives it to the script */
    private function formData(DOMElement $form): array
    {
        $data = [];
        foreach ($form->attributes as $attr) {
            if (str_starts_with($attr->name, 'data-')) {
                $data[$attr->name] = $attr->value;
            }
        }

        return $data;
    }

    /** Runs the page's real script (organizers.js) with the form filled in, answering its request with $response. */
    private function submitThroughThePage(array $form, array $values, ?array $response): array
    {
        if ((new ExecutableFinder)->find('node') === null) {
            $this->markTestSkipped('Node.js is needed to run the page script; the API half of sign-up is covered without it.');
        }
        $p = new Process(['node', base_path('tests/Support/Organizers/signup-harness.js')]);
        $p->setInput(json_encode(['form' => $form, 'values' => $values, 'response' => $response], JSON_THROW_ON_ERROR));
        $p->mustRun();

        return json_decode($p->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function roleKeys(User $user): array
    {
        return UserRoleAssignment::query()->where('user_id', $user->id)->with('role')->get()->map(fn ($a) => $a->role->key)->all();
    }

    public function test_landing_page_explains_why_tickabo_and_what_an_organizer_gets(): void
    {
        $response = $this->get('/organizers');

        $response->assertOk();
        $this->assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
        $response->assertSee('<html lang="en">', false)->assertSee('Tickabo: for event organizers');

        // Why Tickabo: offline gate scanning with first-scan-wins, gate-code staff onboarding, PDF passes, themes, email.
        $response->assertSee('id="why"', false)->assertSeeInOrder([
            'Scanning works without internet',
            'the scan submitted first counts',
            'The first scan gets in',
            'Gate staff with one code',
            'Tickets go by email, with a PDF pass',
            "Your event’s look on the ticket",
        ]);

        // What an organizer gets: events, ticket types and inventory, gate codes, scan history, payout on request.
        $response->assertSee('id="facilities"', false)->assertSeeInOrder([
            'Create the event',
            'Ticket types and quantities',
            'Gate codes for staff',
            'Scan history',
            'Withdraw on request',
        ]);
        // Payout is manual: the admin sends the money and updates the request. No minimum amount is stated.
        $response->assertSee('A Tickabo admin sends the money and updates the request status')
            ->assertSee('The work is done by hand, not automatically');
        foreach (['সর্বনিম্ন', 'ন্যূনতম', 'কমপক্ষে ৳', 'minimum'] as $minimum) {
            $response->assertDontSee($minimum);
        }
        // The page says up front that the working pages open only after sign-up and approval.
        $response->assertSee('open after sign-up and admin approval');
    }

    public function test_no_commission_or_price_for_tickabo_on_the_page_or_in_its_assets(): void
    {
        $sources = ['GET /organizers' => $this->page()];
        foreach (self::PAGE_ASSETS as $asset) {
            $sources[$asset] = (string) file_get_contents(public_path('marketplace-assets/'.$asset));
        }
        $sources['design-system/pages/organizers.md'] = (string) file_get_contents(base_path('design-system/pages/organizers.md'));

        foreach ($sources as $where => $text) {
            foreach (self::FORBIDDEN_PATTERNS as $pattern) {
                $this->assertDoesNotMatchRegularExpression($pattern, $text, "Pricing term {$pattern} found in {$where}");
            }
            if (! str_ends_with($where, '.css')) { // in a stylesheet a percent sign is a length, not a price
                foreach (self::FORBIDDEN_IN_TEXT as $needle) {
                    $this->assertStringNotContainsString($needle, $text, "\"{$needle}\" found in {$where}");
                }
            }
        }
        // The configured platform share itself never appears as a number in the page.
        $this->assertNotNull(config('tickabo.payments.platform_fee_percent'));
        $this->assertDoesNotMatchRegularExpression('/\bplatform|প্ল্যাটফর্ম/iu', $sources['GET /organizers']);
    }

    public function test_page_is_a_cookie_free_shell_with_strict_headers_and_only_its_own_assets(): void
    {
        $response = $this->get('/organizers')->assertOk();

        $this->assertEmpty($response->headers->getCookies(), 'the landing page sets no cookies');
        $csp = (string) $response->headers->get('Content-Security-Policy');
        foreach (["script-src 'self'", "style-src 'self'", "connect-src 'self'", "form-action 'none'", "frame-ancestors 'none'"] as $directive) {
            $this->assertStringContainsString($directive, $csp);
        }
        $this->assertStringNotContainsString('unsafe-inline', $csp);
        $response->assertHeader('X-Frame-Options', 'DENY')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Referrer-Policy', 'no-referrer');

        $html = $response->getContent();
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, 'no inline scripts (CSP)');
        $this->assertDoesNotMatchRegularExpression('#<style|\sstyle=#i', $html, 'no inline styles (CSP)');
        $this->assertDoesNotMatchRegularExpression('#https?://#', $html, 'no absolute or external URLs');
        $this->assertStringContainsString('/marketplace-assets/organizers.css?v=', $html);
        $this->assertStringContainsString('/marketplace-assets/organizers.js?v=', $html);

        $js = (string) file_get_contents(public_path('marketplace-assets/organizers.js'));
        foreach (['localStorage', 'sessionStorage', 'document.cookie', 'indexedDB'] as $store) {
            $this->assertStringNotContainsString($store, $js, "organizers.js must not use {$store}");
        }
        $this->assertDoesNotMatchRegularExpression('#console\.(log|info|debug)#', $js, 'organizers.js must not log');
        $this->assertDoesNotMatchRegularExpression('#https?://#', $js, 'organizers.js must not call any external host');
        // No secret or key of any kind is rendered into the page.
        foreach (['app key' => config('app.key'), 'payment secret' => config('tickabo.payments.simulated.secret'), 'QR secret' => config('tickabo.tickets.qr_secret')] as $label => $secret) {
            $this->assertNotEmpty($secret);
            $this->assertStringNotContainsString((string) $secret, $html, "{$label} leaked into the landing page");
        }
    }

    public function test_home_page_links_to_the_landing_page(): void
    {
        $xp = $this->dom($this->get('/')->assertOk()->getContent());

        $this->assertGreaterThanOrEqual(1, $xp->query('//section[@id="organizer"]//a[@href="/organizers"]')->length);
    }

    public function test_signup_form_asks_only_for_name_email_and_password_and_posts_to_the_registration_api(): void
    {
        $xp = $this->dom($this->page());
        $form = $this->signupForm($xp);

        $this->assertSame('/api/auth/register', $form->getAttribute('data-endpoint'));
        $this->assertSame(route('auth.register', [], false), $form->getAttribute('data-endpoint'));
        $this->assertSame('post', strtolower($form->getAttribute('method')), 'never GET: a native submit must not put the password in a URL');

        $named = [];
        foreach ($xp->query('.//*[@name]', $form) as $control) {
            $named[] = $control->getAttribute('name');
        }
        sort($named);
        $this->assertSame(['email', 'name', 'password'], $named, 'the form has exactly the three fields the API reads');
        $this->assertSame('password', $xp->query('.//input[@name="password"]', $form)->item(0)->getAttribute('type'));
        $this->assertSame('new-password', $xp->query('.//input[@name="password"]', $form)->item(0)->getAttribute('autocomplete'));

        // No role picker of any shape, anywhere on the page.
        $this->assertSame(0, $xp->query('//select | //input[@type="radio"] | //input[@type="hidden"]')->length);
        foreach ($xp->query('//*[@name or @id]') as $node) {
            $this->assertDoesNotMatchRegularExpression('/role|organi[sz]er_id|scope|permission/i', $node->getAttribute('name').' '.$node->getAttribute('id'));
        }
        // The script builds its request body in one place, from those three fields plus the organizer-signup flag.
        $js = (string) file_get_contents(public_path('marketplace-assets/organizers.js'));
        $this->assertStringContainsString('return { name: inputs.name.value.trim(), email: inputs.email.value.trim(), password: inputs.password.value, organizer_signup: true };', $js);
        $this->assertSame(1, substr_count($js, 'JSON.stringify('));
        $this->assertDoesNotMatchRegularExpression('/\brole\b\s*:|organizer_id|scope_type|permissions/i', $js);
    }

    public function test_signup_through_the_page_creates_a_customer_and_files_a_pending_application_and_shows_awaiting_admin_approval(): void
    {
        $organizersBefore = Organizer::query()->count();
        $xp = $this->dom($this->page());
        $form = $this->formData($this->signupForm($xp));
        $values = ['name' => '  Rafi Ahmed ', 'email' => ' Rafi.Organizer@Example.COM ', 'password' => self::PASSWORD];

        // 1. What the page's own script sends when the visitor presses "সাইন আপ করুন".
        $sent = $this->submitThroughThePage($form, $values, ['status' => 201, 'json' => []]);
        $this->assertCount(1, $sent['requests']);
        $request = $sent['requests'][0];
        $this->assertSame('/api/auth/register', $request['url']);
        $this->assertSame('POST', $request['method']);
        $this->assertSame('omit', $request['credentials']);
        $this->assertSame(['name' => 'Rafi Ahmed', 'email' => 'Rafi.Organizer@Example.COM', 'password' => self::PASSWORD, 'organizer_signup' => true], $request['body']);

        // 2. The real registration API, given exactly that request.
        $api = $this->postJson($request['url'], $request['body'])->assertCreated();
        $user = User::query()->where('email', 'rafi.organizer@example.com')->firstOrFail();
        $this->assertSame([Role::CUSTOMER], $this->roleKeys($user), 'sign-up through the page creates a Customer and nothing else');
        $api->assertJsonPath('data.roles', [['role' => 'customer', 'scope_type' => null, 'scope_id' => null]])
            ->assertJsonPath('data.organizer_memberships', []);
        $this->assertSame($organizersBefore, Organizer::query()->count(), 'sign-up never creates an organizer');
        // The request reaches the admin: a pending organizer application exists for the new account,
        // with no ID proof attached yet — the applicant attaches it on /organizer-application.
        $app = OrganizerApplication::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame(OrganizerApplication::STATUS_PENDING, $app->status);
        $this->assertSame(OrganizerApplication::DOCUMENT_TYPE_NOT_SUBMITTED, $app->document_type);
        $this->assertNull($app->document_path);
        // Enough for an admin to find the account: the user row and the audit entry, as for any registration.
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.register', 'result' => 'success', 'actor_user_id' => $user->id, 'resource_id' => $user->id]);

        // 3. What the page shows when it receives that real answer.
        $shown = $this->submitThroughThePage($form, $values, ['status' => $api->status(), 'json' => $api->json()]);
        $this->assertTrue($shown['form_hidden'], 'the form is replaced');
        $this->assertFalse($shown['done_hidden'], 'the "awaiting admin approval" panel is shown');
        $this->assertSame('rafi.organizer@example.com', $shown['done_email']);
        $this->assertSame('', $shown['password_value'], 'the password is cleared from the form');
        $this->assertSame('', $shown['summary']);

        // The panel the script reveals says plainly: organizer application filed, admin approves, no organizer features until then.
        $panel = $xp->query('//*[@data-signup-done]')->item(0);
        $this->assertTrue($panel->hasAttribute('hidden'), 'the panel is hidden until sign-up succeeds');
        $text = preg_replace('/\s+/u', ' ', $panel->textContent);
        foreach ([
            'Application submitted',
            'your organizer application has been submitted',
            'Waiting for admin approval',
            'An admin will approve the organizer role',
            'Until approval, no organizer facility stays on',
            'To see your application status and submit ID proof, go to the application page',
        ] as $line) {
            $this->assertStringContainsString($line, $text);
        }
        // Owner rule (2026-11-30, updated 2026-12-09): after sign-up a new page opens and the next step lives
        // on that new page — never embedded mid-sign-up-page. The one next step offered is the applicant's
        // own application page (/organizer-application: status + ID proof), not the customer account page.
        $links = $xp->query('.//a', $panel);
        $this->assertSame(1, $links->length, 'exactly one next step: the application page');
        $this->assertSame('/organizer-application', $links->item(0)->getAttribute('href'));
        $this->assertStringContainsString('View my application', $links->item(0)->textContent);
        $this->assertSame(0, $xp->query('.//button | .//form', $panel)->length, 'no organizer action is offered before approval');
    }

    public function test_a_refused_or_failed_signup_keeps_the_form_and_never_shows_the_approval_message(): void
    {
        $form = $this->formData($this->signupForm($this->dom($this->page())));
        $values = ['name' => 'Nadia Islam', 'email' => 'nadia@example.com', 'password' => self::PASSWORD];
        $this->postJson('/api/auth/register', $values)->assertCreated();

        // Same email again: the API names the duplicate plainly, and the page shows that
        // message (Brief H item H-I2) without confirming anything else about the account.
        $refused = $this->postJson('/api/auth/register', $values)->assertStatus(422);
        $this->assertSame('This email is already registered — sign in or reset your password.', $refused->json('message'));
        $shown = $this->submitThroughThePage($form, $values, ['status' => 422, 'json' => $refused->json()]);
        $this->assertFalse($shown['form_hidden']);
        $this->assertTrue($shown['done_hidden']);
        $this->assertSame($refused->json('message'), $shown['summary']);
        $this->assertStringContainsString('An account has already been opened with this email', $form['data-msg-refused'], 'fallback wording: the email is already registered');

        // A password the API rejects is caught in the page first, and nothing is sent.
        $weak = $this->submitThroughThePage($form, ['password' => 'alllowercase12345'] + $values, ['status' => 201, 'json' => []]);
        $this->assertSame([], $weak['requests']);
        $this->assertSame(['password' => $form['data-msg-password']], $weak['field_errors']);
        $this->assertTrue($weak['done_hidden']);

        // Rate limited, a server error, no network: the form stays, each with its own message.
        foreach ([[['status' => 429, 'json' => ['retry_after' => 37]], str_replace('{n}', '37', $form['data-msg-throttled'])],
            [['status' => 500, 'json' => []], $form['data-msg-server']],
            [null, $form['data-msg-network']]] as [$response, $message]) {
            $shown = $this->submitThroughThePage($form, ['email' => 'someone.else@example.com'] + $values, $response);
            $this->assertSame($message, $shown['summary']);
            $this->assertFalse($shown['form_hidden']);
            $this->assertTrue($shown['done_hidden']);
        }
        $this->assertSame(1, User::query()->count());
    }

    public function test_password_hint_on_the_page_matches_the_registration_rule(): void
    {
        $xp = $this->dom($this->page());
        $hint = $xp->query('//*[@id="su-password-hint"]')->item(0)->textContent;
        $this->assertStringContainsString('At least 12 characters', $hint);

        $base = ['name' => 'Rule Check', 'email' => 'rule@example.com'];
        $this->postJson('/api/auth/register', $base + ['password' => 'Abcdefghij1'])->assertStatus(422)->assertJsonValidationErrors('password');  // 11
        $this->postJson('/api/auth/register', $base + ['password' => 'abcdefghijk1'])->assertStatus(422)->assertJsonValidationErrors('password'); // no upper case
        $this->postJson('/api/auth/register', $base + ['password' => 'Abcdefghijkl'])->assertStatus(422)->assertJsonValidationErrors('password'); // no number
        $this->postJson('/api/auth/register', $base + ['password' => 'Abcdefghijk1'])->assertCreated();                                         // 12
    }

    public function test_no_request_path_in_this_task_can_create_or_grant_the_organizer_role(): void
    {
        $org = $this->organizer('Existing Org');
        $organizerRoleId = Role::idFor(Role::ORGANIZER);

        // 1. The only route this task adds is a read: GET /organizers. Every write to it is refused.
        $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => $r->uri() === 'organizers');
        $this->assertSame([['GET', 'HEAD']], $routes->map(fn ($r) => $r->methods())->values()->all());
        foreach (['post', 'put', 'patch', 'delete'] as $method) {
            $this->{$method}('/organizers', ['name' => 'X', 'email' => 'x@example.com', 'password' => self::PASSWORD, 'role' => 'organizer'])->assertStatus(405);
        }
        // Query parameters change nothing and write nothing.
        $this->get('/organizers?role=organizer&organizer_id='.$org->id.'&approve=1')->assertOk()->assertDontSee($org->id);
        $this->assertSame(0, User::query()->count());

        // 2. The registration API ignores every way of asking for the role (unchanged behaviour, asserted for this flow).
        $res = $this->postJson('/api/auth/register', [
            'name' => 'Eager Organizer', 'email' => 'eager@example.com', 'password' => self::PASSWORD,
            'role' => 'organizer', 'roles' => ['organizer'], 'role_id' => $organizerRoleId, 'organizer_id' => $org->id,
            'scope_type' => 'organizer', 'scope_id' => $org->id, 'organizer' => ['name' => 'My Org'], 'organization' => 'My Org',
            'is_organizer' => true, 'account_type' => 'organizer', 'permissions' => ['events.create'],
        ])->assertCreated();
        $user = User::query()->where('email', 'eager@example.com')->firstOrFail();
        $this->assertSame([Role::CUSTOMER], $this->roleKeys($user));
        $res->assertJsonPath('data.organizer_memberships', []);
        $this->assertSame(1, Organizer::query()->count(), 'no organizer was created from the request body');

        // 3. The new account cannot grant itself the role with the token sign-up returned.
        $headers = ['Authorization' => 'Bearer '.$res->json('token')];
        $this->app->forgetScopedInstances();
        $this->postJson("/api/admin/users/{$user->id}/roles", ['action' => 'assign', 'role' => 'organizer', 'organizer_id' => $org->id], $headers)->assertForbidden();
        $this->app->forgetScopedInstances();
        $this->getJson('/api/admin/users', $headers)->assertForbidden();

        $this->assertSame([Role::CUSTOMER], $this->roleKeys($user));
        $this->assertSame(0, UserRoleAssignment::query()->where('role_id', $organizerRoleId)->count(), 'nobody holds the organizer role');
        // Brief E §5: the sign-up token is a customer-portal token, so the admin API refuses it before the role check.
        $this->assertDatabaseHas('audit_logs', ['action' => 'portal.denied', 'result' => 'denied', 'actor_user_id' => $user->id]);
    }

    public function test_organizer_working_options_are_not_reachable_before_admin_approval(): void
    {
        $org = $this->organizer('Dhaka Events');
        [$event, $gate] = $this->publishedEvent($org);

        // 1. The public page offers no way in: its only links are its own sections, its own assets,
        // the home page, and the applicant's own application page (owner rule 2026-11-30, updated
        // 2026-12-09: the done panel links to /organizer-application — status + ID proof, not a
        // working organizer page and not the customer account page).
        $html = $this->page();
        $xp = $this->dom($html);
        $targets = [];
        foreach ($xp->query('//*[@href or @src or @action or @formaction]') as $node) {
            foreach (['href', 'src', 'action', 'formaction'] as $attr) {
                if ($node->hasAttribute($attr)) {
                    $targets[] = $node->getAttribute($attr);
                }
            }
        }
        $this->assertNotEmpty($targets);
        foreach ($targets as $target) {
            $this->assertMatchesRegularExpression('@^(/|/account|/organizer-application|/login|/locale/(en|bn)\?next=[^ ]+|#main|#why|#facilities|#signup|/marketplace-assets/[A-Za-z0-9./-]+(\?v=[0-9a-f]{16})?|/theme\.css\?v=[0-9a-f]+|/css/tickabo-brand\.css\?v=[0-9a-f]{16})$@', $target, "unexpected link target {$target}");
        }
        $js = (string) file_get_contents(public_path('marketplace-assets/organizers.js'));
        foreach (['/organizer/', 'api/organizer', '/scanner', 'gate-code', 'ticket-type', 'payout', '/admin'] as $surface) {
            $this->assertStringNotContainsString($surface, $html, "the page must not point at {$surface}");
            $this->assertStringNotContainsString($surface, $js, "organizers.js must not point at {$surface}");
        }
        $this->assertSame(1, $xp->query('//form')->length);
        // Owner rule (2026-11-30, updated 2026-12-09): the done panel's /organizer-application link is the
        // post-signup next step, not a facility description — it is excluded from this count by ancestor.
        // Brief F point 10b: the duplicate-email next-step panel (data-signup-existing) links to the same
        // application page and is excluded the same way.
        $this->assertSame(0, $xp->query('//main//a[not(starts-with(@href, "#")) and not(ancestor::*[@data-signup-done] or ancestor::*[@data-signup-existing])]')->length, 'the facility descriptions carry no links');

        // 2. A visitor who has just signed up is a Customer: the working endpoints refuse them and nothing is written.
        $res = $this->postJson('/api/auth/register', ['name' => 'Rafi Ahmed', 'email' => 'rafi@example.com', 'password' => self::PASSWORD])->assertCreated();
        $headers = ['Authorization' => 'Bearer '.$res->json('token')];
        $newEvent = ['organizer_id' => $org->id, 'title' => 'My First Event', 'venue' => 'Dhaka',
            'starts_at' => now()->addDays(20)->toIso8601String(), 'ends_at' => now()->addDays(20)->addHours(4)->toIso8601String()];
        $refused = [
            ['POST', '/api/organizer/events', $newEvent, [403]],                                                                 // create event
            ['POST', "/api/organizer/events/{$event->id}/ticket-types", ['name' => 'VIP', 'price_minor' => 100000, 'total_quantity' => 10], [403, 404]], // ticket types
            ['GET', "/api/organizer/events/{$event->id}/inventory", [], [403]],                                                  // inventory
            ['POST', "/api/organizer/events/{$event->id}/gate-codes", ['gate_id' => $gate->id], [403]],                          // gate code
            ['GET', "/api/organizer/events/{$event->id}/gate-codes", [], [403]],
            ['GET', "/api/organizer/events/{$event->id}/scans", [], [403]],                                                      // scan history
            ['GET', '/api/organizer/history', [], [403]],
            ['GET', '/api/organizer/history/scan-summary', [], [403]],
            ['GET', '/organizer/history.csv', [], [403]],
            ['GET', '/api/organizer/orders', [], [403]],
            ['POST', '/api/organizer/payout-requests', ['amount_minor' => 500000, 'method' => 'bKash'], [403]], // payout (Task 13)
            ['GET', '/api/organizer/payout-requests', [], [403]],                                                  // payout list
            ['GET', '/api/admin/payout-requests', [], [403]],                                                      // payout admin list
        ];
        foreach ($refused as [$method, $uri, $body, $statuses]) {
            $this->app->forgetScopedInstances();
            $status = $this->json($method, $uri, $body, $headers)->status();
            $this->assertContains($status, $statuses, "{$method} {$uri} answered {$status} for a just-registered customer");
        }
        $this->app->forgetScopedInstances();
        // Brief E §5: the sign-up token is a customer-portal token; the organizer API refuses it outright.
        $this->getJson('/api/organizer/events', $headers)->assertForbidden();
        $this->assertSame(1, Event::query()->count());
        $this->assertSame(0, GateCode::query()->count());
        // Payout (Task 13): the endpoints exist now, and the unapproved customer is refused by them like the rest above.

        // 3. Approval is the existing admin action. The admin finds the account by its email and grants the role;
        //    only then do the working endpoints open.
        $admin = $this->user(Role::SUPER_ADMIN);
        $this->app->forgetScopedInstances();
        $found = $this->actingAs($admin, 'sanctum')->getJson('/api/admin/users?q=rafi@example.com')->assertOk()->json('data');
        $this->assertCount(1, $found);
        $this->assertSame([['role' => 'customer', 'scope_type' => null, 'scope_id' => null]], $found[0]['roles']);
        $this->app->forgetScopedInstances();
        $this->actingAs($admin, 'sanctum')->postJson("/api/admin/users/{$found[0]['id']}/roles", ['action' => 'assign', 'role' => 'organizer', 'organizer_id' => $org->id])
            ->assertOk()->assertJson(['outcome' => 'assigned']);

        $this->app->forgetScopedInstances();
        $approved = User::query()->findOrFail($found[0]['id']);
        $this->actingAs($approved, 'sanctum')->postJson('/api/organizer/events', $newEvent)->assertCreated();
    }
}
