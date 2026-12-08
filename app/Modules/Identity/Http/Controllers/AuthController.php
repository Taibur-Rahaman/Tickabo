<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Support\Portal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

final class AuthController
{
    public function __construct(private readonly AuditLogger $audit, private readonly AccessControl $access) {}

    /**
     * Rate limited by the 'login' limiter (per email + IP). Issues an expiring Sanctum token.
     *
     * Brief E §5: `portal` names where the sign-in is for (admin | organizer | customer | scanner; default customer).
     * Admin needs a Super Admin / Admin account, organizer an Organizer account: anyone else gets 403 and no token.
     * The token carries that one portal only (Portal::ability), so the admin and organizer panels each need their
     * own sign-in even for an account that holds both roles.
     *
     * Brief E follow-up item 2: a successful sign-in is routine noise, not security history — it is NOT recorded
     * in the activity log. A FAILED sign-in is a failed access attempt and IS still recorded (below).
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'token_name' => ['nullable', 'string', 'max:100'],
            'portal' => ['nullable', 'string', 'in:'.implode(',', Portal::ALL)],
        ]);
        $portal = $data['portal'] ?? Portal::CUSTOMER;

        $user = User::query()->where('email', strtolower($data['email']))->first();
        // Always run a hash check so response time doesn't reveal whether the email exists.
        $valid = Hash::check($data['password'], $user?->password ?? '$2y$10$'.str_repeat('a', 53));

        if (! $user || ! $valid || ! $user->isActive()) {
            $this->audit->record('auth.login', 'failure', $user?->id, 'user', $user?->id, ['reason' => ! $user || ! $valid ? 'bad_credentials' : 'inactive']);

            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        if (! Portal::accountMayEnter($user, $portal, $this->access)) {
            // The password was right, so say plainly which side to use; no token is issued.
            $this->audit->record('auth.login', 'failure', $user->id, 'user', $user->id, ['reason' => 'wrong_portal', 'portal' => $portal]);

            return response()->json(['message' => Portal::refusal($portal), 'portal' => $portal], 403)
                ->header('Cache-Control', 'no-store, private');
        }

        $minutes = config('sanctum.expiration');
        $token = $user->createToken($data['token_name'] ?? 'api', [Portal::ability($portal)], $minutes ? now()->addMinutes((int) $minutes) : null);
        // Follow-up item 2: successful sign-ins are not recorded (see the docblock above).

        // PATCH-13: this body is the token handoff (the only place a token is ever sent to a browser): never cached.
        return response()->json([
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            'portal' => $portal,
            // Where this portal starts. Sent only after a successful sign-in, so no page carries the panel addresses.
            'home' => match ($portal) {
                Portal::ADMIN => '/admin',
                Portal::ORGANIZER => '/organizer',
                Portal::SCANNER => '/scanner',
                default => '/account',
            },
        ])->header('Cache-Control', 'no-store, private');
    }

    /** Revokes the token making this request (PATCH-13: every panel's sign-out calls this through session.js). */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();
        // Follow-up item 2: sign-outs are routine noise, not security history — not recorded.

        return response()->json(['message' => 'Logged out.']);
    }

    /** Revokes every API token and web session of the caller, including the one making this request. */
    public function logoutAll(Request $request): JsonResponse
    {
        $user = $request->user();
        $revoked = $user->tokens()->delete();
        \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $user->id)->delete();
        // Follow-up item 2: sign-outs are routine noise, not security history — not recorded.

        return response()->json(['message' => 'Logged out of all sessions.', 'tokens_revoked' => $revoked]);
    }
}
