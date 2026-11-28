<?php

namespace Tests\Feature\Scanner;

use App\Modules\Identity\Models\Role;
use App\Modules\Validation\Services\SnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScannerPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_scanner_page_is_served_with_strict_headers_and_no_session(): void
    {
        $res = $this->get('/scanner')->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');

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

    public function test_page_contains_no_credential_token_or_secret_only_the_public_snapshot_key(): void
    {
        [, , $type] = $this->publishedEvent();
        [$ticket, $credential] = $this->paidTicket($type);
        $staff = $this->user(Role::STAFF);
        $bearer = $staff->createToken('scanner')->plainTextToken;
        $device = $this->device();

        $html = $this->get('/scanner')->assertOk()->getContent();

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
            $this->assertStringNotContainsString($value, $html, "{$label} leaked into the scanner page");
        }
        // The pinned snapshot key is the PUBLIC half, derived server-side.
        $public = app(SnapshotService::class)->publicKey();
        $this->assertNotNull($public);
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
        // Vendored decoder is the pinned jsQR 1.4.0 dist file (see public/scanner-assets/README.md).
        $this->assertSame('bc40c8a15196236b2314db0856f72ca0b49980cd5413b8c852a7349f5fee0859', hash_file('sha256', public_path('scanner-assets/vendor/jsQR.js')));
    }

    /**
     * P1 (panels audit finding 3): the staff sign-in form links to the reset page. The link is inside the form
     * (not under it) because the scanner hides only #loginForm once staff are signed in, so it disappears with it.
     */
    public function test_the_sign_in_form_links_to_the_password_reset_page(): void
    {
        $html = $this->get('/scanner')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<form id="loginForm"[^>]*>(.*?)</form>#s', $html, $signIn), 'the shell has one staff sign-in form');
        $this->assertMatchesRegularExpression(
            '#<button[^>]*type="submit"[^>]*>Sign in</button>\s*<p[^>]*>\s*<a href="/reset-password">Forgot your password\?</a>\s*</p>\s*$#s',
            $signIn[1],
            'the link is the last thing in the staff sign-in form'
        );
        $this->assertSame(1, preg_match_all('#<a\b[^>]*href="/reset-password"#', $html), 'exactly one reset link, nowhere else on the page');
    }
}
