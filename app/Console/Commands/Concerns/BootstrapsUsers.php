<?php

namespace App\Console\Commands\Concerns;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Shared by the operator-only bootstrap commands (Task 7). CLI only: no HTTP route reaches this code.
 */
trait BootstrapsUsers
{
    /**
     * Finds the user by email or creates it (as a Customer, like self-registration).
     * Returns [User, created, generatedPassword|null]. A generated password is returned so the command
     * can print it ONCE; it is never logged or written to the audit trail.
     *
     * @return array{0: User, 1: bool, 2: ?string}
     */
    protected function findOrCreateUser(string $email, ?string $name, ?string $password): array
    {
        $email = strtolower(trim($email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Not a valid email address.');
        }
        if ($existing = User::query()->where('email', $email)->first()) {
            return [$existing, false, null];
        }

        $generated = null;
        if ($password === null) {
            $password = $generated = $this->strongPassword();
        } elseif (! $this->isStrong($password)) {
            throw new InvalidArgumentException('Password must be 12+ characters with upper case, lower case and a number.');
        }

        $user = DB::transaction(function () use ($email, $name, $password) {
            $user = new User(['name' => $name ?: Str::before($email, '@'), 'email' => $email, 'password' => $password]);
            $user->save();
            UserRoleAssignment::create(['user_id' => $user->id, 'role_id' => Role::idFor(Role::CUSTOMER)]);

            return $user;
        });

        return [$user, true, $generated];
    }

    /**
     * Ensures an active assignment of $roleKey in the given scope. Returns 'assigned', 'reactivated' or 'already'.
     */
    protected function ensureRole(User $user, string $roleKey, ?string $organizerId = null): string
    {
        return DB::transaction(function () use ($user, $roleKey, $organizerId) {
            $scopeType = $organizerId ? UserRoleAssignment::SCOPE_ORGANIZER : null;
            $rows = UserRoleAssignment::query()->where('user_id', $user->id)->where('role_id', Role::idFor($roleKey))
                ->where('scope_type', $scopeType)->where('scope_id', $organizerId)->lockForUpdate()->get();
            if ($rows->contains(fn ($r) => $r->revoked_at === null)) {
                return 'already';
            }
            if ($revoked = $rows->sortByDesc('created_at')->first()) {
                $revoked->forceFill(['revoked_at' => null, 'granted_by' => null])->save();

                return 'reactivated';
            }
            UserRoleAssignment::create(['user_id' => $user->id, 'role_id' => Role::idFor($roleKey), 'scope_type' => $scopeType, 'scope_id' => $organizerId]);

            return 'assigned';
        });
    }

    /** Same composition rule as Password::defaults() (minus the online breach check, which needs network). */
    protected function isStrong(string $password): bool
    {
        return strlen($password) >= 12 && strlen($password) <= 128
            && preg_match('/[a-z]/', $password) && preg_match('/[A-Z]/', $password) && preg_match('/\d/', $password);
    }

    protected function strongPassword(): string
    {
        do {
            $password = Str::password(24, letters: true, numbers: true, symbols: false, spaces: false);
        } while (! $this->isStrong($password));

        return $password;
    }

    protected function printPasswordOnce(string $email, string $password): void
    {
        $this->newLine();
        $this->warn('Generated password for '.$email.' (shown ONCE, not stored or logged anywhere):');
        $this->line('  '.$password);
        $this->warn('Change it after the first login (POST /api/auth/password/change).');
        $this->newLine();
    }
}
