<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Rejects suspended accounts on every request, even if they still hold an unexpired token. */
final class EnsureActiveUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        // Sanctum loads the user from the database on every request, so this sees the current status.
        if (! $user instanceof User || ! $user->isActive()) {
            $user?->currentAccessToken()?->delete();

            return response()->json(['message' => 'Account is not active.'], 403);
        }

        return $next($request);
    }
}
