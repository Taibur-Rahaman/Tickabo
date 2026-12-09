<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\PasswordResetLinkSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Validation\Rules\Password;
use RuntimeException;

/**
 * Uses Laravel's password broker: token = HMAC-SHA256 of 40 random chars, stored only as a bcrypt hash
 * in password_reset_tokens, expires after 60 minutes (config/auth.php), deleted after one successful use,
 * one request per 60 s per account, and responses padded to constant time (Timebox).
 *
 * Task 21: the reset link is emailed (PasswordResetMail, configured mailer and MAIL_FROM_ADDRESS) to the
 * account's own address only. The email is sent AFTER the response has gone out (application terminating
 * callback), for two reasons:
 * - an SMTP round trip (up to MAIL_TIMEOUT seconds) inside the broker's Timebox would make existing
 *   accounts answer measurably slower than unknown ones, which would undo the constant-time guarantee;
 * - a mail failure can then never change the response. It is caught and logged without the token or the
 *   address (same rule as Task 10).
 * In local/testing the link is also written to the Laravel log (the dev way to get it). Never elsewhere.
 */
final class PasswordResetController
{
    private const FORGOT_RESPONSE = 'If an account exists for that email, a password reset link has been sent.';
    private const RESET_FAILED = 'This password reset link is invalid or has expired.';

    public function __construct(private readonly AuditLogger $audit, private readonly PasswordResetLinkSender $sender) {}

    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:255']]);
        $email = strtolower(trim($data['email']));

        PasswordBroker::broker()->sendResetLink(['email' => $email], function (User $user, string $token) {
            if (! $user->isActive()) {
                PasswordBroker::broker()->deleteToken($user); // suspended accounts get nothing usable, and no email

                return;
            }
            $this->audit->record('auth.password_reset_requested', 'info', $user->id, 'user', $user->id);
            $this->sender->send($user, $this->sender->link($user->email, $token));
        });

        // Same body and status whether the email exists, is suspended, or was throttled.
        return response()->json(['message' => self::FORGOT_RESPONSE]);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'token' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', Password::defaults()],
        ]);
        $credentials = ['email' => strtolower(trim($data['email'])), 'token' => $data['token'], 'password' => $data['password']];

        try {
            $status = PasswordBroker::broker()->reset($credentials, function (User $user, string $password) {
                if (! $user->isActive()) {
                    throw new RuntimeException('inactive');
                }
                DB::transaction(function () use ($user, $password) {
                    $user->forceFill(['password' => $password])->setRememberToken(null);
                    $user->save();
                    // Whoever knew the old password is signed out everywhere.
                    $user->tokens()->delete();
                    DB::table('sessions')->where('user_id', $user->id)->delete();
                });
                $this->audit->record('auth.password_reset', 'success', $user->id, 'user', $user->id);
            });
        } catch (RuntimeException) {
            $status = 'inactive';
        }

        if ($status !== PasswordBroker::PASSWORD_RESET) {
            $this->audit->record('auth.password_reset', 'failure', null, 'user', null, ['reason' => is_string($status) ? $status : 'unknown']);

            return response()->json(['message' => self::RESET_FAILED], 422);
        }

        return response()->json(['message' => 'Password has been reset. Please sign in.']);
    }
}
