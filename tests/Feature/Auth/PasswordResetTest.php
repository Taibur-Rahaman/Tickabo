<?php

namespace Tests\Feature\Auth;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'Reset-Pass-2026-ok';

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        Event::listen(MessageLogged::class, fn (MessageLogged $e) => $this->logged[] = $e->message);
    }

    private function requestToken(User $user): string
    {
        $this->postJson('/api/auth/password/forgot', ['email' => $user->email])->assertOk();
        $line = collect($this->logged)->last(fn ($m) => str_contains($m, 'Password reset link'));
        $this->assertNotNull($line, 'reset link should be logged in testing');
        parse_str(parse_url(substr($line, strpos($line, 'http')), PHP_URL_QUERY), $q);

        return $q['token'];
    }

    public function test_forgot_returns_identical_response_whether_or_not_the_email_exists(): void
    {
        $known = $this->user(Role::CUSTOMER);
        $suspended = $this->user(Role::CUSTOMER);
        User::query()->whereKey($suspended->id)->update(['status' => User::STATUS_SUSPENDED]);

        $a = $this->postJson('/api/auth/password/forgot', ['email' => $known->email]);
        $b = $this->postJson('/api/auth/password/forgot', ['email' => 'nobody-'.uniqid().'@example.com']);
        $c = $this->postJson('/api/auth/password/forgot', ['email' => $suspended->email]);

        $this->assertSame([200, 200, 200], [$a->status(), $b->status(), $c->status()]);
        $this->assertSame($a->getContent(), $b->getContent());
        $this->assertSame($a->getContent(), $c->getContent());

        // Only the active, existing account gets a token, and it is stored hashed.
        $this->assertSame(1, DB::table('password_reset_tokens')->count());
        $row = DB::table('password_reset_tokens')->first();
        $this->assertSame($known->email, $row->email);
        $token = collect($this->logged)->last(fn ($m) => str_contains($m, 'Password reset link'));
        parse_str(parse_url(substr($token, strpos($token, 'http')), PHP_URL_QUERY), $q);
        $this->assertNotSame($q['token'], $row->token);
        $this->assertTrue(Hash::check($q['token'], $row->token));
        $this->assertGreaterThanOrEqual(64, strlen($q['token']));
    }

    public function test_reset_link_uses_app_url_not_a_hard_coded_domain(): void
    {
        config(['app.url' => 'https://staging.example.test']);
        $this->requestToken($this->user(Role::CUSTOMER));
        $line = collect($this->logged)->last(fn ($m) => str_contains($m, 'Password reset link'));
        $this->assertStringContainsString('https://staging.example.test/reset-password?token=', $line);
    }

    public function test_reset_token_is_single_use_and_revokes_existing_tokens(): void
    {
        $user = $this->user(Role::CUSTOMER);
        $oldToken = $user->createToken('old')->plainTextToken;
        $token = $this->requestToken($user);

        $this->postJson('/api/auth/password/reset', ['email' => $user->email, 'token' => $token, 'password' => self::NEW_PASSWORD])->assertOk();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count(), 'reset signs the account out everywhere');
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/auth/me', ['Authorization' => 'Bearer '.$oldToken])->assertUnauthorized();

        // Second use of the same token fails generically.
        $this->postJson('/api/auth/password/reset', ['email' => $user->email, 'token' => $token, 'password' => 'Another-Pass-2026x'])
            ->assertStatus(422)->assertJson(['message' => 'This password reset link is invalid or has expired.']);
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => self::NEW_PASSWORD])->assertOk();
    }

    public function test_reset_token_expires_after_60_minutes(): void
    {
        $user = $this->user(Role::CUSTOMER);
        $token = $this->requestToken($user);

        $this->travel(61)->minutes();
        $this->postJson('/api/auth/password/reset', ['email' => $user->email, 'token' => $token, 'password' => self::NEW_PASSWORD])
            ->assertStatus(422)->assertJson(['message' => 'This password reset link is invalid or has expired.']);
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_token_is_still_valid_just_before_60_minutes(): void
    {
        $user = $this->user(Role::CUSTOMER);
        $token = $this->requestToken($user);

        $this->travel(59)->minutes();
        $this->postJson('/api/auth/password/reset', ['email' => $user->email, 'token' => $token, 'password' => self::NEW_PASSWORD])->assertOk();
    }

    public function test_wrong_token_or_wrong_email_fail_with_the_same_generic_message(): void
    {
        $user = $this->user(Role::CUSTOMER);
        $other = $this->user(Role::CUSTOMER);
        $token = $this->requestToken($user);

        $bad = $this->postJson('/api/auth/password/reset', ['email' => $user->email, 'token' => str_repeat('a', 64), 'password' => self::NEW_PASSWORD])->assertStatus(422);
        $wrongUser = $this->postJson('/api/auth/password/reset', ['email' => $other->email, 'token' => $token, 'password' => self::NEW_PASSWORD])->assertStatus(422);
        $noUser = $this->postJson('/api/auth/password/reset', ['email' => 'ghost@example.com', 'token' => $token, 'password' => self::NEW_PASSWORD])->assertStatus(422);

        $this->assertSame($bad->getContent(), $wrongUser->getContent());
        $this->assertSame($bad->getContent(), $noUser->getContent());
        $this->assertTrue(Hash::check('password', $other->fresh()->password));
    }

    public function test_forgot_and_reset_are_rate_limited(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/password/forgot', ['email' => 'same@example.com'])->assertOk();
        }
        $this->postJson('/api/auth/password/forgot', ['email' => 'same@example.com'])->assertStatus(429);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/password/reset', ['email' => 'x@example.com', 'token' => 'nope', 'password' => self::NEW_PASSWORD])->assertStatus(422);
        }
        $this->postJson('/api/auth/password/reset', ['email' => 'x@example.com', 'token' => 'nope', 'password' => self::NEW_PASSWORD])->assertStatus(429);
    }
}
