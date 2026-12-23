<?php

namespace Tests\Feature;

use App\Modules\Identity\Models\OrganizerApplication;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Phase 3.2 (OD-037): organizer applicant pages — the applicant status + upload page
 * (GET /organizer-application) and the admin review queue (GET /admin/organizer-applications).
 * Shell assertions only, as in RefundRequestQueueTest: the pages hold no data, set no cookies,
 * and run their shipped scripts (token in memory only, no Web Storage, no external URLs).
 */
class OrganizerApplicationPagesTest extends TestCase
{
    use RefreshDatabase;

    private function applicant(): User
    {
        return $this->user(Role::CUSTOMER);
    }

    private function submitFor(User $user): OrganizerApplication
    {
        Storage::fake('local');
        $this->actingAs($user, 'sanctum')->postJson('/api/organizer-applications', [
            'document_type' => 'nid',
            'document' => UploadedFile::fake()->image('nid.jpg'),
        ])->assertCreated();

        return OrganizerApplication::query()->where('user_id', $user->id)->firstOrFail();
    }

    public function test_applicant_page_renders_a_shell_with_no_data_no_cookie_and_strict_headers(): void
    {
        $res = $this->get('/organizer-application')->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $csp = $res->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringContainsString("connect-src 'self'", $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
        $res->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertEmpty($res->headers->getCookies(), 'the page sets no cookies (bearer token only)');

        $html = $res->getContent();
        $this->assertStringContainsString('id="loginForm"', $html);
        // PATCH-13: an anonymous visitor gets the login shell only; the panel markup comes with a bearer token.
        $this->assertStringContainsString('<meta name="tickabo-session" content="shell">', $html);
        $this->assertStringNotContainsString('id="uploadForm"', $html, 'no panel markup in the anonymous shell');
        $html = $this->panelPage('/organizer-application', $this->user(Role::CUSTOMER))->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="tickabo-session" content="signed-in">', $html);
        $this->assertStringContainsString('id="uploadForm"', $html);
        $this->assertStringContainsString('id="docFile"', $html);
        $this->assertStringContainsString('/applicant-assets/organizer-application.js', $html);
        $this->assertStringContainsString('/applicant-assets/organizer-application.css', $html);
        $this->assertStringContainsString('Forgot your password?', $html);
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, 'no inline scripts (CSP)');
        $this->assertStringNotContainsString('localStorage', file_get_contents(public_path('applicant-assets/organizer-application.js')));
        $this->assertStringNotContainsString('sessionStorage', file_get_contents(public_path('applicant-assets/organizer-application.js')));
        $this->assertStringContainsString("'/organizer-applications/mine'", file_get_contents(public_path('applicant-assets/organizer-application.js')));
        $this->assertStringContainsString("'/organizer-applications'", file_get_contents(public_path('applicant-assets/organizer-application.js')));
        $this->assertDoesNotMatchRegularExpression('#https?://#', file_get_contents(public_path('applicant-assets/organizer-application.js')), 'no external URLs in the script');
    }

    public function test_applicant_page_versions_all_three_asset_links_from_content_hash(): void
    {
        // Brief G §A + Brief K2: the version is the sha256 content hash of the three
        // files, so any asset change busts the cache; .apply-wrap stays 960px.
        $expected = \App\Support\AssetVersion::forPaths(array_map(
            fn ($f) => public_path($f),
            ['history-assets/history.css', 'applicant-assets/organizer-application.css', 'applicant-assets/organizer-application.js'],
        ));
        $this->assertNotSame('0', $expected);

        $html = $this->panelPage('/organizer-application', $this->user(Role::CUSTOMER))->assertOk()->getContent();
        $this->assertStringContainsString('/history-assets/history.css?v='.$expected, $html);
        $this->assertStringContainsString('/applicant-assets/organizer-application.css?v='.$expected, $html);
        $this->assertStringContainsString('/applicant-assets/organizer-application.js?v='.$expected, $html);
        $this->assertDoesNotMatchRegularExpression('#/(history-assets/history|applicant-assets/organizer-application)\.(css|js)(?!\?v=)#', $html, 'no unversioned asset link remains');

        $css = file_get_contents(public_path('applicant-assets/organizer-application.css'));
        $this->assertStringContainsString('grid-template-columns: minmax(0, 7fr) minmax(0, 5fr)', $css, '1920px two-column layout');
        $this->assertStringContainsString('@media (max-width: 720px)', $css);
        $this->assertStringContainsString('grid-template-columns: minmax(0, 1fr)', $css, 'single column at phone widths');
        $this->assertStringContainsString('.apply-wrap { max-width: 960px;', $css, 'wrap width unchanged (owner decision pending)');
    }

