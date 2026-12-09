<?php

namespace Tests\Feature\BriefF;

use App\Modules\Audit\Services\HistoryPresenter;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brief F Group F (points 7, 14, 18): one console shell for the admin and organizer pages.
 *
 * Point 7 — the History page showed "Page 1 of 3 · 63 entries" with zero rows. The table lives
 * inside the signed-in mount, but history.js computed its columns once at script load from the
 * anonymous shell, where the table does not exist — so every row was built with zero cells. The
 * fix reads the columns from the live table on every load. These tests pin the contract the
 * script relies on (the signed-in shell's thead carries data-col in HistoryPresenter::COLUMNS
 * order) and document the hazard (the anonymous shell has no table at all).
 *
 * Point 14 — Refund requests and Payout requests live inside /admin now, in the same console
 * shell as the dashboard. The old top-level URLs stay for organizers and bookmarks.
 *
 * Point 18 — the home page editor is in the same console shell, the Featured slider warns when
 * nothing is picked, and the Texts save bar is always visible.
 */
class GroupFShellTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        return $this->user(Role::SUPER_ADMIN);
    }

    private function organizerUser(): User
    {
        return $this->user(Role::ORGANIZER, $this->organizer('Dhaka Live')->id);
    }

    // ------------------------------------------------------------------ point 7

    public function test_the_signed_in_history_shell_carries_the_table_columns_the_script_reads(): void
    {
        $html = $this->panelPage('/organizer/history', $this->organizerUser())->assertOk()->getContent();

        preg_match_all('#<th[^>]*data-col="([^"]+)"[^>]*>(.*?)</th>#s', $html, $m);
        $this->assertSame(
            array_keys(HistoryPresenter::COLUMNS),
            $m[1],
            'the signed-in shell\'s thead carries data-col in HistoryPresenter::COLUMNS order — the contract history.js reads from the live DOM',
        );
        $this->assertSame(array_values(HistoryPresenter::COLUMNS), array_map('strip_tags', $m[2]));
    }

    public function test_the_anonymous_history_shell_has_no_history_table(): void
    {
        // The hazard behind point 7: the table only exists after sign-in, so a script that reads
        // its columns at load time reads nothing. The page still renders the login shell.
        $html = $this->get('/organizer/history')->assertOk()->getContent();
        $this->assertStringNotContainsString('id="historyTable"', $html);
        $this->assertStringNotContainsString('data-col=', $html);
        $this->assertStringContainsString('id="loginForm"', $html);
    }

    public function test_history_js_reads_its_columns_from_the_live_table_on_every_load(): void
    {
        $js = file_get_contents(public_path('history-assets/history.js'));
        $this->assertStringNotContainsString('COLS = Array.from', $js, 'no load-time column snapshot');
        $this->assertStringContainsString('function cols()', $js);
        $this->assertStringContainsString('cols()', $js);
    }

    public function test_the_signed_in_history_shell_is_the_organizer_console(): void
    {
        $html = $this->panelPage('/organizer/history', $this->organizerUser())->assertOk()->getContent();

        $this->assertSame(15, substr_count($html, 'class="side-link'), 'the organizer sidebar: 15 links');
        $this->assertSame(4, substr_count($html, 'class="side-group'), 'the organizer sidebar: 4 groups');
        $this->assertStringContainsString('<a class="btn small" href="/organizer/history" aria-current="page">History</a>', $html);
        $this->assertStringContainsString('id="topSearch"', $html);
        $this->assertStringContainsString('id="bellBtn"', $html);
        $this->assertStringContainsString('id="sideName"', $html);
        $this->assertStringContainsString('id="historyTable"', $html);
        $this->assertStringContainsString('/panel-assets/console.css', $html);
        $this->assertStringNotContainsString('nav.js', $html, 'the console shell does not load the old nav strip');
    }

    // ------------------------------------------------------------------ point 14

    public function test_the_admin_refund_and_payout_pages_are_console_shells(): void
    {
        foreach (['/admin/refund-requests' => 'id="queueTable"', '/admin/payout-requests' => 'id="payoutTable"'] as $url => $table) {
            $html = $this->panelPage($url, $this->superAdmin())->assertOk()->getContent();
            $this->assertStringContainsString($table, $html, "signed-in admin on {$url}");
            $this->assertSame(22, substr_count($html, 'class="side-link'), "the admin sidebar on {$url}: 22 links");
            $this->assertSame(6, substr_count($html, 'class="side-group'), "the admin sidebar on {$url}: 6 groups");
            $this->assertStringContainsString('<a class="side-link" href="'.$url.'" aria-current="page">', $html, "the sidebar item for {$url} is current");
            $this->assertStringContainsString('id="topSearch"', $html);
            $this->assertStringContainsString('id="bellBtn"', $html);
            $this->assertStringContainsString('/panel-assets/console.css', $html);
            $this->assertStringNotContainsString('nav.js', $html, 'the console shell does not load the old nav strip');

            // Anonymous: the login shell only, no queue markup, no sidebar.
            $anon = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString('id="loginForm"', $anon);
            $this->assertStringNotContainsString($table, $anon);
            $this->assertStringNotContainsString('class="side-link', $anon);
        }
    }

    public function test_an_organizer_is_refused_the_admin_queue_pages(): void
    {
        // Brief E §5: the portal middleware is the gate. A token issued for the organizer portal
        // gets 403 on the admin pages; a token issued for the admin portal gets in. (A wildcard
        // token made in code is not tied to a portal and passes the middleware by design — the
        // admin dashboard behaves the same way.)
        $organizerToken = $this->organizerUser()->createToken('portal-test', ['portal:organizer'])->plainTextToken;
        foreach (['/admin/refund-requests', '/admin/payout-requests'] as $url) {
            $this->withToken($organizerToken)->get($url, ['X-Tickabo-Panel' => 'mount'])->assertForbidden();
            $this->withoutToken();
            $this->app['auth']->forgetGuards();
        }

        $adminToken = $this->superAdmin()->createToken('portal-test', ['portal:admin'])->plainTextToken;
        foreach (['/admin/refund-requests', '/admin/payout-requests'] as $url) {
            $this->withToken($adminToken)->get($url, ['X-Tickabo-Panel' => 'mount'])->assertOk();
            $this->withoutToken();
            $this->app['auth']->forgetGuards();
        }
    }

    public function test_an_account_outside_a_pages_area_gets_its_markup_plain_never_the_other_sides_sidebar(): void
    {
        // $signedIn is true for any active account with a bearer token, so the console sidebar is
        // gated on $navArea, not on sign-in: a customer on the history page (or the admin queues,
        // or an organizer on the home page editor) gets the page markup plain, never the sidebar.
        $customer = $this->user(Role::CUSTOMER);
        $html = $this->panelPage('/organizer/history', $customer)->assertOk()->getContent();
        $this->assertStringNotContainsString('class="side-link', $html, 'no organizer sidebar for a customer');
        $this->assertStringContainsString('id="historyTable"', $html, 'the history markup itself still renders');

        $html = $this->panelPage('/admin/refund-requests', $customer)->assertOk()->getContent();
        $this->assertStringNotContainsString('class="side-link', $html, 'no admin sidebar for a customer');
        $this->assertStringContainsString('id="queueTable"', $html);

        $html = $this->panelPage('/admin/payout-requests', $customer)->assertOk()->getContent();
        $this->assertStringNotContainsString('class="side-link', $html, 'no admin sidebar for a customer');
        $this->assertStringContainsString('id="payoutTable"', $html);

        $html = $this->panelPage('/admin/homepage', $this->organizerUser())->assertOk()->getContent();
        $this->assertStringNotContainsString('class="side-link', $html, 'no admin sidebar for an organizer on the editor');
        $this->assertStringContainsString('id="textGroups"', $html, 'the editor markup itself still renders');
    }

    public function test_the_old_queue_urls_still_work(): void
    {
        // The old refund page is still the organizer's entry point; the old payout page still
        // renders its shell for an admin (the script moves them to /admin after sign-in).
        $html = $this->panelPage('/refund-requests', $this->organizerUser())->assertOk()->getContent();
        $this->assertStringContainsString('id="queueTable"', $html);
        $this->assertStringNotContainsString('class="side-link', $html, 'the old refund shell keeps the plain nav strip, not the console sidebar');

        $html = $this->panelPage('/payout-requests', $this->superAdmin())->assertOk()->getContent();
        $this->assertStringContainsString('id="payoutTable"', $html);
    }

    public function test_the_queue_scripts_move_an_admin_to_the_admin_urls_after_sign_in(): void
    {
        $refund = file_get_contents(public_path('refund-assets/refund-queue.js'));
        $this->assertStringContainsString("window.location.replace('/admin/refund-requests')", $refund);
        $payout = file_get_contents(public_path('payout-assets/payout-requests.js'));
        $this->assertStringContainsString("window.location.replace('/admin/payout-requests')", $payout);
    }

    // ------------------------------------------------------------------ point 18

    public function test_the_homepage_editor_is_a_console_shell(): void
    {
        $html = $this->panelPage('/admin/homepage', $this->superAdmin())->assertOk()->getContent();
        foreach (['textGroups', 'siteSlots', 'socialForm', 'featuredList', 'sectionsForm', 'featuredWarning', 'textSavebar'] as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, "signed-in editor contains {$id}");
        }
        $this->assertSame(22, substr_count($html, 'class="side-link'), 'the admin sidebar on the editor: 22 links');
        $this->assertStringContainsString('<a class="side-link" href="/admin/homepage" aria-current="page">', $html);
        $this->assertStringContainsString('Nothing here saves itself', $html, 'the Texts tab says how texts save');
        $this->assertStringContainsString('/panel-assets/console.css', $html);
        $this->assertStringNotContainsString('data-panel-nav', $html, 'no old nav strip on the editor');
        $this->assertStringNotContainsString('nav.js', $html);

        $anon = $this->get('/admin/homepage')->assertOk()->getContent();
        $this->assertStringContainsString('id="loginForm"', $anon);
        foreach (['textGroups', 'siteSlots', 'socialForm', 'featuredList', 'sectionsForm'] as $id) {
            $this->assertStringNotContainsString('id="'.$id.'"', $anon, "anonymous shell has no {$id}");
        }
        $this->assertStringNotContainsString('data-panel-nav', $anon);
    }

    public function test_the_homepage_api_empty_states_are_already_clear(): void
    {
        $res = $this->actingAs($this->superAdmin(), 'sanctum')->getJson('/api/admin/homepage')->assertOk();
        $this->assertFalse($res->json('data.artwork.hero_background.has_upload'), 'no hero background uploaded');
        $this->assertSame(['', '', '', ''], array_column($res->json('data.social'), 'url'), 'no social links set');
    }

    public function test_homepage_js_warns_when_the_featured_slider_is_on_with_nothing_picked_and_always_shows_the_save_bar(): void
    {
        $js = file_get_contents(public_path('admin-assets/homepage.js'));
        $this->assertStringContainsString('No event picked', $js);
        $this->assertStringContainsString('Featured events slider is on', $js);
        $this->assertStringContainsString("featuredWarning", $js);
        $this->assertStringContainsString("All texts saved", $js);
        $this->assertStringContainsString("\$('textSavebar').hidden = false;", $js, 'the save bar is always visible');
        $this->assertStringContainsString("\$('textSave').disabled = n === 0;", $js, 'Save is disabled while nothing is dirty');
    }

    // ------------------------------------------------------------------ the dashboards kept their sidebars

    public function test_the_dashboards_still_render_the_same_sidebars(): void
    {
        $admin = $this->panelPage('/admin', $this->superAdmin())->assertOk()->getContent();
        $this->assertSame(22, substr_count($admin, 'class="side-link'), 'the admin dashboard sidebar: 22 links');
        $this->assertSame(6, substr_count($admin, 'class="side-group'), 'the admin dashboard sidebar: 6 groups');

        $org = $this->panelPage('/organizer', $this->organizerUser())->assertOk()->getContent();
        $this->assertSame(15, substr_count($org, 'class="side-link'), 'the organizer dashboard sidebar: 15 links');
        $this->assertSame(4, substr_count($org, 'class="side-group'), 'the organizer dashboard sidebar: 4 groups');
    }
}
