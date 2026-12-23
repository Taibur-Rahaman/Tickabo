<?php

namespace Tests\Feature\BriefN;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Brief N item 11 (Lane E) — Team/staff, BOTH processes:
 * (a) organizer creates staff per gate (generated login ID + password shown
 *     once, printable slip data, assignment ready beforehand, phone binds on
 *     first sign-in, reset/freeze/unfreeze);
 * (b) staff self-register -> pending -> organizer accept (gate assigned) or
 *     reject; pending/rejected cannot enter Staff/scanner.
 * Brief M freeze/auto-freeze/no-delete preserved. Generated passwords are
 * asserted by shape/hash only — never printed.
 */
class LaneEStaffTeamTest extends TestCase
{
    use RefreshDatabase;

    private function staffLogin(string $email, string $password)
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/auth/login', ['email' => $email, 'password' => $password, 'portal' => 'staff']);
    }

    private function createStaff($owner, $event, $gate, array $extra = []): array
    {
        $res = $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/team", ['gate_id' => $gate->id] + $extra)
            ->assertCreated()->assertHeader('Cache-Control', 'no-store, private');

        return $res->json('data.slips');
    }

    public function test_organizer_creates_staff_login_works_gate_assignment_ready_and_phone_claims(): void
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        [$event, $gate] = $this->publishedEvent($org);

        $slips = $this->createStaff($owner, $event, $gate, ['name' => 'Rahim', 'count' => 2, 'auto_freeze_days' => 3]);
        $this->assertCount(2, $slips);
        $slip = $slips[0];
        // Slip carries everything printable: event, gate, ID, password, login URL.
        $this->assertSame($event->public_code, $slip['event']['code']);
        $this->assertSame($gate->name, $slip['gate']['name']);
        $this->assertStringEndsWith('@staff.tickabo.local', $slip['login_id']);
        $this->assertGreaterThanOrEqual(16, strlen($slip['password']));
        $this->assertStringContainsString('/login?tab=staff', $slip['login_url']);
        $this->assertNotSame($slips[0]['login_id'], $slips[1]['login_id']);
        $this->assertNotSame($slips[0]['password'], $slips[1]['password']);

        // Assignment ready beforehand: active, gate set, no device yet, auto-freeze grace kept.
        $this->assertDatabaseHas('staff_assignments', [
            'id' => $slip['assignment_id'], 'user_id' => $slip['user_id'], 'event_id' => $event->id,
            'gate_id' => $gate->id, 'device_id' => null, 'status' => 'active', 'auto_freeze_days' => 3,
        ]);
        $this->assertDatabaseHas('staff_team_requests', [
            'user_id' => $slip['user_id'], 'source' => 'organizer_created', 'status' => 'active',
        ]);

        // Staff logs in via Staff tab -> scanner, assignment visible.
        $token = $this->staffLogin($slip['login_id'], $slip['password'])
            ->assertOk()->assertJsonPath('portal', 'staff')->assertJsonPath('home', '/scanner')->json('token');
        $this->app['auth']->forgetGuards();
        $mine = $this->withToken($token)->getJson('/api/scanner/assignments')->assertOk()->json('data');
        $this->assertCount(1, $mine);
        $this->assertSame($gate->id, $mine[0]['gate']['id']);
        $this->assertNull($mine[0]['device']);

        // First sign-in binds this phone (device approved at once, token once).
        $kp = sodium_crypto_sign_keypair();
        $this->app['auth']->forgetGuards();
        $claim = $this->withToken($token)->postJson("/api/scanner/assignments/{$slip['assignment_id']}/claim-device", [
            'public_key' => base64_encode(sodium_crypto_sign_publickey($kp)), 'device_name' => 'Rahim phone',
        ])->assertOk()->assertJsonPath('data.gate.id', $gate->id)->assertJsonPath('data.device.status', 'approved');
        $this->assertNotEmpty($claim->json('data.device_token'));
        $this->assertDatabaseHas('staff_assignments', ['id' => $slip['assignment_id'], 'device_id' => $claim->json('data.device.id')]);
        // A second phone cannot re-claim the bound assignment.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson("/api/scanner/assignments/{$slip['assignment_id']}/claim-device", [])
            ->assertUnprocessable();
    }

    public function test_password_hashed_not_plain_in_db_audit_or_listing(): void
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        [$event, $gate] = $this->publishedEvent($org);
        $slip = $this->createStaff($owner, $event, $gate)[0];

        $stored = DB::table('users')->where('id', $slip['user_id'])->value('password');
        $this->assertNotSame($slip['password'], $stored);
        $this->assertTrue(Hash::check($slip['password'], $stored));
        $this->assertStringNotContainsString($slip['password'], json_encode(DB::table('audit_logs')->get()));
        $this->assertStringNotContainsString($slip['password'], json_encode(DB::table('staff_team_requests')->get()));

        // Listing never re-shows a password.
        $list = $this->actingAs($owner, 'sanctum')->getJson("/api/organizer/events/{$event->id}/team")
            ->assertOk()->assertJsonPath('data.0.user.email', $slip['login_id']);
        $this->assertStringNotContainsString($slip['password'], $list->getContent());
        $this->assertStringNotContainsString('"password"', $list->getContent());
    }

    public function test_other_organizer_cannot_manage_team_and_reset_rotates_password(): void
    {
        $orgA = $this->organizer('A');
        $orgB = $this->organizer('B');
        $ownerA = $this->user(Role::ORGANIZER, $orgA->id);
        $ownerB = $this->user(Role::ORGANIZER, $orgB->id);
        [$event, $gate] = $this->publishedEvent($orgA);
        $slip = $this->createStaff($ownerA, $event, $gate)[0];

        $this->actingAs($ownerB, 'sanctum')->getJson("/api/organizer/events/{$event->id}/team")->assertForbidden();
        $this->actingAs($ownerB, 'sanctum')->postJson("/api/organizer/events/{$event->id}/team", ['gate_id' => $gate->id])->assertForbidden();
        $this->actingAs($ownerB, 'sanctum')->postJson("/api/organizer/events/{$event->id}/team/{$slip['assignment_id']}/reset-password")->assertForbidden();
        $this->actingAs($ownerB, 'sanctum')->postJson("/api/organizer/events/{$event->id}/team/members/{$slip['user_id']}/freeze")->assertForbidden();
        $this->assertFalse(User::findOrFail($slip['user_id'])->isStaffFrozen());

        // Owner resets: new password shown once, old one dead, new one signs in.
        $new = $this->actingAs($ownerA, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/team/{$slip['assignment_id']}/reset-password")
            ->assertOk()->json('data.slip');
        $this->assertNotSame($slip['password'], $new['password']);
        $this->staffLogin($slip['login_id'], $slip['password'])->assertUnauthorized();
        $this->staffLogin($slip['login_id'], $new['password'])->assertOk()->assertJsonPath('home', '/scanner');
    }

    public function test_self_register_pending_blocked_accept_enables_scanner(): void
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        [$event, $gate] = $this->publishedEvent($org);

        $res = $this->postJson('/api/staff/register', [
            'name' => 'Karim Staff', 'phone' => '01712345678', 'email' => 'karim.staff@example.com',
            'password' => 'KarimPass!234', 'event_code' => $event->public_code, 'gate_id' => $gate->id,
        ])->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonMissingPath('token');
        $requestId = $res->json('data.id');

        // Pending: Staff tab refused, no assignment.
        $this->staffLogin('karim.staff@example.com', 'KarimPass!234')->assertForbidden()->assertJsonMissingPath('token');
        $user = User::where('email', 'karim.staff@example.com')->firstOrFail();
        $this->assertDatabaseMissing('staff_assignments', ['user_id' => $user->id]);

        // Organizer sees the pending request and accepts with a gate.
        $this->actingAs($owner, 'sanctum')->getJson("/api/organizer/events/{$event->id}/team")
            ->assertOk()->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.requested_gate.id', $gate->id);
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/team/requests/{$requestId}/accept", ['gate_id' => $gate->id])
            ->assertOk()->assertJsonPath('data.status', 'active');

        // Accepted: Staff login works, gate assignment ready, phone can claim.
        $token = $this->staffLogin('karim.staff@example.com', 'KarimPass!234')
            ->assertOk()->assertJsonPath('home', '/scanner')->json('token');
        $this->app['auth']->forgetGuards();
        $mine = $this->withToken($token)->getJson('/api/scanner/assignments')->assertOk()->json('data');
        $this->assertCount(1, $mine);
        $this->assertSame($gate->id, $mine[0]['gate']['id']);
        $this->assertNull($mine[0]['device']);

        // Organizer cannot reset a self-registered person's own password.
        $assignmentId = $mine[0]['assignment_id'];
        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/team/{$assignmentId}/reset-password")
            ->assertUnprocessable();
    }

    public function test_self_register_reject_blocked_and_other_organizer_cannot_decide(): void
    {
        $orgA = $this->organizer('A');
        $orgB = $this->organizer('B');
        $ownerA = $this->user(Role::ORGANIZER, $orgA->id);
        $ownerB = $this->user(Role::ORGANIZER, $orgB->id);
        [$event, $gate] = $this->publishedEvent($orgA);

        $requestId = $this->postJson('/api/staff/register', [
            'name' => 'Reject Me', 'phone' => '01812345678', 'email' => 'reject.me@example.com',
            'password' => 'RejectPass!234', 'event_code' => $event->public_code,
        ])->assertCreated()->json('data.id');

        $this->actingAs($ownerB, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/team/requests/{$requestId}/accept", ['gate_id' => $gate->id])
            ->assertForbidden();
        $this->actingAs($ownerB, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/team/requests/{$requestId}/reject", [])
            ->assertForbidden();

        $this->actingAs($ownerA, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/team/requests/{$requestId}/reject", ['reason' => 'Gate full'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');

        // Rejected: still cannot enter Staff/scanner; record kept, nothing deleted.
        $this->staffLogin('reject.me@example.com', 'RejectPass!234')->assertForbidden()->assertJsonMissingPath('token');
        $this->assertDatabaseHas('staff_team_requests', ['id' => $requestId, 'status' => 'rejected']);
        $this->assertDatabaseHas('users', ['email' => 'reject.me@example.com']);
        // Decided requests cannot be re-decided.
        $this->actingAs($ownerA, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/team/requests/{$requestId}/accept", ['gate_id' => $gate->id])
            ->assertUnprocessable();
    }

    public function test_freeze_still_blocks_created_staff_and_unfreeze_restores_records_kept(): void
    {
        $org = $this->organizer();
        $owner = $this->user(Role::ORGANIZER, $org->id);
        [$event, $gate] = $this->publishedEvent($org);
        $slip = $this->createStaff($owner, $event, $gate)[0];
        $this->staffLogin($slip['login_id'], $slip['password'])->assertOk();

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/team/members/{$slip['user_id']}/freeze", ['reason' => 'Shift over'])
            ->assertOk()->assertJsonPath('data.staff_frozen', true);
        $this->staffLogin($slip['login_id'], $slip['password'])
            ->assertForbidden()->assertJsonPath('staff_frozen', true);
        // No-delete: account, assignment and team record all remain.
        $this->assertDatabaseHas('users', ['id' => $slip['user_id']]);
        $this->assertDatabaseHas('staff_assignments', ['id' => $slip['assignment_id'], 'status' => 'active']);
        $this->assertDatabaseHas('staff_team_requests', ['user_id' => $slip['user_id'], 'status' => 'active']);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/organizer/events/{$event->id}/team/members/{$slip['user_id']}/unfreeze")
            ->assertOk()->assertJsonPath('data.staff_frozen', false);
        $this->staffLogin($slip['login_id'], $slip['password'])->assertOk()->assertJsonPath('home', '/scanner');
    }

    public function test_team_ui_and_staff_register_page_present(): void
    {
        $html = $this->get('/staff-register')->assertOk()->getContent();
        $this->assertStringContainsString('staffRegisterForm', $html);
        $this->assertStringContainsString('EV-XXXXXX', $html);

        $login = $this->get('/login')->assertOk()->getContent();
        $this->assertStringContainsString('/staff-register', $login);
        $this->assertSame(1, substr_count($login, '<form'), 'login stays one form (Brief M)');

        $dash = file_get_contents(resource_path('views/organizer-dashboard.blade.php'));
        $this->assertStringContainsString('teamForm', $dash);
        $this->assertStringContainsString('@media print', $dash);
        $this->assertStringContainsString('staff-slip', $dash);
        $js = file_get_contents(public_path('organizer-assets/dashboard.js'));
        $this->assertStringContainsString('showSlips', $js);
        $this->assertStringContainsString('/team/requests/', $js);
        $scanner = file_get_contents(public_path('scanner-assets/app.js'));
        $this->assertStringContainsString('claim-device', $scanner);
    }
}
