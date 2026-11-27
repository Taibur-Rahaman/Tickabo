<?php

namespace Tests\Feature;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * OD-040: the organizer dashboard SAMPLE (GET /organizer) — shell + own events list only.
 *
 * The shell is a public page with no data in it, so the server-side checks here are about the shell (headers, no
 * session, no data, no links) and about the API it reads (own-events scope, 401 without a token). What the page does
 * after sign-in is decided by its script, so those checks run the shipped script in Node against a fake DOM
 * (tests/Support/Dashboard/run-organizer-dashboard.js), fed with this test's real API responses. Without Node those
 * parts are reported incomplete, as in TicketThemeTest; everything before them still runs.
 */
class OrganizerDashboardTest extends TestCase
{
    use RefreshDatabase;

    private const PLANNED = ['Ticket types', 'Gates', 'Gate codes', 'Staff', 'Orders', 'Scans', 'Ticket themes', 'Per-event gateways'];

    /** The only API calls the page may make. */
    private const PAGE_CALLS = ['/auth/login', '/auth/logout', '/auth/me', '/organizer/events'];

    private User $hostA;

    private User $hostB;

    private Event $eventA;

    private Event $eventB;

    private string $orgA;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->eventA] = $this->publishedEvent($a = $this->organizer('Alpha Hosts'));
        [$this->eventB] = $this->publishedEvent($b = $this->organizer('Bravo Hosts'));
        $this->eventA->forceFill(['title' => 'Alpha Night', 'venue' => 'Alpha Hall'])->save();
        $this->eventB->forceFill(['title' => 'Bravo Fest', 'venue' => 'Bravo Field'])->save();
        $this->orgA = $a->id;
        $this->hostA = $this->user(Role::ORGANIZER, $a->id);
        $this->hostB = $this->user(Role::ORGANIZER, $b->id);
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u, 'sanctum');
    }

    private function shell(): string
    {
        return $this->get('/organizer')->assertOk()->getContent();
    }

    private function script(): string
    {
        return file_get_contents(public_path('organizer-assets/organizer-dashboard.js'));
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    /** The API answers the page would get for this account, taken from the real API. */
    private function responsesFor(User $u, ?array $events = null): array
    {
        $me = $this->as($u)->getJson('/api/auth/me');
        $list = $this->as($u)->getJson('/api/organizer/events');

        return [
            'POST /auth/login' => ['status' => 200, 'body' => ['token' => 'test-token-not-real']],
            'GET /auth/me' => ['status' => $me->status(), 'body' => $me->json()],
            'GET /organizer/events' => ['status' => $list->status(), 'body' => $events !== null ? ['data' => $events] : $list->json()],
            'POST /auth/logout' => ['status' => 200, 'body' => ['message' => 'Logged out.']],
        ];
    }

    /** Runs the shipped page script through one sign-in and returns what it did. */
    private function runPage(array $responses): array
    {
        if ((new ExecutableFinder)->find('node') === null) {
            $this->markTestIncomplete('node not installed: the page script was not run; the server-side checks above passed.');
        }
        preg_match_all('/\sid="([^"]+)"/', $this->shell(), $ids);
        $p = new Process(['node', base_path('tests/Support/Dashboard/run-organizer-dashboard.js')]);
        $p->setInput(json_encode([
            'script' => public_path('organizer-assets/organizer-dashboard.js'),
            'ids' => $ids[1],
            'api' => rtrim(url('/api'), '/'),
            'responses' => $responses,
        ]))->mustRun();

        return json_decode($p->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_shell_loads_without_auth_shows_the_sign_in_form_and_leaks_no_data(): void
    {
        $res = $this->get('/organizer')->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');

        // Strict CSP like /scanner, and no session, cookie or CSRF token.
        $csp = $res->headers->get('Content-Security-Policy');
        foreach (["default-src 'self'", "script-src 'self'", "style-src 'self'", "connect-src 'self'", "form-action 'none'", "frame-ancestors 'none'", "object-src 'none'"] as $rule) {
            $this->assertStringContainsString($rule, $csp);
        }
        $this->assertStringNotContainsString('unsafe-inline', $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
        $res->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertEmpty($res->headers->getCookies(), 'the dashboard shell sets no cookies');
        $route = Route::getRoutes()->getByName('organizer.dashboard.page');
        $this->assertContains('web', $route->excludedMiddleware());
        $running = app('router')->gatherRouteMiddleware($route); // what actually runs, exclusions applied
        $this->assertSame([], array_values(array_filter($running, fn ($m) => is_string($m) && preg_match('/Session|Cookie|Csrf|RequestForgery/i', $m))));

        $html = $res->getContent();
        $this->assertStringNotContainsString('csrf', strtolower($html));
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, 'no inline scripts (CSP)');
        $this->assertDoesNotMatchRegularExpression('#<style|\sstyle=|\son[a-z]+=#i', $html, 'no inline styles or event handlers (CSP)');
        $this->assertDoesNotMatchRegularExpression('#https?://(?!127\.0\.0\.1|localhost)#', preg_replace('#content="[^"]*/api"#', '', $html), 'no external URLs');
        $this->assertStringContainsString('name="tickabo-api" content="'.url('/api').'"', $html); // from APP_URL, not hard-coded

        // Its own inline sign-in form; the dashboard and the 403 view start hidden.
        $x = $this->xpath($html);
        $this->assertSame(1, $x->query('//form')->length);
        $form = $x->query('//form[@id="loginForm"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $form);
        $this->assertFalse($form->hasAttribute('action'));
        $this->assertSame(1, $x->query('//form[@id="loginForm"]//input[@id="loginEmail"][@type="email"]')->length);
        $this->assertSame(1, $x->query('//form[@id="loginForm"]//input[@id="loginPassword"][@type="password"]')->length);
        $this->assertFalse($x->query('//*[@id="view-login"]')->item(0)->hasAttribute('hidden'));
        foreach (['view-dashboard', 'view-forbidden', 'logoutBtn'] as $id) {
            $this->assertTrue($x->query('//*[@id="'.$id.'"]')->item(0)->hasAttribute('hidden'), $id.' starts hidden');
        }

        // No data in the shell, signed in or not: the list is empty until the script fills it.
        $this->assertSame('', trim($x->query('//*[@id="eventsList"]')->item(0)->textContent));
        $token = $this->hostA->createToken('organizer-dashboard')->plainTextToken;
        foreach ([$html, $this->as($this->hostA)->get('/organizer')->assertOk()->getContent()] as $page) {
            foreach ([$this->eventA->public_code, $this->eventB->public_code, 'Alpha Night', 'Bravo Fest', 'Alpha Hall', 'Alpha Hosts', 'Bravo Hosts',
                $this->eventA->id, $this->orgA, $this->hostA->email, $this->hostA->name, $token] as $needle) {
                $this->assertStringNotContainsString($needle, $page);
            }
        }

        // The token never touches Web Storage or a cookie.
        $this->assertFileExists(public_path('organizer-assets/organizer-dashboard.css'));
        $this->assertDoesNotMatchRegularExpression('/localStorage|sessionStorage|document\.cookie|indexedDB/', $this->script());
    }

    public function test_signed_in_organizer_sees_only_their_own_events(): void
    {
        // More of A's events, one per state the list can show; B's must never appear next to them.
        $mk = fn (string $title, $start, string $status) => Event::create(['organizer_id' => $this->orgA, 'title' => $title, 'venue' => 'Alpha Hall',
            'timezone' => 'Asia/Dhaka', 'starts_at' => $start, 'ends_at' => (clone $start)->addHours(4), 'status' => $status]);
        $live = $mk('Alpha Live Show', now()->subHour(), Event::STATUS_PUBLISHED);
        $past = $mk('Alpha Old Show', now()->subDays(9), Event::STATUS_PUBLISHED);
        $draft = $mk('Alpha Draft Show', now()->addDays(30), Event::STATUS_DRAFT);
        $cancelled = $mk('Alpha Cancelled Show', now()->addDays(3), Event::STATUS_CANCELLED);

        // The API the page reads, through a real sign-in with the page's own token name.
        $token = $this->postJson('/api/auth/login', ['email' => $this->hostA->email, 'password' => 'password', 'token_name' => 'organizer-dashboard'])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $list = $this->getJson('/api/organizer/events', ['Authorization' => 'Bearer '.$token])->assertOk();
        $this->assertEqualsCanonicalizing(
            [$this->eventA->id, $live->id, $past->id, $draft->id, $cancelled->id],
            array_column($list->json('data'), 'id'),
        );
        foreach ($list->json('data') as $row) {
            $this->assertSame($this->orgA, $row['organizer_id']);
            $this->assertContains($row['status'], [Event::STATUS_DRAFT, Event::STATUS_PUBLISHED, Event::STATUS_CANCELLED], 'real lifecycle states only');
        }
        foreach ([$this->eventB->id, $this->eventB->public_code, 'Bravo Fest', 'Bravo Field'] as $needle) {
            $this->assertStringNotContainsString($needle, $list->getContent());
        }
        $this->as($this->hostA)->getJson("/api/organizer/events/{$this->eventB->id}")->assertNotFound(); // denied as not found
        $b = $this->as($this->hostB)->getJson('/api/organizer/events')->assertOk();
        $this->assertSame([$this->eventB->id], array_column($b->json('data'), 'id'));

        // The page: A's events with code, dates and badges; nothing of B's; no call beyond the allowed four.
        $out = $this->runPage($this->responsesFor($this->hostA));
        $this->assertSame([false, true, true], [$out['views']['view-dashboard'], $out['views']['view-login'], $out['views']['view-forbidden']]);
        $this->assertFalse($out['views']['logoutBtn']);
        $this->assertSame(['POST /auth/login', 'GET /auth/me', 'GET /organizer/events'], array_map(fn ($c) => $c['method'].' '.$c['path'], $out['calls']));
        $this->assertSame([false, true, true], array_column($out['calls'], 'bearer'), 'bearer token on every call after sign-in');
        $this->assertSame(['omit'], array_values(array_unique(array_column($out['calls'], 'credentials'))), 'never cookies');
        $this->assertSame([], $out['storage']);
        $this->assertNotContains('a', $out['created'], 'events are not links (the history page takes no event parameter)');

        $cards = [];
        foreach ($out['tree']['children'] as $li) {
            $flat = json_encode($li, JSON_UNESCAPED_UNICODE);
            preg_match_all('/"cls":"tag [^"]*","text":"([^"]+)"/', $flat, $tags);
            preg_match('/"cls":"event-title","text":"([^"]+)"/', $flat, $title);
            $cards[$title[1]] = ['tags' => $tags[1], 'flat' => $flat];
        }
        $this->assertSame(['Alpha Live Show', 'Alpha Night', 'Alpha Draft Show', 'Alpha Old Show', 'Alpha Cancelled Show'], array_keys($cards), 'live, then upcoming, then past, then cancelled');
        $this->assertSame(['Published', 'Live now'], $cards['Alpha Live Show']['tags']);
        $this->assertSame(['Published', 'Upcoming'], $cards['Alpha Night']['tags']);
        $this->assertSame(['Draft', 'Upcoming'], $cards['Alpha Draft Show']['tags']);
        $this->assertSame(['Published', 'Past'], $cards['Alpha Old Show']['tags']);
        $this->assertSame(['Cancelled'], $cards['Alpha Cancelled Show']['tags']);
        $this->assertStringContainsString($this->eventA->public_code, $cards['Alpha Night']['flat']);
        $this->assertMatchesRegularExpression('/^EV-[A-Z0-9]{6}$/', $this->eventA->public_code);
        $start = $this->eventA->starts_at->copy()->setTimezone('Asia/Dhaka'); // shown in the event's own timezone
        $this->assertStringContainsString($start->format(', j M'), $cards['Alpha Night']['flat']);
        $this->assertStringContainsString($start->format(' Y, '), $cards['Alpha Night']['flat']);
        $this->assertStringContainsString('Alpha Hall', $cards['Alpha Night']['flat']);
        $this->assertSame('5 events', $out['text']['eventsMeta']);
        $this->assertStringContainsString('Alpha Hosts', $out['text']['orgTags']);
        $all = json_encode($out, JSON_UNESCAPED_UNICODE);
        foreach ([$this->eventB->public_code, 'Bravo Fest', 'Bravo Field', 'Bravo Hosts'] as $needle) {
            $this->assertStringNotContainsString($needle, $all);
        }
        $this->assertStringNotContainsString('pending', strtolower($all), 'no approval state is shown as if it were stored');

        // Even if a list ever came back wider than the account's own organizers, the page renders own events only.
        $wide = array_merge($this->as($this->hostA)->getJson('/api/organizer/events')->json('data'), $b->json('data'));
        $out = $this->runPage($this->responsesFor($this->hostA, $wide));
        $this->assertSame('5 events', $out['text']['eventsMeta']);
        $this->assertStringNotContainsString('Bravo Fest', json_encode($out));
        $this->assertStringNotContainsString($this->eventB->public_code, json_encode($out));

        // An organizer with nothing yet gets the empty state.
        $out = $this->runPage($this->responsesFor($this->user(Role::ORGANIZER, $this->organizer('Charlie Hosts')->id)));
        $this->assertFalse($out['views']['view-dashboard']);
        $this->assertSame('You have no events yet.', $out['text']['eventsState']);
        $this->assertSame([], $out['tree']['children']);
    }

    public function test_customer_staff_and_admin_get_the_403_view_and_no_event_data(): void
    {
        $staff = $this->user(Role::STAFF);
        // A staff member who really works organizer A's gate still gets no panel and no event data.
        $this->assign($staff, $this->eventA, $this->eventA->gates()->firstOrFail(), $this->device(organizerId: $this->orgA)['device']);
        $others = ['customer' => $this->user(Role::CUSTOMER), 'staff' => $staff, 'admin' => $this->user(Role::ADMIN), 'super_admin' => $this->user(Role::SUPER_ADMIN)];

        // The 403 view in the shell: no data and nothing to click through to.
        $x = $this->xpath($this->shell());
        $view = $x->query('//*[@id="view-forbidden"]')->item(0);
        $this->assertStringContainsString('403', $view->textContent);
        $this->assertStringContainsString('Organizer accounts only', $view->textContent);
        $this->assertSame(0, $x->query('//*[@id="view-forbidden"]//a')->length);
        $this->assertSame(0, $x->query('//*[@id="view-forbidden"]//*[@href]')->length);

        // Server side: none of them holds the organizer role the page asks /api/auth/me for, and the organizer events
        // list gives a customer or a staff member nothing. (Main answers them 200 with an empty list, not 403; a Super
        // Admin's own API access is platform-wide by design and is not what this page is for.)
        foreach ($others as $label => $u) {
            $roles = array_column($this->as($u)->getJson('/api/auth/me')->assertOk()->json('data.roles'), 'role');
            $this->assertNotContains(Role::ORGANIZER, $roles, $label);
        }
        foreach (['customer', 'staff', 'admin'] as $label) {
            $res = $this->as($others[$label])->getJson('/api/organizer/events')->assertOk();
            $this->assertSame([], $res->json('data'), $label.' gets no event data');
            $this->as($others[$label])->getJson("/api/organizer/events/{$this->eventA->id}")->assertNotFound(); // denied as not found
        }

        // The page: straight to the 403 view, signed back out, and the events list is never even requested.
        foreach ($others as $label => $u) {
            $out = $this->runPage($this->responsesFor($u));
            $this->assertSame([false, true, true], [$out['views']['view-forbidden'], $out['views']['view-dashboard'], $out['views']['view-login']], $label);
            $this->assertTrue($out['views']['logoutBtn'], $label);
            $this->assertSame(['POST /auth/login', 'GET /auth/me', 'POST /auth/logout'], array_map(fn ($c) => $c['method'].' '.$c['path'], $out['calls']), $label);
            $this->assertSame([], $out['tree']['children'], $label);
            $this->assertSame('', $out['text']['who'].$out['text']['eventsMeta'].$out['text']['orgTags'], $label);
            foreach ([$this->eventA->public_code, 'Alpha Night', $this->eventB->public_code, 'Bravo Fest'] as $needle) {
                $this->assertStringNotContainsString($needle, json_encode($out), $label);
            }
        }
    }

    public function test_page_links_to_no_other_panel_and_planned_sections_are_disabled_not_links(): void
    {
        $html = $this->shell();
        $x = $this->xpath($html);

        // There is no link on the page at all, so nothing can 404 and nothing can cross into another role's area.
        $this->assertSame(0, $x->query('//a')->length, 'the sample has no links');
        $this->assertSame(0, $x->query('//area|//iframe|//base|//meta[@http-equiv]')->length);
        $urls = [];
        foreach ($x->query('//@href|//@src|//@action|//@formaction') as $attr) {
            $urls[] = $attr->value;
        }
        $this->assertCount(2, $urls, 'only the stylesheet and the script are referenced');
        foreach ($urls as $url) {
            $this->assertMatchesRegularExpression('#^/organizer-assets/organizer-dashboard\.(css|js)\?v=[0-9a-f]{12}$#', $url);
            $this->assertFileExists(public_path(ltrim(strtok($url, '?'), '/')));
        }
        foreach ([$html, $this->script()] as $src) {
            foreach (['/admin', 'admin/', '/scanner', '/account', '/organizers', '/reset-password', '/refund', 'payment-gateways', '/organizer/history'] as $needle) {
                $this->assertStringNotContainsString($needle, $src);
            }
            $this->assertDoesNotMatchRegularExpression('/\badmin\b/i', $src, 'the admin panel is not mentioned, let alone linked');
        }

        // The script cannot navigate or build a link either, and it calls four endpoints only.
        $js = $this->script();
        $this->assertDoesNotMatchRegularExpression('/\blocation\b|window\.open|\.href\b|createElement\(\s*[\'"](a|form|iframe|script)[\'"]|innerHTML|insertAdjacentHTML|document\.write/', $js);
        preg_match_all("/\\bapi\\('([^']*)'/", $js, $paths);
        $this->assertEqualsCanonicalizing(self::PAGE_CALLS, array_values(array_unique($paths[1])));
        $this->assertSame(1, preg_match_all('/\bfetch\(/', $js), 'one fetch wrapper, same as the history page');
        preg_match_all("/api\\('([^']*)',\\s*\\{\\s*method:\\s*'([A-Z]+)'/", $js, $writes, PREG_SET_ORDER);
        $this->assertEqualsCanonicalizing([['/auth/login', 'POST'], ['/auth/logout', 'POST'], ['/auth/logout', 'POST']], array_map(fn ($w) => [$w[1], $w[2]], $writes));

        // Planned areas: all eight, each visibly "soon", none of them a link or a button.
        $items = $x->query('//*[@id="plannedNav"]/li');
        $labels = [];
        foreach ($items as $li) {
            $this->assertSame('true', $li->getAttribute('aria-disabled'));
            $this->assertStringContainsString('is-soon', $li->getAttribute('class'));
            $this->assertFalse($li->hasAttribute('tabindex'));
            $this->assertSame(0, $x->query('.//a|.//button|.//*[@href]|.//*[@role="link"]|.//*[@role="button"]', $li)->length);
            $this->assertSame('Soon', trim($x->query('.//span[contains(@class,"tag-soon")]', $li)->item(0)->textContent));
            $labels[] = trim($x->query('./span[1]', $li)->item(0)->textContent);
        }
        $this->assertSame(self::PLANNED, $labels);
        $this->assertStringContainsString('More sections arrive after this sample is approved.', $html);
        $this->assertSame(['Events'], array_map(fn ($n) => trim($n->textContent), iterator_to_array($x->query('//nav//li[@aria-current="page"]'))));
    }

    public function test_event_fee_and_approval_card_is_coming_soon_disabled_and_submits_nothing(): void
    {
        $x = $this->xpath($this->shell());
        $card = $x->query('//*[@id="requestEventCard"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $card);
        $text = preg_replace('/\s+/', ' ', $card->textContent);

        $this->assertSame('true', $card->getAttribute('aria-disabled'));
        $this->assertStringContainsString('Request a new event', $text);
        $this->assertStringContainsString('Coming soon', $text);
        $this->assertStringContainsString('platform approval and an event fee', $text);
        $this->assertStringContainsString('approves each event manually', $text);
        $this->assertDoesNotMatchRegularExpression('/\d|৳|\bBDT\b|\bTk\b|%|pending/iu', $text, 'no fee amount and no invented state');

        // Not a link, not a form, nothing to fill in; its one button is disabled and cannot submit.
        $this->assertSame(0, $x->query('ancestor-or-self::form|ancestor-or-self::a', $card)->length);
        $this->assertSame(0, $x->query('.//form|.//a|.//input|.//select|.//textarea|.//*[@href]', $card)->length);
        $buttons = $x->query('.//button', $card);
        $this->assertSame(1, $buttons->length);
        $this->assertTrue($buttons->item(0)->hasAttribute('disabled'));
        $this->assertSame('button', $buttons->item(0)->getAttribute('type'));
        $this->assertFalse($buttons->item(0)->hasAttribute('id'), 'no script hook on the disabled button');
        $this->assertStringContainsString("form-action 'none'", $this->get('/organizer')->headers->get('Content-Security-Policy'));

        // The script never touches the card and has no fee, approval or lifecycle call in it.
        $js = $this->script();
        $this->assertStringNotContainsString('requestEventCard', $js);
        $this->assertDoesNotMatchRegularExpression("/\\bapi\\('[^']*(publish|cancel|fee|approv|request)/i", $js);
        preg_match_all("/method:\\s*'([A-Z]+)'/", $js, $methods);
        $this->assertSame(['POST'], array_values(array_unique($methods[1])), 'sign-in and sign-out are the only writes');

        // Nothing behind it either: no fee, approval or applicant route in the organizer area.
        // (The refund-request approve route predates this sample — PR #21, merged main — and is
        // about refund requests, not event approval; it is the one pre-existing exception.)
        foreach (Route::getRoutes() as $route) {
            if (str_contains($route->uri(), 'refund-requests')) {
                continue;
            }
            if (str_starts_with($route->uri(), 'organizer') || str_starts_with($route->uri(), 'api/organizer')) {
                $this->assertDoesNotMatchRegularExpression('/fee|approv|applicant/i', $route->uri());
            }
        }
    }

    public function test_organizer_api_still_requires_authentication(): void
    {
        $this->getJson('/api/organizer/events')->assertUnauthorized();
        $this->getJson("/api/organizer/events/{$this->eventA->id}")->assertUnauthorized();
        $this->getJson('/api/auth/me')->assertUnauthorized();
        $this->getJson('/api/organizer/events', ['Authorization' => 'Bearer not-a-real-token'])->assertUnauthorized();
        $this->get('/organizer', ['Authorization' => 'Bearer not-a-real-token'])->assertOk(); // the shell is public and reads no token

        foreach (['organizer.events.index', 'organizer.events.show', 'auth.me'] as $name) {
            $mw = Route::getRoutes()->getByName($name)->gatherMiddleware();
            $this->assertContains('auth:sanctum', $mw, $name);
            $this->assertContains('active', $mw, $name);
        }

        // A suspended organizer's token stops working at once.
        $token = $this->hostA->createToken('organizer-dashboard')->plainTextToken;
        $this->getJson('/api/organizer/events', ['Authorization' => 'Bearer '.$token])->assertOk();
        $this->hostA->forceFill(['status' => 'suspended'])->save();
        $this->app['auth']->forgetGuards();
        $this->assertContains($this->getJson('/api/organizer/events', ['Authorization' => 'Bearer '.$token])->status(), [401, 403]);
    }
}
