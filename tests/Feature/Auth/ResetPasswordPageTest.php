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

/** Task 23: the /reset-password page the reset email links to. */
class ResetPasswordPageTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'NewStrong#Pass123';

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

    public function test_page_renders_the_form_with_the_email_prefilled_and_never_echoes_the_token(): void
    {
        $user = $this->user(Role::CUSTOMER);
        $token = $this->requestToken($user);

        $res = $this->get('/reset-password?token='.urlencode($token).'&email='.urlencode($user->email));
        $res->assertOk();
        $html = $res->getContent();
        $this->assertStringContainsString('id="resetForm"', $html);
        $this->assertStringContainsString('value="'.e($user->email).'"', $html);
        $this->assertStringContainsString('name="tickabo-api"', $html, 'the page knows the API base it posts to');
        $this->assertStringContainsString('/reset-password-assets/reset-password.js', $html);
        $this->assertStringNotContainsString($token, $html, 'the token is never rendered into the page');
    }

    public function test_missing_token_or_email_shows_the_error_state_not_the_form(): void
    {
        foreach (['/reset-password', '/reset-password?token=abc', '/reset-password?email=a@b.com'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('id="resetForm"', $html, $url);
            $this->assertStringContainsString('This reset link is incomplete', $html, $url);
        }
    }

    public function test_a_valid_token_resets_the_password_through_the_pages_flow_and_the_old_one_stops_working(): void
    {
        $user = $this->user(Role::CUSTOMER);
        $old = 'OldPass#12345';
        $user->forceFill(['password' => $old])->save();
        $token = $this->requestToken($user);
        $before = count($this->logged);

        $this->get('/reset-password?token='.urlencode($token).'&email='.urlencode($user->email))->assertOk();
        $this->postJson('/api/auth/password/reset', ['email' => $user->email, 'token' => $token, 'password' => self::NEW_PASSWORD])
            ->assertOk()->assertJsonPath('message', 'Password has been reset. Please sign in.');

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => $old])->assertUnauthorized();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => self::NEW_PASSWORD])->assertOk();
        $this->assertSame(0, DB::table('password_reset_tokens')->count(), 'token deleted after one use');
        // The page flow itself logs nothing carrying the token: the only token-bearing line is the
        // pre-existing forgot() local/testing link line (Task 21, relied on by PasswordResetTest).
        $tokenLines = array_filter(array_slice($this->logged, $before), fn ($m) => str_contains($m, $token));
        $this->assertSame([], $tokenLines);
    }

    public function test_an_invalid_token_changes_nothing_and_a_weak_password_is_rejected(): void
    {
        $user = $this->user(Role::CUSTOMER);
        $old = 'OldPass#12345';
        $user->forceFill(['password' => $old])->save();
        $token = $this->requestToken($user);

        $this->postJson('/api/auth/password/reset', ['email' => $user->email, 'token' => 'not-a-real-token', 'password' => self::NEW_PASSWORD])
            ->assertUnprocessable()->assertJsonPath('message', 'This password reset link is invalid or has expired.');
        $this->postJson('/api/auth/password/reset', ['email' => $user->email, 'token' => $token, 'password' => 'short'])
            ->assertUnprocessable();
        $this->assertTrue(Hash::check($old, $user->fresh()->password), 'password unchanged');
        $this->assertSame(1, DB::table('password_reset_tokens')->count(), 'token still there after failures');
    }

    public function test_the_page_script_checks_the_password_match_before_submitting(): void
    {
        $js = file_get_contents(public_path('reset-password-assets/reset-password.js'));
        $this->assertStringContainsString('do not match', $js);
        $this->assertStringContainsString('/auth/password/reset', $js);
        $this->assertStringContainsString('no-referrer', $js);
    }

    /** P1: the sign-in shells link here; the destination itself must not link back to itself, in either state. */
    public function test_the_page_never_links_to_itself(): void
    {
        $user = $this->user(Role::CUSTOMER);
        $withLink = '/reset-password?token='.urlencode($this->requestToken($user)).'&email='.urlencode($user->email);
        foreach ([$withLink => 'id="resetForm"', '/reset-password' => 'id="view-error"'] as $url => $marker) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString($marker, $html, 'checking the expected state of the page');
            // Its own stylesheet/script live under /reset-password-assets/, so match anchors to the page only.
            $this->assertDoesNotMatchRegularExpression('#<a\b[^>]*href="[^"]*/reset-password(?![\w-])#i', $html, $url);
            $this->assertStringNotContainsString('Forgot your password?', $html, $url);
        }
    }
}
