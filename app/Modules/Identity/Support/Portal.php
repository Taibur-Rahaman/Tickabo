<?php

namespace App\Modules\Identity\Support;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Brief E §5: role-separated portals. Every browser sign-in names the portal it is for, and the token it gets
 * carries exactly one ability, `portal:<name>`:
 *
 *  - admin      only a Super Admin or Admin account can get one (POST /api/auth/login answers 403 otherwise);
 *  - organizer  only an account holding the Organizer role can get one;
 *  - customer   any active account (the default when no portal is named, and every new registration);
 *  - scanner    any active account (the scanner's own APIs still check staff assignments).
 *
 * The admin APIs and pages accept only an admin-portal token, the organizer APIs and pages only an
 * organizer-portal token (EnsurePortal, route alias `portal`). So an account that holds several roles (the
 * owner's account holds Super Admin + Organizer + Customer) must sign in through each portal separately, and an
 * admin sign-in never silently becomes an organizer session, or the other way round.
 *
 * A token with no portal ability (the wildcard `*` of tokens made before this change, and of tokens made in
 * code, e.g. tests and console commands) is not tied to a portal: the role checks still apply to it as before.
 * Browser sign-ins never get one any more.
 */
final class Portal
{
    public const ADMIN = 'admin';

    public const ORGANIZER = 'organizer';

    public const CUSTOMER = 'customer';

    public const SCANNER = 'scanner';

    /** Brief M: the Staff tab of the one login page; lands on the scanner. */
    public const STAFF = 'staff';

    /** Brief M: the User tab; a customer-only sign-in (staff/organizer/admin use their own tab). */
    public const USER = 'user';

    public const ALL = [self::ADMIN, self::ORGANIZER, self::CUSTOMER, self::SCANNER, self::STAFF];

    /** Brief K: the unified login asks for this instead of a portal; the server detects the role. */
    public const UNIFIED = 'unified';

    private const PREFIX = 'portal:';

    public static function ability(string $portal): string
    {
        return self::PREFIX.$portal;
    }

    /** The portal the request's bearer token was issued for, or null for a token that is not tied to one. */
    public static function of(Request $request): ?string
    {
        $user = $request->user('sanctum') ?? $request->user();
        $token = $user?->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            return null;
        }
        $abilities = $token->getAttribute('abilities');
        if (! is_array($abilities) || in_array('*', $abilities, true)) {
            return null;
        }
        foreach ($abilities as $ability) {
            if (is_string($ability) && str_starts_with($ability, self::PREFIX)) {
                $portal = substr($ability, strlen(self::PREFIX));

                return in_array($portal, self::ALL, true) ? $portal : null;
            }
        }

        return null;
    }

    /**
     * True when this request may use a route of one of $portals: its token is for one of them, or it is not
     * tied to a portal (see the class comment). An anonymous request passes too: authentication is the
     * route's own job (auth:sanctum / panel.shell), not this check's.
     *
     * @param  list<string>  $portals
     */
    public static function allows(Request $request, array $portals): bool
    {
        $user = $request->user('sanctum') ?? $request->user();
        if ($user === null) {
            return true;
        }
        $token = $user->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            return true;
        }
        $abilities = $token->getAttribute('abilities');
        if (! is_array($abilities) || in_array('*', $abilities, true)) {
            return true;
        }
        $portal = self::of($request);

        // A portal-less, non-wildcard token (abilities named for something else) gets no panel at all.
        return $portal !== null && in_array($portal, $portals, true);
    }

    /** May this account sign in to $portal at all? The role is read fresh from the database. */
    public static function accountMayEnter(User $user, string $portal, AccessControl $access): bool
    {
        if (! $user->isActive()) {
            return false;
        }

        return match ($portal) {
            self::ADMIN => $access->isSuperAdmin($user) || $access->hasRole($user, Role::ADMIN),
            self::ORGANIZER => $access->hasRole($user, Role::ORGANIZER),
            // Brief M: staff tab / scanner need the Staff role and an unfrozen staff account.
            self::STAFF => $access->hasRole($user, Role::STAFF) && ! $user->isStaffFrozen(),
            // scanner = the scanner app's own sign-in (connect-request onboarding happens before the Staff role is granted);
            // the scanner shell/scan APIs still require the Staff role + assignment (EnsurePortal, ScanScope).
            self::CUSTOMER, self::SCANNER => true,
            default => false,
        };
    }

    /**
     * Brief K unified login: every portal this account may enter, highest first
     * (admin > organizer > customer). The first is where the sign-in lands; the rest are
     * seeded by the page through POST /api/auth/portal so no panel asks again.
     *
     * @return list<string>
     */
    public static function eligible(User $user, AccessControl $access): array
    {
        if (! $user->isActive()) {
            return [];
        }
        $portals = [];
        if (self::accountMayEnter($user, self::ADMIN, $access)) {
            $portals[] = self::ADMIN;
        }
        if (self::accountMayEnter($user, self::ORGANIZER, $access)) {
            $portals[] = self::ORGANIZER;
        }
        if (self::accountMayEnter($user, self::STAFF, $access)) {
            $portals[] = self::STAFF;
        }
        $portals[] = self::CUSTOMER;

        return $portals;
    }

    /** Plain words for a refused portal sign-in. */
    public static function refusal(string $portal): string
    {
        return match ($portal) {
            self::ADMIN => 'This is not an admin account. Switch to the correct tab above and sign in again.',
            self::ORGANIZER => 'This is not an organizer account. Switch to the correct tab above and sign in again.',
            self::STAFF, self::SCANNER => 'This is not a staff account. Switch to the correct tab above and sign in again.',
            self::USER => 'This account does not sign in on the User tab. Switch to the Organizer, Admin or Staff tab above.',
            default => 'This account cannot sign in here.',
        };
    }
}
