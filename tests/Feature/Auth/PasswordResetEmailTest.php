<?php

namespace Tests\Feature\Auth;

use App\Modules\Identity\Mail\PasswordResetMail;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\TestCase;

/**
 * Task 21: POST /api/auth/password/forgot emails the reset link. Every earlier guarantee stays: one generic
 * 200 body, nothing usable for suspended accounts, no token in logs outside local/testing, and a mail failure
 * never reaches the caller.
 */
final class PasswordResetEmailTest extends TestCase
{
    use RefreshDatabase;

    private const FORGOT_RESPONSE = ['message' => 'If an account exists for that email, a password reset link has been sent.'];
    private const DEV_LINE = 'Password reset link (local/testing only): ';

    /** @var list<string> every log line written during the test, message + JSON context */
    private array $logs = [];

    /** @var list<array{message: string, context: array}> the same lines, unencoded, for exact assertions */
    private array $records = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['events']->listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logs[] = $e->message.' '.json_encode($e->context);
            $this->records[] = ['message' => $e->message, 'context' => $e->context];
        });
    }

    public function test_forgot_for_an_active_user_sends_one_email_whose_link_resets_the_password(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'reset.me@example.test']);

        $this->postJson('/api/auth/password/forgot', ['email' => ' Reset.Me@Example.test '])
            ->assertOk()->assertExactJson(self::FORGOT_RESPONSE);

        Mail::assertSentCount(1);
        Mail::assertSent(PasswordResetMail::class, fn (PasswordResetMail $m) => $m->hasTo('reset.me@example.test'));
        /** @var PasswordResetMail $mail */
        $mail = Mail::sent(PasswordResetMail::class)->first();
        $this->assertCount(1, $mail->to, 'exactly one recipient');
        $this->assertSame([], $mail->cc);
        $this->assertSame([], $mail->bcc);
        $this->assertSame(60, $mail->expiresInMinutes);

        // Same URL shape as the logged link: APP_URL/reset-password?token=&email=
        $this->assertStringStartsWith(rtrim((string) config('app.url'), '/').'/reset-password?', $mail->url);
        [$token, $email] = $this->linkParts($mail->url);
        $this->assertSame('reset.me@example.test', $email);
        $this->assertNotSame('', $token);
        $devLines = array_values(array_filter($this->logs, fn ($l) => str_starts_with($l, self::DEV_LINE)));
        $this->assertCount(1, $devLines, 'the local/testing log line is kept');
        $this->assertStringContainsString($mail->url, $devLines[0]);
        $this->assertStringContainsString(e($mail->url), $mail->render());

        // Follow the link through the reset endpoint.
        $this->postJson('/api/auth/password/reset', ['email' => $email, 'token' => $token, 'password' => 'Brand-New-Pass-2026'])
            ->assertOk();
        $this->assertTrue(Hash::check('Brand-New-Pass-2026', $user->fresh()->password));
        $this->postJson('/api/auth/password/reset', ['email' => $email, 'token' => $token, 'password' => 'Another-New-Pass-2026'])
            ->assertStatus(422); // one use only

        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.password_reset_requested', 'actor_user_id' => $user->id]);
        $this->assertTokenOnlyInDevLine($token);
    }

    public function test_a_second_request_inside_the_throttle_window_sends_no_second_email(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'twice@example.test']);

        $first = $this->postJson('/api/auth/password/forgot', ['email' => 'twice@example.test'])->assertOk();
        $second = $this->postJson('/api/auth/password/forgot', ['email' => 'twice@example.test'])->assertOk();

        $this->assertSame($first->getContent(), $second->getContent());
        Mail::assertSentCount(1);
        [$token] = $this->linkParts(Mail::sent(PasswordResetMail::class)->first()->url);
        $this->assertTokenOnlyInDevLine($token);
    }

    public function test_forgot_for_an_unknown_email_sends_nothing_and_returns_the_same_response(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'someone.else@example.test']);

        $this->postJson('/api/auth/password/forgot', ['email' => 'nobody@example.test'])
            ->assertOk()->assertExactJson(self::FORGOT_RESPONSE);

        Mail::assertNothingSent();
        $this->assertDatabaseCount('password_reset_tokens', 0);
        $this->assertSame([], array_values(array_filter($this->logs, fn ($l) => str_contains($l, 'token='))));
    }

    public function test_forgot_for_a_suspended_user_sends_nothing_and_leaves_no_usable_token(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'suspended@example.test']);
        $user->forceFill(['status' => User::STATUS_SUSPENDED, 'suspended_at' => now()])->save();

        $this->postJson('/api/auth/password/forgot', ['email' => 'suspended@example.test'])
            ->assertOk()->assertExactJson(self::FORGOT_RESPONSE);

        Mail::assertNothingSent();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'suspended@example.test']);
        $this->assertSame([], array_values(array_filter($this->logs, fn ($l) => str_contains($l, 'token='))));
        $this->postJson('/api/auth/password/reset', ['email' => 'suspended@example.test', 'token' => str_repeat('a', 64), 'password' => 'Brand-New-Pass-2026'])
            ->assertStatus(422);
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_mail_transport_failure_still_returns_the_generic_response_and_logs_without_token_or_address(): void
    {
        $this->useBrokenMailer();
        User::factory()->create(['email' => 'unlucky@example.test']);

        $this->postJson('/api/auth/password/forgot', ['email' => 'unlucky@example.test'])
            ->assertOk()->assertExactJson(self::FORGOT_RESPONSE);

        $devLine = array_values(array_filter($this->logs, fn ($l) => str_starts_with($l, self::DEV_LINE)))[0] ?? '';
        $this->assertMatchesRegularExpression('/[?&]token=([^&\s"]+)/', $devLine);
        preg_match('/[?&]token=([^&\s"]+)/', $devLine, $m);
        $token = urldecode($m[1]);

        $failures = array_values(array_filter($this->logs, fn ($l) => str_contains($l, 'Password reset email could not be sent')));
        $this->assertCount(1, $failures);
        // Compare the raw context value: a JSON-encoded line escapes the backslashes in the class name.
        $failureRecords = array_values(array_filter($this->records, fn ($r) => $r['message'] === 'Password reset email could not be sent.'));
        $this->assertCount(1, $failureRecords);
        $this->assertSame(TransportException::class, $failureRecords[0]['context']['error'] ?? null);
        $this->assertStringContainsString('[address]', (string) ($failureRecords[0]['context']['detail'] ?? ''));
        $this->assertStringNotContainsString('unlucky@example.test', $failures[0]);
        $this->assertStringNotContainsString('unlucky%40example.test', $failures[0]);
        $this->assertTokenOnlyInDevLine($token);
    }

    public function test_in_production_the_email_is_sent_and_the_token_is_in_no_log_line(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'prod.user@example.test']);
        $this->app['env'] = 'production';

        $this->postJson('/api/auth/password/forgot', ['email' => 'prod.user@example.test'])
            ->assertOk()->assertExactJson(self::FORGOT_RESPONSE);

        Mail::assertSentCount(1);
        [$token] = $this->linkParts(Mail::sent(PasswordResetMail::class)->first()->url);
        foreach ($this->logs as $line) {
            $this->assertStringNotContainsString($token, $line, 'reset token found in a production log line');
            $this->assertStringNotContainsString(self::DEV_LINE, $line);
        }
    }

    public function test_the_sent_message_uses_the_configured_from_address_and_carries_the_link(): void
    {
        // phpunit.xml sets no APP_URL, so set it here: link() then builds the same absolute URL as production.
        config([
            'mail.default' => 'array', 'mail.from.address' => 'noreply@tickabo.test', 'mail.from.name' => 'Tickabo',
            'app.url' => 'https://tickabo.test', 'tickabo.auth.password_reset_url' => null,
        ]);
        User::factory()->create(['email' => 'mime@example.test']);

        $this->postJson('/api/auth/password/forgot', ['email' => 'mime@example.test'])->assertOk();

        $messages = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages->first()->getOriginalMessage();
        $this->assertSame(['noreply@tickabo.test'], array_map(fn ($a) => $a->getAddress(), $email->getFrom()));
        $this->assertSame(['mime@example.test'], array_map(fn ($a) => $a->getAddress(), $email->getTo()));
        $this->assertSame([], $email->getCc());
        $this->assertSame([], $email->getBcc());

        $devLine = array_values(array_filter($this->logs, fn ($l) => str_starts_with($l, self::DEV_LINE)))[0] ?? '';
        $url = (string) strtok(substr($devLine, strlen(self::DEV_LINE)), ' '); // "<prefix><url> <json context>"
        $this->assertMatchesRegularExpression('#^https://tickabo\.test/reset-password\?token=[^&]+&email=mime%40example\.test$#', $url);
        $this->assertStringContainsString($url, (string) $email->getTextBody());
        $this->assertStringContainsString(e($url), (string) $email->getHtmlBody());
    }

    /** Phase 4: the HTML email sits in the shared mail layout; its content is what Task 21 sent. */
    public function test_html_email_uses_the_shared_tickabo_layout_and_keeps_its_content(): void
    {
        config([
            'mail.default' => 'array', 'mail.from.address' => 'noreply@tickabo.test', 'mail.from.name' => 'Tickabo',
            'app.name' => 'Tickabo', 'app.url' => 'https://tickabo.test', 'tickabo.auth.password_reset_url' => null,
        ]);
        User::factory()->create(['email' => 'themed@example.test']);

        $this->postJson('/api/auth/password/forgot', ['email' => 'themed@example.test'])->assertOk();

        $messages = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages->first()->getOriginalMessage();
        $html = (string) $email->getHtmlBody();
        $devLine = array_values(array_filter($this->logs, fn ($l) => str_starts_with($l, self::DEV_LINE)))[0] ?? '';
        $url = (string) strtok(substr($devLine, strlen(self::DEV_LINE)), ' ');
        $this->assertStringStartsWith('https://tickabo.test/reset-password?token=', $url);
        $link = e($url);

        // Shared chrome: text wordmark above the content, one footer line below it.
        $this->assertStringStartsWith('<!DOCTYPE html>', $html);
        $this->assertSame(1, preg_match('#<td[^>]*>Tickabo</td>#', $html, $header, PREG_OFFSET_CAPTURE), 'plain-text Tickabo wordmark header');
        $this->assertSame(1, substr_count($html, 'Tickabo — tickabo.replypilotai.shop'), 'footer line, once');
        $heading = '<h1 style="margin:0 0 16px;font-size:20px;">Reset your password</h1>';
        $this->assertStringContainsString($heading, $html);
        $this->assertLessThan(strpos($html, $heading), $header[0][1], 'header comes before the content');
        $this->assertGreaterThan(strpos($html, 'Your password will not change.</p>'), strpos($html, 'Tickabo — tickabo.replypilotai.shop'), 'footer comes after the content');

        // Content unchanged: same wording, same link (button + fallback), same expiry text.
        $this->assertStringContainsString('<title>Reset your Tickabo password</title>', $html);
        $this->assertStringContainsString('Someone asked to reset the password for the Tickabo account that uses this email address. To choose a new password, open the link below.</p>', $html);
        $this->assertStringContainsString('The link works once and expires in 60 minutes. If the button does not work, copy this address into your browser:</p>', $html);
        $this->assertStringContainsString('If you did not ask for this, you can ignore this email. Your password will not change.</p>', $html);
        $this->assertStringContainsString('<a href="'.$link.'" style="color:#2563eb;">'.$link.'</a>', $html);
        $this->assertSame(3, substr_count($html, $link), 'button href, fallback href, fallback text');
        $this->assertSame(0, substr_count($html, '<img'));

        // The call to action stays a black button with white text, styled inline.
        $this->assertSame(1, preg_match('#<a href="'.preg_quote($link, '#').'" style="([^"]*)">Reset password</a>#', $html, $cta));
        $this->assertStringContainsString('background:#18181b;', $cta[1]);
        $this->assertStringContainsString('color:#ffffff;', $cta[1]);

        // Nothing loads from the network; the only http(s) URL is the reset link.
        foreach (['<link', '<style', '<script', '<iframe', 'url(', '@import', ' background="', 'srcset'] as $needle) {
            $this->assertFalse(stripos($html, $needle), "email HTML must not contain {$needle}");
        }
        preg_match_all('#https?://[^\s"\'<>]+#i', $html, $found);
        $this->assertSame([$link, $link, $link], $found[0]);

        // The text part does not use the layout.
        $text = (string) $email->getTextBody();
        $this->assertStringStartsWith('Reset your Tickabo password', $text);
        $this->assertStringContainsString($url, $text);
        $this->assertStringNotContainsString('tickabo.replypilotai.shop', $text);
        $this->assertStringNotContainsString('<', $text);
    }

    // ---------------------------------------------------------------- helpers

    /** @return array{0: string, 1: string} token, email */
    private function linkParts(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return [(string) ($query['token'] ?? ''), (string) ($query['email'] ?? '')];
    }

    /** The token may appear only in the local/testing dev line (at most once) and in no other log line. */
    private function assertTokenOnlyInDevLine(string $token): void
    {
        $this->assertNotSame('', $token);
        $hits = array_values(array_filter($this->logs, fn ($l) => str_contains($l, $token) || str_contains($l, urlencode($token))));
        $this->assertLessThanOrEqual(1, count($hits), 'reset token found in more than one log line');
        foreach ($hits as $line) {
            $this->assertTrue($this->app->environment(['local', 'testing']));
            $this->assertStringStartsWith(self::DEV_LINE, $line, 'reset token found outside the local/testing dev line');
        }
    }

    /** Makes the default mailer throw on every send, the way an unreachable SMTP server does (as in Task 10). */
    private function useBrokenMailer(): void
    {
        Mail::extend('tickabo-broken', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                $to = $message->getEnvelope()->getRecipients()[0]->getAddress();
                throw new TransportException("Expected response code \"250\" but got \"550\": mailbox <{$to}> unavailable.");
            }

            public function __toString(): string
            {
                return 'tickabo-broken://';
            }
        });
        config(['mail.mailers.broken' => ['transport' => 'tickabo-broken'], 'mail.default' => 'broken', 'mail.from.address' => 'noreply@tickabo.test', 'mail.from.name' => 'Tickabo']);
    }
}
