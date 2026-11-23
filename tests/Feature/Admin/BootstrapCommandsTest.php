<?php

namespace Tests\Feature\Admin;

use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Identity\Services\AccessControl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class BootstrapCommandsTest extends TestCase
{
    use RefreshDatabase;

    private function roles(User $user): array
    {
        return UserRoleAssignment::query()->active()->where('user_id', $user->id)->with('role')->get()
            ->map(fn ($a) => $a->role->key.($a->scope_id ? ':'.$a->scope_id : ''))->sort()->values()->all();
    }

    public function test_make_super_admin_creates_user_with_generated_password_and_is_idempotent(): void
    {
        $this->assertSame(0, Artisan::call('tickabo:make-super-admin', ['email' => 'Owner@Tickabo.test', '--name' => 'Owner']));
        $output = Artisan::output();

        $user = User::query()->where('email', 'owner@tickabo.test')->firstOrFail();
        $this->assertSame(['customer', 'super_admin'], $this->roles($user));
        $this->assertTrue(app(AccessControl::class)->isSuperAdmin($user));

        // The generated password is printed once, works, and appears nowhere else.
        $this->assertMatchesRegularExpression('/^\s{2}([A-Za-z0-9]{24})$/m', $output);
        preg_match('/^\s{2}([A-Za-z0-9]{24})$/m', $output, $m);
        $this->assertTrue(Hash::check($m[1], $user->password));
        $this->assertStringContainsString('Change it after the first login', $output);
        $this->assertStringNotContainsString($m[1], json_encode(DB::table('audit_logs')->get()));
        $this->postJson('/api/auth/login', ['email' => 'owner@tickabo.test', 'password' => $m[1]])->assertOk();

        $audit = DB::table('audit_logs')->where('action', 'admin.role_change')->where('resource_id', $user->id)->first();
        $this->assertNull($audit->actor_user_id);
        $this->assertSame('success', $audit->result);
        $meta = json_decode($audit->metadata, true);
        $this->assertSame(['bootstrap', 'super_admin'], [$meta['reason'], $meta['role']]);

        // Second run: no-op success, no new rows, no new password.
        $this->assertSame(0, Artisan::call('tickabo:make-super-admin', ['email' => 'owner@tickabo.test']));
        $this->assertStringContainsString('already a Super Admin', Artisan::output());
        $this->assertSame(1, User::query()->count());
        $this->assertSame(2, UserRoleAssignment::query()->where('user_id', $user->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'admin.role_change')->count());
    }

    public function test_make_super_admin_on_existing_user_only_adds_the_role(): void
    {
        $existing = $this->user(Role::CUSTOMER);
        $hash = $existing->password;

        $this->assertSame(0, Artisan::call('tickabo:make-super-admin', ['email' => $existing->email, '--password' => 'Ignored-Pass-2026']));
        $this->assertStringContainsString('password was NOT changed', Artisan::output());
        $this->assertSame($hash, $existing->fresh()->password);
        $this->assertSame(['customer', 'super_admin'], $this->roles($existing));
    }

    public function test_make_super_admin_rejects_a_weak_password_and_bad_email(): void
    {
        $this->assertNotSame(0, Artisan::call('tickabo:make-super-admin', ['email' => 'a@b.test', '--password' => 'weak']));
        $this->assertNotSame(0, Artisan::call('tickabo:make-super-admin', ['email' => 'not-an-email']));
        $this->assertSame(0, User::query()->count());

        $this->assertSame(0, Artisan::call('tickabo:make-super-admin', ['email' => 'a@b.test', '--password' => 'Strong-Pass-2026']));
        $this->assertTrue(Hash::check('Strong-Pass-2026', User::query()->where('email', 'a@b.test')->value('password')));
        $this->assertStringNotContainsString('Generated password', Artisan::output());
    }

    public function test_make_organizer_creates_organizer_and_scoped_member_idempotently(): void
    {
        $this->assertSame(0, Artisan::call('tickabo:make-organizer', ['name' => 'Dhaka Live Events', '--user-email' => 'rafi@dhakalive.test', '--user-name' => 'Rafi']));
        $org = Organizer::query()->where('name', 'Dhaka Live Events')->firstOrFail();
        $user = User::query()->where('email', 'rafi@dhakalive.test')->firstOrFail();
        $this->assertSame('active', $org->status);
        $this->assertSame('Rafi', $user->name);
        $this->assertSame(['customer', 'organizer:'.$org->id], $this->roles($user));
        $this->assertTrue(app(AccessControl::class)->can($user, 'events.create', $org->id));
        $this->assertFalse(app(AccessControl::class)->can($user, 'events.create', Organizer::create(['name' => 'Other', 'status' => 'active'])->id));

        $this->assertDatabaseHas('audit_logs', ['action' => 'organizer.created', 'resource_id' => $org->id, 'actor_user_id' => null]);
        $roleAudit = DB::table('audit_logs')->where('action', 'admin.role_change')->where('resource_id', $user->id)->first();
        $this->assertSame('bootstrap', json_decode($roleAudit->metadata, true)['reason']);
        $this->assertSame($org->id, json_decode($roleAudit->metadata, true)['organizer_id']);

        // Re-run: same organizer, no duplicate, no new role row.
        $this->assertSame(0, Artisan::call('tickabo:make-organizer', ['name' => 'Dhaka Live Events', '--user-email' => 'rafi@dhakalive.test']));
        $this->assertSame(1, Organizer::query()->where('name', 'Dhaka Live Events')->count());
        $this->assertSame(1, UserRoleAssignment::query()->where('user_id', $user->id)->where('scope_id', $org->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'organizer.created')->count());

        // Without --user-email: organizer only.
        $this->assertSame(0, Artisan::call('tickabo:make-organizer', ['name' => 'Chittagong Shows']));
        $this->assertSame(1, Organizer::query()->where('name', 'Chittagong Shows')->count());
    }

    public function test_bootstrap_commands_are_not_reachable_over_http(): void
    {
        foreach (Route::getRoutes() as $route) {
            $this->assertStringNotContainsString('MakeSuperAdmin', (string) $route->getActionName());
            $this->assertStringNotContainsString('MakeOrganizer', (string) $route->getActionName());
        }
        foreach (['routes/api.php', 'routes/web.php', 'routes/console.php'] as $file) {
            $src = file_get_contents(base_path($file));
            $this->assertStringNotContainsString('make-super-admin', $src);
            $this->assertStringNotContainsString('make-organizer', $src);
        }
    }
}
