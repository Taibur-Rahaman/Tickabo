<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\OrganizerApplication;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Identity\Services\ProfilePresenter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

final class AccountController
{
    // Brief H item H-I2: a taken email is named plainly — the applicant is told the email is
    // already registered and to sign in or reset the password, instead of a generic refusal.
    private const DUPLICATE_EMAIL_ERROR = 'This email is already registered — sign in or reset your password.';

    public function __construct(private readonly AuditLogger $audit, private readonly ProfilePresenter $profiles) {}

    /**
     * Customer self-registration. Only name/email/password are read, plus one optional flag:
     * `organizer_signup` (sent by the public organizer landing page only) files a pending
     * organizer application for the new account, so the admin queue sees the request (OD-037).
     * Any role, organizer or status field in the body is ignored. Every account created here
     * is a Customer — the flag grants no role; approval in the admin queue does that.
     */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', Password::defaults()],
            'organizer_signup' => ['nullable', 'boolean'],
        ]);
        $email = strtolower(trim($data['email']));

        // H-I2: the duplicate email is named (see DUPLICATE_EMAIL_ERROR). The unique index is the final guard.
        if (User::query()->where('email', $email)->exists()) {
            Hash::make($data['password']); // keep timing close to the success path
            $this->audit->record('auth.register', 'failure', null, 'user', null, ['reason' => 'duplicate_email']);

            return response()->json(['message' => self::DUPLICATE_EMAIL_ERROR], 422);
        }

        try {
            $user = DB::transaction(function () use ($data, $email) {
                $user = new User(['name' => $data['name'], 'email' => $email, 'password' => $data['password']]);
                $user->save();
                UserRoleAssignment::create(['user_id' => $user->id, 'role_id' => Role::idFor(Role::CUSTOMER)]);
                // Organizer signup (GET /organizers): file the pending application in the same
                // transaction, so the account and its admin request never exist without each other.
                // No ID proof yet — the applicant attaches it on /organizer-application, or the
                // admin asks for it manually. Nothing here grants the organizer role.
                if (! empty($data['organizer_signup'])) {
                    OrganizerApplication::create([
                        'user_id' => $user->id,
                        'document_type' => OrganizerApplication::DOCUMENT_TYPE_NOT_SUBMITTED,
                        'document_path' => null,
                        'status' => OrganizerApplication::STATUS_PENDING,
                    ]);
                }

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            return response()->json(['message' => self::DUPLICATE_EMAIL_ERROR], 422);
        }

        $this->audit->record('auth.register', 'success', $user->id, 'user', $user->id);
        // OD-038: the verification email goes out after the response (same pattern as Task 21's reset
        // email): an SMTP round trip or failure can never change the registration response. Claiming a
        // guest order happens only when the buyer verifies, never at registration.
        $this->sendVerificationEmailAfterResponse($user);
        $minutes = config('sanctum.expiration');
        // Brief E §5: a new account is a customer; its first token is a customer-portal token.
        $token = $user->createToken('api', [\App\Modules\Identity\Support\Portal::ability(\App\Modules\Identity\Support\Portal::CUSTOMER)], $minutes ? now()->addMinutes((int) $minutes) : null);

        return response()->json([
            'data' => $this->profiles->present($user),
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            'portal' => \App\Modules\Identity\Support\Portal::CUSTOMER,
        ], 201)->header('Cache-Control', 'no-store, private'); // PATCH-13: carries a token: never cached
    }

    /** The caller's own profile. Takes no user id: there is nothing to tamper with. */
    public function me(Request $request): JsonResponse
    {
        // Brief E §5: which portal this sign-in is for (null for a token not tied to one).
        return response()->json(['data' => $this->profiles->present($request->user()) + ['portal' => \App\Modules\Identity\Support\Portal::of($request)]]);
    }

    /**
     * Runs once the response has been sent (same pattern as Task 21's reset email). The guard keeps it to
     * one send even if the terminate callbacks run more than once in the same process (they do in feature
     * tests). A mail failure is logged without the address and never reaches the caller.
     */
    private function sendVerificationEmailAfterResponse(User $user): void
    {
        $userId = (string) $user->id;
        $done = false;
        app()->terminating(function () use (&$done, $userId) {
            if ($done) {
                return;
            }
            $done = true;
            try {
                User::query()->findOrFail($userId)->sendEmailVerificationNotification();
            } catch (Throwable $e) {
                Log::warning('email_verification_send_failed', ['error' => $e->getMessage()]);
            }
        });
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'different:current_password', Password::defaults()],
        ]);
        /** @var User $user */
        $user = $request->user();

        if (! Hash::check($data['current_password'], $user->password)) {
            $this->audit->record('auth.password_change', 'failure', $user->id, 'user', $user->id, ['reason' => 'wrong_current_password']);

            return response()->json(['message' => 'The current password is incorrect.'], 422);
        }

        $current = $user->currentAccessToken();
        $keepId = $current instanceof PersonalAccessToken ? $current->id : null;

        $revoked = DB::transaction(function () use ($user, $data, $keepId) {
            $user->forceFill(['password' => $data['password']])->setRememberToken(null);
            $user->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();

            return $user->tokens()->when($keepId, fn ($q) => $q->where('id', '!=', $keepId))->delete();
        });

        $this->audit->record('auth.password_change', 'success', $user->id, 'user', $user->id, ['other_tokens_revoked' => $revoked]);

        return response()->json(['message' => 'Password changed. Other sessions have been signed out.', 'other_tokens_revoked' => $revoked]);
    }
}
