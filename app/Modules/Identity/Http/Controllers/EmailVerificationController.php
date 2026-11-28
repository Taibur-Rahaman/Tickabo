<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * OD-038: email verification, the gate on claiming guest orders into an account.
 *
 * verify() is the link in Laravel's VerifyEmail notification (signed, 60 minutes). No session: the signed
 * URL plus the hash are the whole proof, so it opens from any mail client. It marks the address verified
 * and fires Verified, which claims the buyer's guest orders into the account. resend() re-sends the link
 * to the caller's own address; it is authenticated and throttled.
 */
final class EmailVerificationController
{
    private const CSP = "default-src 'self'; style-src 'self'; img-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function verify(Request $request, string $id, string $hash): Response
    {
        $user = User::query()->findOrFail($id);
        if (! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            abort(403);
        }
        if ($user->hasVerifiedEmail()) {
            return $this->page(true);
        }
        $user->markEmailAsVerified();
        event(new Verified($user));

        return $this->page(false);
    }

    public function resend(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Email already verified.']);
        }
        try {
            $user->sendEmailVerificationNotification();
        } catch (Throwable $e) {
            Log::warning('email_verification_send_failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'Verification email could not be sent right now. Please try again later.'], 503);
        }

        return response()->json(['message' => 'Verification link sent.']);
    }

    private function page(bool $alreadyVerified): Response
    {
        return response()->view('email-verified', ['alreadyVerified' => $alreadyVerified])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }
}
