<?php

namespace Tests\Feature\BriefM;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Brief M (2026-12-22): ONE /login page, top switch User | Organizer | Admin | Staff over
 * ONE form; homepage Organizer Login button; server refuses a correct password on the
 * wrong tab; staff lands on the scanner; scanner never opens without staff sign-in;
 * staff freeze (admin + own-event organizer, manual + auto after event-end grace),
 * records retained, unfreeze restores sign-in.
 */
class LoginSwitchStaffFreezeTest extends TestCase
{
    use RefreshDatabase;

    private function login(User $u, string $portal)
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/auth/login', ['email' => $u->email, 'password' => 'password', 'portal' => $portal]);
    }

    public function test_login_page_has_four_tab_switch_one_form_and_homepage_organizer_button(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();
        foreach (['user', 'organizer', 'admin', 'staff'] as $tab) {
            $this->assertStringContainsString('data-login-tab="'.$tab.'"', $html);
        }
        $this->assertSame(1, substr_count($html, '<form'), 'one form for every tab');
        $this->assertStringNotContainsString('href="/login?tab=admin"', $html);

        $home = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('href="/login?tab=organizer"', $home, 'homepage Organizer Login button');
        $this->assertStringContainsString('Organizer Login', $home);
        $this->assertStringNotContainsString('tab=admin', $home, 'no admin button on the homepage');
    }

    public function test_each_tab_signs_in_its_own_role_and_lands_correctly(): void
    {
        $org = $this->organizer();
        $cases = [
            [$this->user(Role::CUSTOMER), 'user', 'customer', '/account'],
            [$this->user(Role::ORGANIZER, $org->id), 'organizer', 'organizer', '/organizer'],
            [$this->user(Role::ADMIN), 'admin', 'admin', '/admin'],
            [$this->user(Role::STAFF), 'staff', 'staff', '/scanner'],
        ];
        foreach ($cases as [$user, $tab, $portal, $home]) {
            $this->login($user, $tab)->assertOk()
                ->assertJsonPath('portal', $portal)
                ->assertJsonPath('home', $home);
        }
    }

    public function test_wrong_tab_correct_password_is_refused_with_switch_message_and_no_session(): void
    {
        $org = $this->organizer();
        $customer = $this->user(Role::CUSTOMER);
        $organizer = $this->user(Role::ORGANIZER, $org->id);
        $admin = $this->user(Role::SUPER_ADMIN);
        $staff = $this->user(Role::STAFF);

        foreach ([[$customer, 'organizer'], [$customer, 'admin'], [$customer, 'staff'],
            [$organizer, 'user'], [$organizer, 'admin'], [$admin, 'organizer'], [$admin, 'user'],
            [$staff, 'user'], [$staff, 'organizer']] as [$user, $tab]) {
            $this->login($user, $tab)->assertForbidden()->assertJsonMissingPath('token')
                ->assertJsonPath('message', fn ($m) => str_contains($m, 'tab') || str_contains($m, 'apply'));
        }
        $this->assertSame(0, DB::table('personal_access_tokens')->count(), 'no session from a wrong tab');
    }

    public function test_scanner_app_blocked_without_staff_sign_in(): void
    {
        $customer = $this->user(Role::CUSTOMER);
        $token = $this->login($customer, 'user')->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->get('/scanner/app')->assertForbidden();

        $staff = $this->user(Role::STAFF);
        $staffToken = $this->login($staff, 'staff')->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($staffToken)->get('/scanner/app')->assertOk();

        // The scanner shell script sends a signed-out visitor to the Staff tab.
        $js = file_get_contents(public_path('scanner-assets/app.js'));
        $this->assertStringContainsString("/login?tab=staff&next=/scanner", $js);
    }

    public function test_organizer_freezes_own_staff_login_blocked_records_kept_unfreeze_restores(): void
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        [$event, $gate] = $this->publishedEvent($org);
        $staff = $this->user(Role::STAFF);
        $assignment = $this->assign($staff, $event, $gate, $this->device()['device']);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/staff/{$assignment->id}/freeze", ['reason' => 'Shift over'])
            ->assertOk()->assertJsonPath('data.staff_frozen', true);

        $this->login($staff, 'staff')->assertForbidden()
            ->assertJsonPath('staff_frozen', true)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'frozen'));
        // Nothing deleted: assignment + account remain.
        $this->assertDatabaseHas('staff_assignments', ['id' => $assignment->id, 'user_id' => $staff->id]);
        $this->assertDatabaseHas('users', ['id' => $staff->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'staff.frozen', 'resource_id' => $staff->id]);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/staff/{$assignment->id}/unfreeze")
            ->assertOk()->assertJsonPath('data.staff_frozen', false);
        $this->login($staff, 'staff')->assertOk()->assertJsonPath('home', '/scanner');
    }

    public function test_organizer_cannot_freeze_another_organizers_staff_but_admin_can(): void
    {
        $orgA = $this->organizer('A');
        $orgB = $this->organizer('B');
        $ownerB = $this->user(Role::ORGANIZER, $orgB->id);
        [$event, $gate] = $this->publishedEvent($orgA);
        $staff = $this->user(Role::STAFF);
        $assignment = $this->assign($staff, $event, $gate, $this->device()['device']);

        $this->actingAs($ownerB, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/staff/{$assignment->id}/freeze")
            ->assertForbidden();
        $this->assertFalse($staff->refresh()->isStaffFrozen());

        $admin = $this->user(Role::SUPER_ADMIN);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/staff/{$staff->id}/freeze", ['reason' => 'Admin freeze'])
            ->assertOk()->assertJsonPath('data.staff_frozen', true);
        $this->login($staff, 'staff')->assertForbidden();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/staff/{$staff->id}/unfreeze")
            ->assertOk()->assertJsonPath('data.staff_frozen', false);
        $this->login($staff, 'staff')->assertOk();
    }

    public function test_auto_freeze_after_event_end_plus_grace_days(): void
    {
        $org = $this->organizer();
        [$event, $gate] = $this->publishedEvent($org);
        $event->forceFill(['starts_at' => now()->subDays(5), 'ends_at' => now()->subDays(5)->addHours(4)])->save();
        $staff = $this->user(Role::STAFF);
        $assignment = $this->assign($staff, $event, $gate, $this->device()['device']);
        $assignment->forceFill(['auto_freeze_days' => 2])->save();

        // Event ended 5 days ago, grace 2 days: due — sign-in freezes then refuses.
        $this->login($staff, 'staff')->assertForbidden()->assertJsonPath('staff_frozen', true);
        $this->assertTrue($staff->refresh()->isStaffFrozen());
        $this->assertDatabaseHas('staff_assignments', ['id' => $assignment->id]);
    }

    public function test_no_auto_freeze_within_grace(): void
    {
        $org = $this->organizer();
        [$event, $gate] = $this->publishedEvent($org);
        $event->forceFill(['starts_at' => now()->subHours(6), 'ends_at' => now()->subHours(2)])->save();
        $staff = $this->user(Role::STAFF);
        $assignment = $this->assign($staff, $event, $gate, $this->device()['device']);
        $assignment->forceFill(['auto_freeze_days' => 3])->save();

        $this->login($staff, 'staff')->assertOk()->assertJsonPath('home', '/scanner');
        $this->assertFalse($staff->refresh()->isStaffFrozen());
    }
}
