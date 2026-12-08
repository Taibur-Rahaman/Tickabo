<?php

namespace Tests\Feature\Auth;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SessionAndPasswordTest extends TestCase
{
    use RefreshDatabase;

    private function bearer(User $user, string $name = 'api'): array
    {
        return ['Authorization' => 'Bearer '.$user->createToken($name)->plainTextToken];
    }

    /** Each request must re-resolve the token, as it would in production. */
    private function as(array $headers): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($headers);
    }

    public function test_me_returns_only_the_callers_own_profile_and_no_secrets(): void
    {
        $org = $this->organizer('Dhaka Live Org');
        $alice = $this->user(Role::ORGANIZER, $org->id);
        $bob = $this->user(Role::CUSTOMER);

        $res = $this->as($this->bearer($alice))->getJson('/api/auth/me')->assertOk()
            ->assertJsonPath('data.id', $alice->id)
            ->assertJsonPath('data.email', $alice->email)
            ->assertJsonPath('data.roles.0.role', 'organizer')
            ->assertJsonPath('data.organizer_memberships.0.id', $org->id)
            ->assertJsonPath('data.organizer_memberships.0.name', 'Dhaka Live Org');
        $this->assertStringNotContainsString($bob->email, $res->getContent());
        $this->assertStringNotContainsString('$2y$', $res->getContent());
        $this->assertArrayNotHasKey('password', $res->json('data'));

        // Query-string or body ids are ignored: there is no way to ask for someone else.
        $this->as($this->bearer($alice))->getJson('/api/auth/me?user_id='.$bob->id.'&id='.$bob->id)->assertJsonPath('data.id', $alice->id);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_password_change_with_wrong_current_password_fails_and_keeps_tokens(): void
    {
        $user = $this->user(Role::CUSTOMER);
        $phone = $this->bearer($user, 'phone');
        $laptop = $this->bearer($user, 'laptop');

        $this->as($laptop)->postJson('/api/auth/password/change', ['current_password' => 'wrong-password', 'password' => 'Brand-New-Pass-2026'])
            ->assertStatus(422);

        $this->assertSame(2, $user->tokens()->count());
        $this->as($phone)->getJson('/api/auth/me')->assertOk();
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.password_change', 'result' => 'failure', 'actor_user_id' => $user->id]);
    }

    public function test_password_change_with_correct_current_password_revokes_other_tokens(): void
    {
        $user = $this->user(Role::CUSTOMER);
        $phone = $this->bearer($user, 'phone');
        $laptop = $this->bearer($user, 'laptop');

        $this->as($laptop)->postJson('/api/auth/password/change', ['current_password' => 'password', 'password' => 'Brand-New-Pass-2026'])
            ->assertOk()->assertJson(['other_tokens_revoked' => 1]);

        $this->as($phone)->getJson('/api/auth/me')->assertUnauthorized();   // other session gone
        $this->as($laptop)->getJson('/api/auth/me')->assertOk();            // the session that changed it stays
        $this->assertTrue(Hash::check('Brand-New-Pass-2026', $user->fresh()->password));
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertUnauthorized();
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.password_change', 'result' => 'success', 'actor_user_id' => $user->id]);
    }

    public function test_new_password_must_be_strong_and_different(): void
    {
        $user = $this->user(Role::CUSTOMER);
        $this->as($this->bearer($user))->postJson('/api/auth/password/change', ['current_password' => 'password', 'password' => 'password'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_logout_all_revokes_every_token(): void
    {
        $user = $this->user(Role::CUSTOMER);
        $a = $this->bearer($user, 'a');
        $b = $this->bearer($user, 'b');
        $other = $this->user(Role::CUSTOMER);
        $otherToken = $this->bearer($other);

        $this->as($a)->postJson('/api/auth/logout/all')->assertOk()->assertJson(['tokens_revoked' => 2]);

        $this->as($a)->getJson('/api/auth/me')->assertUnauthorized();
        $this->as($b)->getJson('/api/auth/me')->assertUnauthorized();
        $this->as($otherToken)->getJson('/api/auth/me')->assertOk(); // nobody else is affected
        // Brief E follow-up item 2: sign-outs are routine noise, not security history — no audit row is written.
        $this->assertDatabaseMissing('audit_logs', ['action' => 'auth.logout_all', 'actor_user_id' => $user->id]);
    }
}
