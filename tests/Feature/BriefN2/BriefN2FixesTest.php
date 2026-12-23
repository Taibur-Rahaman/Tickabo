<?php
namespace Tests\Feature\BriefN2;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Brief N2: live-check defects A-E after Brief N deploy. */
class BriefN2FixesTest extends TestCase
{
    use RefreshDatabase;
    private function as(User $u): static { $this->app['auth']->forgetGuards(); return $this->actingAs($u, 'sanctum'); }

    // A: event owner + platform/super account can view own event orders + payment; other organizer cannot.
    public function test_a_event_orders_and_payment_scope(): void
    {
        $org = $this->organizer('Alpha'); $orgB = $this->organizer('Bravo');
        [$event] = $this->publishedEvent($org);
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $other = $this->user(Role::ORGANIZER, $orgB->id);
        $super = $this->user(Role::SUPER_ADMIN);
        $platformOrganizer = $this->user(Role::ORGANIZER); // platform-scoped assignment, no own scope

        foreach ([$owner, $platformOrganizer] as $u) {
            $this->as($u)->getJson('/api/organizer/orders?event='.$event->id)->assertOk();
            $this->as($u)->getJson('/api/organizer/events/'.$event->id.'/payment-gateways')->assertOk();
        }
        $this->as($other)->getJson('/api/organizer/orders?event='.$event->id)->assertForbidden();
        $this->as($super)->getJson('/api/organizer/events/'.$event->id.'/payment-gateways')->assertOk();
        $this->as($other)->getJson('/api/organizer/events/'.$event->id.'/payment-gateways')->assertNotFound();
    }

    // B: dropdown label field is public_code in payload + JS.
    public function test_b_event_dropdown_uses_public_code(): void
    {
        $org = $this->organizer('Alpha'); [$event] = $this->publishedEvent($org);
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $data = $this->as($owner)->getJson('/api/organizer/events')->assertOk()->json('data');
        $this->assertSame($event->public_code, $data[0]['public_code']);
        $js = file_get_contents(public_path('organizer-assets/dashboard.js'));
        $this->assertStringContainsString("options('allOrdersEvent'", $js);
        $this->assertStringNotContainsString("e.title + ' (' + e.code + ')'", $js);
        $this->assertStringContainsString('e.public_code || e.code', $js);
    }

    // C: Team page carries create-staff form + print slips; backend creates slips.
    public function test_c_team_page_create_staff_ui_and_backend(): void
    {
        $org = $this->organizer('Alpha'); [$event, $gate] = $this->publishedEvent($org);
        $owner = $this->user(Role::ORGANIZER, $org->id);
        $html = $this->panelPage('/organizer', $owner)->assertOk()->getContent();
        foreach (['id="teamPageForm"', 'id="tpEvent"', 'id="tpGate"', '+ Create staff', 'id="tpPrint"', 'Print slips', 'id="inboxCard"'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $js = file_get_contents(public_path('organizer-assets/dashboard.js'));
        $this->assertStringContainsString('loadTeamPage', $js);
        $this->assertStringContainsString("'/team'", $js);
        $r = $this->as($owner)->postJson('/api/organizer/events/'.$event->id.'/team', ['gate_id' => $gate->id, 'count' => 1])->assertCreated();
        $this->assertNotEmpty($r->json('data.slips.0.login_id'));
        $this->assertNotEmpty($r->json('data.slips.0.password'));
    }

    // D: login JS guards wrong-portal next (no Continue loop), clear message + tab preselect.
    public function test_d_login_wrong_role_next_no_loop(): void
    {
        $js = file_get_contents(public_path('panel-assets/unified-login.js'));
        $this->assertStringContainsString('portalForNext', $js);
        $this->assertStringContainsString('but that page needs an', $js);
        $this->assertStringContainsString('mismatch ? homeFor(stored.portal)', $js);
        $this->assertStringContainsString('portalForNext(next) === data.portal', $js);
        $this->get('/login?next=/admin')->assertOk()->assertSee('id="switchAccountBtn"', false);
    }

    // E: both queue pages use admin console sidebar/topbar like payment-gateways.
    public function test_e_admin_queue_pages_use_console(): void
    {
        $super = $this->user(Role::SUPER_ADMIN);
        $dashboard = $this->panelPage('/admin', $super)->assertOk()->getContent();
        preg_match_all('#<a class="side-link" href="([^"]+)"#', $dashboard, $m);
        foreach (['/admin/organizer-applications', '/admin/event-approvals'] as $url) {
            $html = $this->panelPage($url, $super)->assertOk()->getContent();
            preg_match_all('#<a class="side-link" href="([^"]+)"#', $html, $mm);
            $this->assertSame($m[1], $mm[1], $url.' sidebar must match dashboard');
            $this->assertStringContainsString('class="console"', $html);
            $this->assertStringContainsString('id="topSearch"', $html);
            $this->assertStringContainsString('/panel-assets/console.css', $html);
        }
        $anon = $this->get('/admin/organizer-applications')->assertOk()->getContent();
        $this->assertStringNotContainsString('side-link', $anon);
    }
}
