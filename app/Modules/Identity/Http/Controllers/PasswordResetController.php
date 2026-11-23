<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Validation\Rules\Password;
use RuntimeException;

/**
 * Uses Laravel's password broker: token = HMAC-SHA256 of 40 random chars, stored only as a bcrypt hash
 * in password_reset_tokens, expires after 60 minutes (config/auth.php), deleted after one successful use,
 * one request per 60 s per account, and responses padded to constant time (Timebox).
 *
 * No email is sent yet. In local/testing the link is written to the Laravel log; in any other
 * environment the token is created but not delivered until the mail task wires it up.
 */
final class PasswordResetController
{
    private const FORGOT_RESPONSE = 'If an account exists for that email, a password reset link has been sent.';
    private const RESET_FAILED = 'This password reset link is invalid or has expired.';

    public function __construct(private readonly AuditLogger $audit) {}

    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:255']]);
        $email = strtolower(trim($data['email']));

        PasswordBroker::broker()->sendResetLink(['email' => $email], function (User $user, string $token) {
            if (! $user->isActive()) {
                PasswordBroker::broker()->deleteToken($user); // suspended accounts get nothing usable

                return;
            }
            $this->audit->record('auth.password_reset_requested', 'info', $user->id, 'user', $user->id);
            if (app()->environment(['local', 'testing'])) {
                Log::info('Password reset link (local/testing only; real email comes in a later task): '.$this->link($user->email, $token));
            }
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

    private function link(string $email, string $token): string
    {
        $base = config('tickabo.auth.password_reset_url') ?: rtrim((string) config('app.url'), '/').'/reset-password';

        return $base.'?'.http_build_query(['token' => $token, 'email' => $email]);
    }
}
