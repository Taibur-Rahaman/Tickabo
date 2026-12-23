<?php

namespace Tests\Feature\Scanner;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Validation\Services\SnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScannerPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Brief K lane 5: English is the public default now; this suite asserts the Bengali
        // rendering, so it browses with the বাংলা preference cookie (the switch's own state).
        $this->withUnencryptedCookie('tickabo_locale', 'bn');
    }

    /** The signed-in app shell (GET /scanner/app) for the given account. */
    private function appShell(User $u): string
    {
        return $this->actingAs($u, 'sanctum')->get('/scanner/app')->assertOk()->getContent();
    }

    public function test_scanner_page_is_served_with_strict_headers_and_no_session(): void
    {
        $res = $this->withUnencryptedCookie('tickabo_staff_shell', '1')->get('/scanner')->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');

        $csp = $res->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringNotContainsString('unsafe-inline', $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
        $this->assertStringContainsString("connect-src 'self'", $csp); // no third-party calls, no CDN
        $res->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertEmpty($res->headers->getCookies(), 'the scanner page sets no cookies (bearer + device tokens only)');

        $html = $res->getContent();
        $this->assertStringContainsString('<link rel="manifest" href="/scanner/manifest.webmanifest">', $html);
        $this->assertStringContainsString('/scanner-assets/core.js?v=', $html);
        $this->assertStringContainsString('/scanner-assets/app.js?v=', $html);
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, 'no inline scripts (CSP)');
        $this->assertDoesNotMatchRegularExpression('#https?://(?!127\.0\.0\.1|localhost)#', preg_replace('#content="[^"]*/api"#', '', $html), 'no external URLs');
    }

    /**
     * Phase 3A login gate (Brief A): an anonymous GET /scanner gets the login shell ONLY — the
     * sign-in form plus the status light and words (OD-047). No scan view, camera button, manual QR
     * input, tabs, setup steps, connect button or gate-code form is in the served HTML, and no data.
     * The scanner UI itself is GET /scanner/app (see the next test).
     */
    public function test_anonymous_scanner_page_is_login_only(): void
    {
        $html = $this->withUnencryptedCookie('tickabo_locale', 'en')->withUnencryptedCookie('tickabo_staff_shell', '1')->get('/scanner')->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="en">', $html); // Brief K: EN default shell, বাংলা toggle

        // The login shell: status light + words, the staff sign-in form, the reset link, nothing else.
        foreach (['shellLight', 'shellStatusTitle', 'shellStatusDetail', 'shellStaffBox', 'loginForm', 'loginEmail', 'loginPassword', 'appRoot'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, "{$id} is in the login shell");
        }
        $this->assertStringContainsString('>Sign in</button>', $html);
        $this->assertStringContainsString('<a href="/reset-password">Forgot your password?</a>', $html);

        // Nothing a gate worker could use: no scan UI, no tabs, no setup, no connect, no gate code.
        foreach (['view-scan', 'view-queue', 'view-recent', 'view-setup', 'camBtn', 'manualForm', 'manualInput',
            'connectBtn', 'joinForm', 'joinCode', 'deviceForm', 'deviceId', 'deviceToken', 'scopeForm', 'assignmentSelect',
            'snapBtn', 'snapBox', 'logoutBtn', 'goScanBtn', 'steps', 'moreBox', 'tabBadge', 'statusCard'] as $id) {
            $this->assertStringNotContainsString('id="'.$id.'"', $html, "{$id} must not be in the anonymous shell");
        }
        $this->assertStringNotContainsString('<nav', $html, 'no tab strip in the login shell');
        $this->assertStringNotContainsString('data-view=', $html);
        foreach (['ক্যামেরা চালু করুন', 'যাচাই', 'স্ক্যান শুরু করুন', 'আমি স্টাফ হিসেবে কানেক্ট হতে চাই', 'গেটে যুক্ত হন', 'স্টেপ ২'] as $word) {
            $this->assertStringNotContainsString($word, $html, "{$word} must not be in the anonymous shell");
        }
    }

    /**
     * The scanner UI is served only to a valid bearer token. Any active account may load it — a person
     * signs in first and only becomes staff by connecting (the connect request is the application);
     * scan capability itself stays gated by the device + assignment + scope checks on the APIs.
     * Item 38 (§N18): a plain browser visit with no token is redirected to the /scanner
     * sign-in page instead of a bare 401; the PWA's own fetch (JSON/XHR, or a bearer
     * token) still gets the bare 401 so it clears the stored token.
     */
    /**
     * Brief H H-D1: the signed-in scanner app says, at step 2, that there is no separate staff account
     * signup — staff join via a gate code or a connect request. The note lives in the app shell only;
     * the anonymous sign-in shell must not carry it (login gate: nothing usable before sign-in).
     */
    public function test_scanner_app_says_there_is_no_separate_staff_account_signup(): void
    {
        $html = $this->appShell($this->user(Role::CUSTOMER));
        $doc = new \DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $x = new \DOMXPath($doc);
        $note = $x->query('//li[@data-step="2"]//*[@id="noStaffAccountNote"]');
        $this->assertSame(1, $note->length, 'the note sits at step 2');
        $text = trim($note->item(0)->textContent);
        $this->assertStringContainsString('আলাদা অ্যাকাউন্ট খুলতে হয় না', $text);
        $this->assertStringContainsString('No separate staff account', $text);
        $this->assertStringContainsString('গেট কোড', $text);
        $this->assertStringContainsString('কানেক্ট রিকোয়েস্ট', $text);

        $anon = $this->withUnencryptedCookie('tickabo_staff_shell', '1')->get('/scanner')->assertOk()->getContent();
        $this->assertStringNotContainsString('id="noStaffAccountNote"', $anon);
        $this->assertStringNotContainsString('No separate staff account', $anon);
    }

    public function test_scanner_app_shell_requires_a_valid_token(): void
    {
        $this->get('/scanner/app')->assertRedirect('/scanner');
        $this->app['auth']->forgetGuards();

        foreach ([$this->user(Role::CUSTOMER), $this->user(Role::STAFF)] as $user) {
            $res = $this->actingAs($user, 'sanctum')->get('/scanner/app')->assertOk();
            // Symfony appends ', private' to a bare no-cache (see the /scanner page test):
            // the shell is never cached, and it sets no cookies either.
            $this->assertStringContainsString('no-cache', $res->headers->get('Cache-Control'));
            $this->assertEmpty($res->headers->getCookies(), 'the app shell sets no cookies either');
            $html = $res->getContent();
            foreach (['view-scan', 'view-queue', 'view-recent', 'view-setup', 'camBtn', 'manualForm', 'connectBtn', 'joinForm', 'logoutBtn', 'steps', 'moreBox'] as $id) {
                $this->assertStringContainsString('id="'.$id.'"', $html, "{$id} is in the app shell");
            }
            $this->assertStringContainsString('<nav class="tabs">', $html);
            $this->assertStringNotContainsString('id="loginForm"', $html, 'the sign-in form lives in the login shell, not the app shell');
            foreach (['APP_KEY' => config('app.key'), 'snapshot secret key' => config('tickabo.offline.snapshot_signing_secret_key'),
                'payment secret' => config('tickabo.payments.simulated.secret'), 'QR secret' => config('tickabo.tickets.qr_secret')] as $label => $value) {
                $this->assertNotEmpty($value);
                $this->assertStringNotContainsString($value, $html, "{$label} leaked into the app shell");
            }
        }
    }

    public function test_app_shell_needs_sign_in_and_any_signed_in_account_may_load_it(): void
    {
        // A guest gets a real 401 (the app asks for JSON on failure, so there is no redirect to follow).
        $this->getJson('/scanner/app')->assertUnauthorized();
        // Any signed-in account may load the shell — a customer can send a connect request; only the
        // scan APIs enforce the staff ∩ device ∩ event ∩ gate scope.
        $this->actingAs($this->user(Role::CUSTOMER), 'sanctum')->get('/scanner/app')->assertOk();
        $staff = $this->user(Role::STAFF);
        $res = $this->actingAs($staff, 'sanctum')->get('/scanner/app')->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $this->assertEmpty($res->headers->getCookies(), 'the app shell sets no cookies either');
        $this->assertStringContainsString("script-src 'self'", $res->headers->get('Content-Security-Policy'));

        $html = $res->getContent();
        $this->assertStringNotContainsString('<!DOCTYPE html>', $html, 'a fragment, not a page');
        foreach (['view-scan', 'camBtn', 'manualForm', 'view-queue', 'view-recent', 'view-setup', 'connectBtn', 'joinForm'] as $ui) {
            $this->assertStringContainsString($ui, $html, "signed-in shell contains {$ui}");
        }
    }

    /**
     * Item 38 (§N18): an unauthenticated staff member opening /scanner/app directly
     * in a browser is redirected to the /scanner sign-in page instead of a bare
     * browser error page (HTTP ERROR 401). The gate itself is unchanged: no scanner
     * content is served, and the PWA's own fetch still gets a bare 401 so it clears
     * the stored token (JSON accept, XHR header, or a dead bearer token).
     */
    public function test_unauthenticated_browser_visit_to_scanner_app_redirects_to_sign_in(): void
    {
        // A plain browser navigation: redirect to the sign-in page.
        $this->get('/scanner/app')->assertRedirect('/scanner');

        // The PWA's fetch shape: JSON accept -> bare 401, no redirect to follow.
        $this->getJson('/scanner/app')->assertUnauthorized();
        $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get('/scanner/app')->assertUnauthorized();

        // A request carrying a (dead) bearer token also keeps the bare 401, so the
        // app clears the stored token instead of following a redirect.
        $this->withHeaders(['Authorization' => 'Bearer dead-token'])->get('/scanner/app')->assertUnauthorized();

        // The redirect carries no scanner content: following it lands on the sign-in
        // shell only, with no scan view in it.
        $html = $this->withUnencryptedCookie('tickabo_staff_shell', '1')->get('/scanner')->assertOk()->getContent();
        $this->assertStringContainsString('id="loginForm"', $html);
        $this->assertStringNotContainsString('id="view-scan"', $html);

        // And a signed-in staff member still reaches the app shell itself.
        $this->actingAs($this->user(Role::STAFF), 'sanctum')->get('/scanner/app')->assertOk();
    }

    public function test_page_contains_no_credential_token_or_secret_only_the_public_snapshot_key(): void
    {
        [, , $type] = $this->publishedEvent();
        [$ticket, $credential] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $bearer = $staff->createToken('scanner')->plainTextToken;
        $device = $this->device();

        foreach (['/scanner' => $this->withUnencryptedCookie('tickabo_staff_shell', '1')->get('/scanner')->assertOk()->getContent(), '/scanner/app' => $this->appShell($staff)] as $page => $html) {
            $secrets = [
                'APP_KEY' => config('app.key'),
                'snapshot secret key' => config('tickabo.offline.snapshot_signing_secret_key'),
                'payment secret' => config('tickabo.payments.simulated.secret'),
                'QR secret' => config('tickabo.tickets.qr_secret'),
                'ticket credential' => $credential,
                'credential hash' => hash('sha256', $credential),
                'staff token' => $bearer,
                'device token' => $device['token'],
            ];
            foreach ($secrets as $label => $value) {
                $this->assertNotEmpty($value);
                $this->assertStringNotContainsString($value, $html, "{$label} leaked into {$page}");
            }
        }
        // The pinned snapshot key is the PUBLIC half, derived server-side.
        $public = app(SnapshotService::class)->publicKey();
        $this->assertNotNull($public);
        $html = $this->withUnencryptedCookie('tickabo_staff_shell', '1')->get('/scanner')->assertOk()->getContent();
        $this->assertStringContainsString('name="tickabo-snapshot-key" content="'.$public.'"', $html);
        $this->assertStringContainsString('name="tickabo-api" content="'.url('/api').'"', $html); // from APP_URL, not hard-coded
    }

    public function test_manifest_is_served_as_web_app_manifest_and_is_installable(): void
    {
        $res = $this->get('/scanner/manifest.webmanifest')->assertOk()->assertHeader('Content-Type', 'application/manifest+json; charset=utf-8');
        $m = json_decode($res->getContent(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('/scanner', $m['start_url']);
        $this->assertSame('/scanner', $m['scope']);
        $this->assertSame('standalone', $m['display']);
        $sizes = array_column($m['icons'], 'sizes');
        $this->assertContains('192x192', $sizes);
        $this->assertContains('512x512', $sizes);
        foreach ($m['icons'] as $icon) {
            $path = public_path(ltrim($icon['src'], '/'));
            $this->assertFileExists($path);
            if (($icon['type'] ?? '') === 'image/svg+xml') {
                // SVG scales to the declared size; assert it is a well-formed SVG document.
                $svg = file_get_contents($path);
                $this->assertStringStartsWith('<svg', ltrim($svg));
                $this->assertStringContainsString('</svg>', $svg);
            } else {
                [$w, $h] = getimagesize($path);
                $this->assertSame($icon['sizes'], "{$w}x{$h}");
            }
        }
    }

    public function test_service_worker_is_served_uncached_scoped_and_never_touches_the_api(): void
    {
        $res = $this->get('/scanner/sw.js')->assertOk()
            ->assertHeader('Content-Type', 'text/javascript; charset=utf-8')
            ->assertHeader('Service-Worker-Allowed', '/scanner');
        $this->assertStringContainsString('no-cache', $res->headers->get('Cache-Control'));
        $js = $res->getContent();
        $this->assertStringNotContainsString('__TICKABO_SCANNER_VERSION__', $js);
        $this->assertMatchesRegularExpression("#const VERSION = '[0-9a-f]{12}';#", $js);
        $this->assertStringContainsString("url.pathname.startsWith('/api/')", $js);
        // Every shell file the worker pre-caches exists.
        foreach (['core.js', 'app.js', 'app.css', 'icon.svg', 'vendor/jsQR.js'] as $f) {
            $this->assertFileExists(public_path('scanner-assets/'.$f));
        }
    }

    public function test_scanner_scripts_keep_secrets_out_of_web_storage_urls_and_logs(): void
    {
        foreach (['core.js', 'app.js'] as $f) {
            $js = file_get_contents(public_path('scanner-assets/'.$f));
            $this->assertStringNotContainsString('localStorage', $js, "{$f} must not use localStorage");
            $this->assertStringNotContainsString('sessionStorage', $js, "{$f} must not use sessionStorage");
            $this->assertDoesNotMatchRegularExpression('#console\.(log|info|debug)#', $js, "{$f} must not log");
            $this->assertDoesNotMatchRegularExpression('#https?://#', $js, "{$f} must not call any external host");
        }
        $app = file_get_contents(public_path('scanner-assets/app.js'));
        // The device key is generated non-extractable, and the raw credential only ever goes to POST /scanner/scan in a JSON body.
        $this->assertStringContainsString("generateKey({ name: 'Ed25519' }, false", file_get_contents(public_path('scanner-assets/core.js')));
        $this->assertDoesNotMatchRegularExpression('#[?&](credential|credential_hash|token|signature)=#', $app, 'no credential, hash or token in a URL');
        $this->assertStringContainsString("credential: raw, client_event_id", $app); // raw QR only in the POST /scanner/scan body
        // Phase 3A gate: the app UI is fetched with the bearer token in a header (never a URL) and
        // injected into #appRoot; without a stored token the app never asks for it.
        $this->assertStringContainsString("fetch('/scanner/app'", $app);
        $this->assertStringContainsString("Authorization: 'Bearer ' + S.token", $app);
        $this->assertStringContainsString("\$('appRoot').innerHTML = html", $app);
        $this->assertStringContainsString("if (!S.appLoaded) return;", $app, 'no scan view renders before the app UI is loaded');
        // Vendored decoder is the pinned jsQR 1.4.0 dist file (see public/scanner-assets/README.md).
        $this->assertSame('bc40c8a15196236b2314db0856f72ca0b49980cd5413b8c852a7349f5fee0859', hash_file('sha256', public_path('scanner-assets/vendor/jsQR.js')));
    }

    /**
     * P1 (panels audit finding 3): the staff sign-in form links to the reset page. The link is inside the form
     * (not under it) because the login shell hides with the form once staff are signed in, so it disappears with it.
     */
    public function test_the_sign_in_form_links_to_the_password_reset_page(): void
    {
        $html = $this->withUnencryptedCookie('tickabo_locale', 'en')->withUnencryptedCookie('tickabo_staff_shell', '1')->get('/scanner')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<form id="loginForm"[^>]*>(.*?)</form>#s', $html, $signIn), 'the shell has one staff sign-in form');
        // Brief K: EN-default shell (বাংলা toggle); the structure is unchanged.
        $this->assertMatchesRegularExpression(
            '#<button[^>]*type="submit"[^>]*>Sign in</button>\s*<p[^>]*>\s*<a href="/reset-password">Forgot your password\?</a>\s*</p>\s*$#su',
            $signIn[1],
            'the link is the last thing in the staff sign-in form'
        );
        $this->assertSame(1, preg_match_all('#<a\b[^>]*href="/reset-password"#', $html), 'exactly one reset link, nowhere else on the page');
    }

    // ---- OD-047: setup guide, stuck-step popup, opening card, Bangla wording ----

    public function test_setup_is_a_five_step_guide_with_sign_in_in_view_and_the_rest_under_more_options(): void
    {
        // OD-050: the guide lives in the signed-in app shell, not in the anonymous sign-in shell.
        $html = $this->appShell($this->user(Role::STAFF));
        $doc = new \DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $x = new \DOMXPath($doc);

        // Five labelled steps, in order.
        $steps = $x->query('//ol[@id="steps"]/li[contains(@class,"step")]');
        $this->assertSame(5, $steps->length);
        $titles = [];
        foreach ($steps as $n => $li) {
            $this->assertSame((string) ($n + 1), $li->getAttribute('data-step'));
            $titles[] = trim($x->query('.//*[@class="step-label"]', $li)->item(0)->textContent).' / '.trim($x->query('.//*[@class="step-title"]', $li)->item(0)->textContent);
        }
        $this->assertSame(['স্টেপ ১ / স্টাফ সাইন ইন', 'স্টেপ ২ / কানেক্ট রিকোয়েস্ট পাঠান', 'স্টেপ ৩ / আয়োজকের অনুমোদন', 'স্টেপ ৪ / ডিভাইস সেটআপ', 'স্টেপ ৫ / স্ক্যানের জন্য প্রস্তুত'], $titles);

        // Step 1 shows the signed-in state only: the sign-in form itself lives in the login shell
        // (GET /scanner), never in the app shell. The one connect button is step 2, with the exact wording asked for.
        $this->assertSame(1, $x->query('//li[@data-step="1"]//*[@id="staffBox"]')->length);
        $this->assertSame(0, $x->query('//form[@id="loginForm"]')->length);
        $button = $x->query('//li[@data-step="2"]//button[@id="connectBtn"]');
        $this->assertSame(1, $button->length);
        $this->assertSame('আমি স্টাফ হিসেবে কানেক্ট হতে চাই', trim($button->item(0)->textContent));

        // Everything optional lives inside the closed "More options" block: gate code, admin device + token, manual ids,
        // the event/gate dropdown and the snapshot refresh.
        $more = $x->query('//details[@id="moreBox"]');
        $this->assertSame(1, $more->length);
        $this->assertFalse($more->item(0)->hasAttribute('open'));
        $this->assertSame('আরও অপশন', trim($x->query('./summary', $more->item(0))->item(0)->textContent));
        foreach (['joinForm', 'joinCode', 'pubKey', 'deviceForm', 'deviceId', 'deviceToken', 'assignmentSelect', 'scopeForm', 'eventId', 'gateId', 'snapBox', 'snapBtn', 'installBtn', 'reconnectBtn'] as $id) {
            $this->assertSame(1, $x->query('//details[@id="moreBox"]//*[@id="'.$id.'"]')->length, "{$id} is under More options");
        }

        // The status light sits on top with its words next to it. (The top-bar lightDot lives in the
        // login shell's header, not in this fragment.)
        $this->assertSame(1, $x->query('//*[@id="statusCard"]/*[@id="light"]')->length);
        $this->assertSame(1, $x->query('//*[@id="statusCard"]//*[@id="statusTitle"]')->length);
    }

    // ---- Portal QA #3: Load Ticket on the scan page itself ----

    public function test_the_scan_page_has_its_own_load_ticket_button_outside_more_options(): void
    {
        // P3A-2: the scan page lives in the signed-in app shell now; GET /scanner is the sign-in shell.
        $html = $this->appShell($this->user(Role::STAFF));
        $doc = new \DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $x = new \DOMXPath($doc);

        $button = $x->query('//section[@id="view-scan"]//button[@id="loadTicketsBtn"]');
        $this->assertSame(1, $button->length, 'Load Ticket lives on the scan page');
        $this->assertSame('Load Ticket', trim($button->item(0)->textContent));
        $this->assertSame(0, $x->query('//details[@id="moreBox"]//*[@id="loadTicketsBtn"]')->length,
            'not buried in More options — the Setup refresh button stays there too');
        $this->assertSame(1, $x->query('//details[@id="moreBox"]//*[@id="snapBtn"]')->length);

        // Brief O: wired to the same refresh+sync path as the main-page Refresh/Sync buttons
        // and the automatic 1-minute run (queue sync first, then ticket-list refresh).
        $js = file_get_contents(public_path('scanner-assets/app.js'));
        $this->assertStringContainsString("\$('loadTicketsBtn').addEventListener('click', () => runRefreshSync(true));", $js);
    }

    public function test_the_stuck_step_popup_is_a_small_notification_with_a_close_button_and_there_is_no_voice(): void
    {
        // OD-050: the popup lives in the signed-in app shell, not in the anonymous sign-in shell.
        $html = $this->appShell($this->user(Role::STAFF));
        $doc = new \DOMDocument;
        @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
        $x = new \DOMXPath($doc);
        $notice = $x->query('//*[@id="notice"]');
        $this->assertSame(1, $notice->length);
        $this->assertTrue($notice->item(0)->hasAttribute('hidden'), 'hidden until the script knows where the setup stands');
        $this->assertSame('status', $notice->item(0)->getAttribute('role'));
        $this->assertSame(1, $x->query('//*[@id="notice"]//*[@id="noticeTitle"]')->length);
        $this->assertSame(1, $x->query('//*[@id="notice"]//*[@id="noticeBody"]')->length);
        $close = $x->query('//*[@id="notice"]//button[@id="noticeClose"]');
        $this->assertSame(1, $close->length);
        $this->assertSame('বন্ধ করুন', $close->item(0)->getAttribute('aria-label'));

        $js = file_get_contents(public_path('scanner-assets/app.js'));
        // The popup names the step the person is stuck on and the next one, and comes first when the app opens.
        $this->assertStringContainsString("'আপনি স্টেপ ' + bn(st.step) + '-এ আটকে আছেন'", $js);
        $this->assertStringContainsString("'এই স্টেপ: ' + STEP[st.step] + '। পরবর্তী স্টেপ: ' + STEP[st.step + 1]", $js);
        $this->assertStringContainsString('syncNotice(true);', $js);
        $this->assertStringContainsString("\$('noticeClose').addEventListener('click', hideNotice)", $js);
        // The four colours of the status light.
        $this->assertStringContainsString("{ red: 'stuck', yellow: 'waiting', blue: 'running', green: 'done' }", $js);
        foreach (['.light.yellow', '.light.blue', '.light.green', '.light.red', '@keyframes blink'] as $rule) {
            $this->assertStringContainsString($rule, file_get_contents(public_path('scanner-assets/app.css')));
        }
        // Voice guidance was dropped: no speech, no audio, no speaker or mute control anywhere.
        // The sweep covers the login shell, the app shell, and both scripts.
        $appHtml = $this->actingAs($this->user(Role::STAFF), 'sanctum')->get('/scanner/app')->assertOk()->getContent();
        foreach ([$html, $appHtml, $js, file_get_contents(public_path('scanner-assets/core.js'))] as $source) {
            $this->assertDoesNotMatchRegularExpression('#speechSynthesis|SpeechSynthesisUtterance|new Audio\(|<audio|id="(mute|speaker|voice)#i', $source);
        }
    }

    public function test_the_opening_card_spells_tickabo_staff_and_removes_itself_without_script(): void
    {
        $html = $this->withUnencryptedCookie('tickabo_staff_shell', '1')->get('/scanner')->assertOk()->getContent();
        // Brief K: TICKABO (one O — the splash used to spell TICKABOO) with a visible loading bar.
        $this->assertMatchesRegularExpression('#<div class="flash-word"><span>T</span><span>I</span><span>C</span><span>K</span><span>A</span><span>B</span><span>O</span></div>\s*<div class="flash-sub">STAFF</div>\s*<div class="flash-progress"#', $html);
        $css = file_get_contents(public_path('scanner-assets/app.css'));
        // Brief K: a brief flash, then CSS alone takes it away (so it can never cover the app if the script fails).
        $this->assertStringContainsString('animation: splash-out .18s ease-in .35s forwards;', $css);
        $this->assertStringContainsString('@keyframes splash-out { to { opacity: 0; visibility: hidden; } }', $css);
        $this->assertStringContainsString('const SPLASH_MS = 350;', file_get_contents(public_path('scanner-assets/app.js')));
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $css);
    }

    public function test_the_script_runs_the_connect_request_flow_and_the_theme_and_fonts_are_self_hosted(): void
    {
        $js = file_get_contents(public_path('scanner-assets/app.js'));
        foreach ([
            "api('/scanner/connect-requests', { method: 'POST'",
            "api('/scanner/connect-requests/current')",
            "api('/scanner/connect-requests/current/complete', { method: 'POST'",
            "api('/scanner/connect-requests/current', { method: 'DELETE' })",
            "['tickabo-staff-connect:v1', S.connect.id, S.cfg.staff_id].join('\\n')",
        ] as $call) {
            $this->assertStringContainsString($call, $js);
        }
        // Each of those is a real, authenticated route.
        foreach (['scanner.connect.store', 'scanner.connect.current', 'scanner.connect.complete', 'scanner.connect.cancel'] as $name) {
            $this->assertTrue(\Illuminate\Support\Facades\Route::has($name), $name);
        }
        // OD-050: the app shell itself is fetched only after sign-in, with the token in a header, and
        // cached for offline use; a response that is not the shell is never injected.
        $this->assertStringContainsString("fetch('/scanner/app'", $js);
        $this->assertStringContainsString("Authorization: 'Bearer ' + S.token", $js);
        $this->assertStringContainsString("kvSet('appShell'", $js);
        $this->assertStringContainsString("if (!html.includes('id=\"view-scan\"')) return false;", $js);
        $this->assertTrue(\Illuminate\Support\Facades\Route::has('scanner.app'), 'scanner.app');
        // Staff-facing words are Bangla: no English verdict words left in the script.
        $this->assertDoesNotMatchRegularExpression("#'(ADMIT|ALREADY USED|INVALID|NOT ALLOWED|SETUP NEEDED|READY|Sign in failed[^']*)'#", $js);
        foreach (['ঢুকতে দিন', 'আগেই ব্যবহৃত', 'অবৈধ টিকিট', 'স্ক্যানের জন্য প্রস্তুত', 'আয়োজকের অনুমোদনের অপেক্ষায়', 'সেটআপ চলছে…'] as $word) {
            $this->assertStringContainsString($word, $js);
        }

        $css = file_get_contents(public_path('scanner-assets/app.css'));
        // Brief E §3: the brand colours come from the admin's /theme.css, with these defaults as the fallback.
        foreach (['--primary: var(--tk-primary, #101828)', '--accent: var(--tk-accent, #6941C6)', '--accent-soft: var(--tk-accent-soft, #F4F3FF)', '--bg: var(--tk-bg, #F8FAFC)', '--surface: #FFFFFF', 'backdrop-filter: saturate(180%) blur(20px)', 'Inter, "Tickabo Bangla", "Hind Siliguri"'] as $token) {
            $this->assertStringContainsString($token, $css);
        }
        $this->assertDoesNotMatchRegularExpression('#https?://|@import#', $css, 'no font or style from another host');
        preg_match_all('#url\((/marketplace-assets/fonts/[^)]+)\)#', $css, $fonts);
        $this->assertCount(3, $fonts[1]);
        $sw = $this->get('/scanner/sw.js')->getContent();
        foreach ($fonts[1] as $font) {
            $this->assertFileExists(public_path(ltrim($font, '/')));
            $this->assertStringContainsString("'".$font."'", $sw, 'kept for offline use');
        }
        $this->assertStringContainsString('c.add(url).catch(() => {})', $sw, 'a missing font never stops the scanner installing');
    }
}
