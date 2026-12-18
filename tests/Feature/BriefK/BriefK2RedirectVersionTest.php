<?php

namespace Tests\Feature\BriefK;

use App\Support\AssetVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief K2 (2026-12-19): signed-out admin/organizer shells redirect to the unified
 * /login (next= back to the panel) instead of the embedded sign-in form, and every
 * asset stamp is a sha256 content hash (16 chars), never an mtime.
 */
class BriefK2RedirectVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_and_organizer_shells_redirect_signed_out_to_unified_login(): void
    {
        foreach (['admin-assets/admin-dashboard.js', 'organizer-assets/dashboard.js'] as $file) {
            $js = file_get_contents(public_path($file));
            $this->assertStringContainsString("location.replace('/login?next=' + encodeURIComponent(location.pathname))", $js, $file);
            $this->assertStringContainsString('TickaboSession.refusal(401)', $js, $file.': expired sign-in redirects too');
        }
        // Wrong-role gate denial stays on the organizer shell (application state card).
        $org = file_get_contents(public_path('organizer-assets/dashboard.js'));
        $this->assertStringContainsString('signedOut(null, true)', $org);
        // Embedded forms start hidden: no flash before the redirect.
        $this->assertStringContainsString('<section id="view-login" hidden>', $this->get('/admin')->assertOk()->getContent());
        $this->assertStringContainsString('<section id="view-login" class="narrow" hidden>', $this->get('/organizer')->assertOk()->getContent());
    }

    public function test_asset_version_is_content_hash_not_mtime(): void
    {
        $v = AssetVersion::for('panel-assets/session.js');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $v);
        $this->assertSame($v, AssetVersion::for('panel-assets/session.js'), 'stable for unchanged content');
        $this->assertNotSame($v, AssetVersion::for('panel-assets/unified-login.js'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', AssetVersion::for('no-such-asset.js'), 'missing file still stamps');
        // No mtime stamps remain anywhere in app or views.
        foreach (['app', 'resources/views'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir)));
            foreach ($it as $f) {
                if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
                    $this->assertStringNotContainsString('filemtime', file_get_contents($f->getPathname()), $f->getPathname());
                }
            }
        }
    }
}