    public function test_queue_page_renders_a_shell_with_no_data_no_cookie_and_strict_headers(): void
    {
        $res = $this->get('/admin/organizer-applications')->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $csp = $res->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self'", $csp);
        $this->assertStringNotContainsString('unsafe-eval', $csp);
        $res->assertHeader('X-Frame-Options', 'DENY')->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertEmpty($res->headers->getCookies(), 'the page sets no cookies (bearer token only)');

        $html = $res->getContent();
        $this->assertStringContainsString('id="loginForm"', $html);
        // PATCH-13: an anonymous visitor gets the login shell only; the panel markup comes with a bearer token.
        $this->assertStringContainsString('<meta name="tickabo-session" content="shell">', $html);
        $this->assertStringNotContainsString('id="queueTable"', $html, 'no panel markup in the anonymous shell');
        $html = $this->panelPage('/admin/organizer-applications', $this->user(Role::SUPER_ADMIN))->assertOk()->getContent();
        $this->assertStringContainsString('<meta name="tickabo-session" content="signed-in">', $html);
        $this->assertStringContainsString('id="queueTable"', $html);
        // Brief H item H-G: the queue header carries a UID column; the rows themselves are
        // rendered by the script from the API, so the shell holds the header only, no UUIDs.
        $this->assertStringContainsString('<th>UID</th>', $html);
        $this->assertStringContainsString('/applicant-assets/organizer-application-queue.js', $html);
        $this->assertStringContainsString('/applicant-assets/organizer-application-queue.css', $html);
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $html, 'no inline scripts (CSP)');
        $js = file_get_contents(public_path('applicant-assets/organizer-application-queue.js'));
        $this->assertStringNotContainsString('localStorage', $js);
        $this->assertStringNotContainsString('sessionStorage', $js);
        $this->assertStringContainsString('/admin/organizer-applications', $js);
        $this->assertStringContainsString("'/document'", $js);
        // Brief H item H-G: every row renders the applicant's account UID in the UID column.
        $this->assertStringContainsString('app.applicant.id', $js);
        $this->assertStringContainsString("'uid'", $js);
        $this->assertStringContainsString('td.colSpan = 7;', $js);
        $this->assertDoesNotMatchRegularExpression('#https?://#', $js, 'no external URLs in the script');
    }

    public function test_pages_leak_no_applicant_data_and_link_to_no_other_panel(): void
    {
        $app = $this->submitFor($this->applicant());
        foreach (['/organizer-application', '/admin/organizer-applications'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString($app->id, $html);
            $this->assertStringNotContainsString('organizer-applications/', $html);
            // No links into any other panel (the asset filenames contain "organizer-application"
            // themselves, so match on href values, not the bare word).
            $this->assertStringNotContainsString('href="/organizer', $html);
            $this->assertStringNotContainsString('href="/admin/', $html);
            $this->assertStringNotContainsString('href="/scanner', $html);
            // Brief N item 2: the applicant page's logo goes to the customer's own account
            // home (exact /account only — no deeper customer-panel links).
            $this->assertStringNotContainsString('href="/account/', $html);
        }
    }
}
