<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Mail\PasswordResetMail;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Brief F point 12: the password-reset email, shared by the user-facing forgot flow
 * (PasswordResetController) and the admin manual reset (UserAdminController). One place builds
 * the full link (token + email params) and sends the same mail, so the two paths can never drift
 * apart. The link is emailed to the account's own address only; the admin never learns or sets
 * the user's password. The mail goes out AFTER the response (same pattern as Task 21), so an
 * SMTP round trip or failure can never change the response. In local/testing the link is also
 * written to the Laravel log (the dev way to get it). Never elsewhere.
 */
final class PasswordResetLinkSender
{
    public function link(string $email, string $token): string
    {
        $base = config('tickabo.auth.password_reset_url') ?: rtrim((string) config('app.url'), '/').'/reset-password';

        return $base.'?'.http_build_query(['token' => $token, 'email' => $email]);
    }

    public function send(User $user, string $link): void
    {
        if (app()->environment(['local', 'testing'])) {
            Log::info('Password reset link (local/testing only): '.$link);
        }
        $address = (string) $user->email;
        $userId = (string) $user->id;
        $done = false;
        app()->terminating(function () use (&$done, $address, $userId, $link) {
            if ($done) {
                return;
            }
            $done = true;
            try {
                Mail::to($address)->send(new PasswordResetMail($link, $this->expiresInMinutes()));
            } catch (Throwable $e) {
                $this->logMailFailure($userId, $e);
            }
        });
    }

    private function expiresInMinutes(): int
    {
        $broker = (string) config('auth.defaults.passwords', 'users');

        return (int) config("auth.passwords.{$broker}.expire", 60);
    }

    /**
     * Exception class + a scrubbed message: email addresses (plain or URL-encoded), reset query parameters and
     * anything token-shaped are removed, so an SMTP error that echoes the recipient or the link leaks neither.
     */
    private function logMailFailure(string $userId, Throwable $e): void
    {
        try {
            $detail = $e->getMessage();
            $detail = preg_replace('/\b(token|email)=[^&\s"\'<>]*/i', '$1=[redacted]', $detail) ?? '';
            $detail = preg_replace('/[^\s<>"\'(),;:]+(?:@|%40)[^\s<>"\'(),;:]+/i', '[address]', $detail) ?? '';
            $detail = preg_replace('/[A-Za-z0-9_-]{40,}/', '[redacted]', $detail) ?? '';
            Log::warning('Password reset email could not be sent.', [
                'user_id' => $userId, 'error' => $e::class, 'detail' => mb_substr($detail, 0, 300),
            ]);
        } catch (Throwable) {
            // Logging must not become the thing that breaks the reset flow.
        }
    }
}
