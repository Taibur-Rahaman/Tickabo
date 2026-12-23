<?php

namespace Tests\Feature\BriefO;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BuildsTickabo;
use Tests\TestCase;

/**
 * Brief O (owner order 2026-12-23): ticket-list refresh + queue sync run automatically every
 * 1 minute while the signed-in scanner is open, and Refresh ticket list + Sync buttons sit on
 * the scanner main page above the camera, with last-synced time and queued count.
 */
class ScannerAutoSyncTest extends TestCase
{
    use BuildsTickabo, RefreshDatabase;

    private function staff(): User
    {
        return $this->user(Role::STAFF);
    }

    public function test_refresh_and_sync_buttons_are_on_the_main_page_above_the_camera(): void
    {
        $html = $this->actingAs($this->staff(), 'sanctum')->get('/scanner/app')->assertOk()->getContent();

        foreach (['syncBar', 'refreshListBtn', 'syncNowBtn', 'autoSyncStatus'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, "{$id} is on the scanner main page");
        }
        // Above the camera view, inside the scan (main) section — not buried in Setup/Queue.
        $scan = strpos($html, 'id="view-scan"');
        $bar = strpos($html, 'id="syncBar"');
        $camera = strpos($html, 'class="camera"');
        $queue = strpos($html, 'id="view-queue"');
        $this->assertTrue($scan < $bar && $bar < $camera && $camera < $queue,
            'Refresh/Sync bar sits in the scan section above the camera');
    }

    public function test_signed_out_scanner_still_serves_no_app_shell_or_sync_buttons(): void
    {
        // Staff-login-first / no-shell (Brief M2) is unchanged by Brief O.
        $this->get('/scanner')->assertRedirect('/login?tab=staff&next=/scanner');
        $this->getJson('/scanner/app')->assertUnauthorized();
    }

    public function test_auto_sync_decision_runs_every_minute_and_pauses_safely(): void
    {
        $core = public_path('scanner-assets/core.js');
        $script = <<<'JS'
const C = require(process.argv[1]);
const base = { now: 1000000, lastAttemptAt: 0, signedIn: true, online: true, visible: true, running: false, scanning: false };
const cases = [
  [{}, true, 'due'],
  [{ lastAttemptAt: 1000000 - 59999 }, false, 'not_due'],
  [{ lastAttemptAt: 1000000 - 60000 }, true, 'due'],
  [{ signedIn: false }, false, 'signed_out'],
  [{ online: false }, false, 'offline'],
  [{ visible: false }, false, 'hidden'],
  [{ running: true }, false, 'running'],
  [{ scanning: true }, false, 'scanning'],
];
let fail = 0;
if (C.AUTO_SYNC_INTERVAL_MS !== 60000) { console.error('interval not 60000'); fail++; }
for (const [patch, run, reason] of cases) {
  const d = C.autoSyncDecision({ ...base, ...patch });
  if (d.run !== run || d.reason !== reason) { console.error('case', patch, 'got', d); fail++; }
}
process.exit(fail ? 1 : 0);
JS;
        $cmd = 'node -e '.escapeshellarg($script).' '.escapeshellarg($core).' 2>&1';
        exec($cmd, $out, $rc);
        $this->assertSame(0, $rc, "core autoSyncDecision contract:\n".implode("\n", $out));
    }

    public function test_app_wires_timer_buttons_and_sync_before_refresh(): void
    {
        $js = file_get_contents(public_path('scanner-assets/app.js'));

        // Manual buttons and the timer share one path.
        $this->assertStringContainsString("$('refreshListBtn').addEventListener('click', () => runRefreshSync(true));", $js);
        $this->assertStringContainsString("$('syncNowBtn').addEventListener('click', () => runRefreshSync(true));", $js);
        $this->assertStringContainsString('setInterval(tickAutoSync, AUTO_SYNC_TICK_MS)', $js);
        $this->assertStringContainsString('C.autoSyncDecision({', $js);

        // Queued offline scans sync first, then the ticket list refreshes.
        $syncPos = strpos($js, 'const synced = await sync(manual);');
        $refreshPos = strpos($js, 'await downloadSnapshot(!manual)');
        $this->assertTrue($syncPos !== false && $refreshPos !== false && $syncPos < $refreshPos,
            'queue sync runs before ticket-list refresh');

        // Resume on online/visible; no overlap; never interrupt an active scan.
        $this->assertStringContainsString("window.addEventListener('online', () => { setReachable(true); tickAutoSync();", $js);
        $this->assertStringContainsString('if (S.autoSyncRunning || S.syncing || snapshotDownload) return false;', $js);
        $this->assertStringContainsString('if (S.scanning)', $js);

        // Last-synced time + queued count + failure/retry state are rendered on the main page.
        $this->assertStringContainsString("const el = $('autoSyncStatus');", $js);
        $this->assertStringContainsString('S.queuedCount', $js);
        $this->assertStringContainsString('S.autoSyncFailed', $js);
    }

    public function test_admin_queue_pages_render_only_the_full_width_console(): void
    {
        // Brief O add-on (owner screenshot 2026-12-23): organizer-applications showed the public
        // header on top of a console squeezed into the narrow centred shell column, because the
        // queue scripts never added .console-on (console.css hides .bar/#panelNav and un-narrows
        // .shell-main only under it), unlike payment-gateways/dashboard.
        $super = $this->user(Role::SUPER_ADMIN);
        foreach (['/admin/organizer-applications', '/admin/event-approvals', '/admin/payment-gateways'] as $url) {
            $html = $this->panelPage($url, $super)->assertOk()->getContent();
            $this->assertStringContainsString('<body class="console-on">', $html, $url.' full-width console from first paint');
            $this->assertStringContainsString('class="console"', $html, $url);
            $this->assertStringContainsString('id="topSearch"', $html, $url.' admin topbar');
        }
        // Anonymous shell: no console class, no sidebar.
        $anon = $this->get('/admin/organizer-applications')->assertOk()->getContent();
        $this->assertStringNotContainsString('console-on', $anon);
        $this->assertStringNotContainsString('side-link', $anon);

        // Mount/sign-out path toggles the same class in both queue scripts.
        foreach (['applicant-assets/organizer-application-queue.js', 'approval-assets/event-approvals.js'] as $asset) {
            $js = file_get_contents(public_path($asset));
            $this->assertStringContainsString("if ($('topSearch')) document.body.classList.add('console-on');", $js, $asset);
            $this->assertStringContainsString("document.body.classList.remove('console-on');", $js, $asset);
        }
        // The CSS contract that makes it full-width with no public header.
        $css = file_get_contents(public_path('panel-assets/console.css'));
        $this->assertStringContainsString('.console-on .bar, .console-on #panelNav { display: none !important; }', $css);
        $this->assertStringContainsString('.console-on .shell-main { max-width: none; margin: 0; padding: 0; }', $css);
    }
}
