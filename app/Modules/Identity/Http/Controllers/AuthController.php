<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

final class AuthController
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Rate limited by the 'login' limiter (per email + IP). Issues an expiring Sanctum token. */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'token_name' => ['nullable', 'string', 'max:100'],
        ]);

        $user = User::query()->where('email', strtolower($data['email']))->first();
        // Always run a hash check so response time doesn't reveal whether the email exists.
        $valid = Hash::check($data['password'], $user?->password ?? '$2y$10$'.str_repeat('a', 53));

        if (! $user || ! $valid || ! $user->isActive()) {
            $this->audit->record('auth.login', 'failure', $user?->id, 'user', $user?->id, ['reason' => ! $user || ! $valid ? 'bad_credentials' : 'inactive']);

            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        $minutes = config('sanctum.expiration');
        $token = $user->createToken($data['token_name'] ?? 'api', ['*'], $minutes ? now()->addMinutes((int) $minutes) : null);
        $this->audit->record('auth.login', 'success', $user->id, 'user', $user->id);

        // PATCH-13: this body is the token handoff (the only place a token is ever sent to a browser): never cached.
        return response()->json([
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
        ])->header('Cache-Control', 'no-store, private');
    }

    /** Revokes the token making this request (PATCH-13: every panel's sign-out calls this through session.js). */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();
        $this->audit->record('auth.logout', 'success', $request->user()->id, 'user', $request->user()->id);

        return response()->json(['message' => 'Logged out.']);
    }

    /** Revokes every API token and web session of the caller, including the one making this request. */
    public function logoutAll(Request $request): JsonResponse
    {
        $user = $request->user();
        $revoked = $user->tokens()->delete();
        \Illuminate\Support\Facades\DB::table('sessions')->where('user_id', $user->id)->delete();
        $this->audit->record('auth.logout_all', 'success', $user->id, 'user', $user->id, ['tokens_revoked' => $revoked]);

        return response()->json(['message' => 'Logged out of all sessions.', 'tokens_revoked' => $revoked]);
    }
}
