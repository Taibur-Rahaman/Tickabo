<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Services\StaffFreezeService;
use App\Modules\Identity\Models\OrganizerApplication;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Identity\Support\Portal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

final class AuthController
{
    public function __construct(private readonly AuditLogger $audit, private readonly AccessControl $access, private readonly StaffFreezeService $staffFreeze) {}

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
            'portal' => ['nullable', 'string', 'in:'.implode(',', [...Portal::ALL, Portal::UNIFIED, Portal::USER])],
        ]);
        $portal = $data['portal'] ?? Portal::CUSTOMER;

        $user = User::query()->where('email', strtolower($data['email']))->first();
        // Always run a hash check so response time doesn't reveal whether the email exists.
        $valid = Hash::check($data['password'], $user?->password ?? '$2y$10$'.str_repeat('a', 53));

        if (! $user || ! $valid || ! $user->isActive()) {
            $this->audit->record('auth.login', 'failure', $user?->id, 'user', $user?->id, ['reason' => ! $user || ! $valid ? 'bad_credentials' : 'inactive']);

            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        // Brief K unified login: no side to pick — detect the role, land on the highest panel.
        $eligible = null;
        if ($portal === Portal::UNIFIED) {
            $eligible = Portal::eligible($user, $this->access);
            $portal = $eligible[0] ?? Portal::CUSTOMER;
        }

        // Brief M login switch: the selected tab must match the account. User tab is
        // customer-only; Organizer/Admin/Staff tabs need that role (accountMayEnter below).
        if ($portal === Portal::USER) {
            $portal = Portal::CUSTOMER;
            if ($this->access->isSuperAdmin($user) || $this->access->hasRole($user, Role::ADMIN)
                || $this->access->hasRole($user, Role::ORGANIZER) || $this->access->hasRole($user, Role::STAFF)) {
                $this->audit->record('auth.login', 'failure', $user->id, 'user', $user->id, ['reason' => 'wrong_portal', 'portal' => Portal::USER]);

                return response()->json(['message' => Portal::refusal(Portal::USER), 'portal' => Portal::USER], 403)
                    ->header('Cache-Control', 'no-store, private');
            }
        }
        // Brief M: frozen staff (manual or auto-freeze past event-end + grace) cannot
        // sign in to Staff/scanner. Records are kept; only the sign-in is blocked.
        if (in_array($portal, [Portal::STAFF, Portal::SCANNER], true) && $this->access->hasRole($user, Role::STAFF)) {
            $this->staffFreeze->autoFreezeIfDue($user);
            if ($user->refresh()->isStaffFrozen()) {
                $this->audit->record('auth.login', 'failure', $user->id, 'user', $user->id, ['reason' => 'staff_frozen', 'portal' => $portal]);

                return response()->json(['message' => 'Your staff account is frozen. Please contact the organizer or Tickabo admin to unfreeze it.', 'portal' => $portal, 'staff_frozen' => true], 403)
                    ->header('Cache-Control', 'no-store, private');
            }
        }

        if (! Portal::accountMayEnter($user, $portal, $this->access)) {
            // The password was right, so say plainly which side to use; no token is issued.
            // Brief F point 10a: a pending applicant is refused the organizer portal, but must be
            // TOLD the application is pending — not just told they are "not an organizer account".
            $this->audit->record('auth.login', 'failure', $user->id, 'user', $user->id, ['reason' => 'wrong_portal', 'portal' => $portal]);

            return response()->json($this->portalRefusal($user, $portal), 403)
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
            // Brief K: on a unified sign-in, every portal this account may enter (the page seeds
            // the others via POST /api/auth/portal, so Studio/panels share the one sign-in).
            ...($eligible !== null ? ['portals' => $eligible] : []),
            // Where this portal starts. Sent only after a successful sign-in, so no page carries the panel addresses.
            'home' => match ($portal) {
                Portal::ADMIN => '/admin',
                Portal::ORGANIZER => '/organizer',
                Portal::SCANNER, Portal::STAFF => '/scanner',
                default => '/account',
            },
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Brief H H-F2: swap this sign-in for another portal's token, WITHOUT a fresh sign-in.
     *
     * The applicant's pre-approval token is a customer-portal token, and the organizer panel
     * takes an organizer-portal token only (Brief E §5) — so after approval the applicant had
     * to sign in again on the Organizer side. This endpoint closes that gap: the caller is
     * already authenticated by a valid token, and the role is re-resolved fresh from the
     * database (Portal::accountMayEnter reads the assignments on every request, so a role
     * granted since the token was issued takes effect here). When the account may enter the
     * requested portal, a new token carrying exactly that one portal ability is issued — the
     * same shape as POST /api/auth/login, minus the password. The old token is NOT revoked:
     * per-portal sessions coexist (session.js keeps one sign-in per portal).
     *
     * This does NOT weaken the portal separation: a token still carries exactly one portal
     * ability, the panel gate still refuses a token of the wrong portal, and the switch is
     * refused (403, audited) when the account does not hold the portal's role. A stolen
     * customer token still cannot open the organizer panel — the role check is the gate.
     */
    public function switchPortal(Request $request): JsonResponse
    {
        $data = $request->validate([
            'portal' => ['required', 'string', 'in:'.implode(',', Portal::ALL)],
            'token_name' => ['nullable', 'string', 'max:100'],
        ]);
        $portal = $data['portal'];

        /** @var User $user */
        $user = $request->user();

        if (! Portal::accountMayEnter($user, $portal, $this->access)) {
            $this->audit->record('auth.portal.switch', 'failure', $user->id, 'user', $user->id, ['reason' => 'wrong_portal', 'portal' => $portal]);

            return response()->json($this->portalRefusal($user, $portal), 403)
                ->header('Cache-Control', 'no-store, private');
        }

        $minutes = config('sanctum.expiration');
        $token = $user->createToken($data['token_name'] ?? 'api', [Portal::ability($portal)], $minutes ? now()->addMinutes((int) $minutes) : null);
        // Successful sign-ins are routine noise, not security history — not recorded (same as login).

        // PATCH-13: this body is the token handoff (the only place a token is ever sent to a browser): never cached.
        return response()->json([
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            'portal' => $portal,
            'home' => match ($portal) {
                Portal::ADMIN => '/admin',
                Portal::ORGANIZER => '/organizer',
                Portal::SCANNER, Portal::STAFF => '/scanner',
                default => '/account',
            },
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * The refusal body for a portal the account may not enter. For the organizer portal, the
     * account's latest organizer application — if any — is named, so a pending applicant is told
     * the application is pending (and a rejected one that they may apply again) instead of only
     * hearing that they are not an organizer account (Brief F point 10a).
     *
     * @return array{message: string, portal: string, application_status: string|null, review_reason: string|null}
     */
    private function portalRefusal(User $user, string $portal): array
    {
        $body = ['message' => Portal::refusal($portal), 'portal' => $portal, 'application_status' => null, 'review_reason' => null];
        if ($portal !== Portal::ORGANIZER) {
            return $body;
        }
        $application = OrganizerApplication::query()->where('user_id', $user->id)
            ->orderByDesc('created_at')->orderBy('id')->first();
        if ($application === null) {
            // Brief H item H-I2: no application at all is its own state — a plain customer is
            // named the apply path instead of only hearing this is not an organizer account.
            // An admin account keeps the plain refusal (Brief E: admins sign in on the Admin side).
            if (! $this->access->isSuperAdmin($user) && ! $this->access->hasRole($user, Role::ADMIN)) {
                $body['message'] = 'This is not an organizer account yet. You can apply to become an organizer on the organizer application page.';
            }

            return $body;
        }
        if ($application->status === OrganizerApplication::STATUS_PENDING) {
            $body['message'] = 'Your organizer application is still pending review. The Tickabo team will check your ID proof and contact you. You can see the status on the organizer application page.';
            $body['application_status'] = OrganizerApplication::STATUS_PENDING;
        } elseif ($application->status === OrganizerApplication::STATUS_REJECTED) {
            // Brief H item H-I2: a rejected applicant is told the reason (when the admin gave
            // one) and that they may apply again — the reason is not hidden behind a generic refusal.
            $body['review_reason'] = $application->review_reason;
            $body['message'] = 'Your organizer application was not approved.'
                .($application->review_reason ? ' Reason: '.$application->review_reason : '')
                .' You can apply again on the organizer application page.';
            $body['application_status'] = OrganizerApplication::STATUS_REJECTED;
        }

        return $body;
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
