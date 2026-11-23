<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\BootstrapsUsers;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\Role;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Operator-only bootstrap of a Super Admin (Task 7). Replaces inserting role rows by hand in phpMyAdmin.
 * CLI only, same trust level as tickabo:simulate-payment and tickabo:snapshot-key: whoever can run artisan
 * on the server already controls .env and the database.
 */
final class MakeSuperAdmin extends Command
{
    use BootstrapsUsers;

    protected $signature = 'tickabo:make-super-admin {email} {--name= : Display name for a new user} {--password= : Password for a new user (omit to generate one)}';

    protected $description = 'Create (if needed) a user and give them the platform-wide Super Admin role';

    public function handle(AuditLogger $audit): int
    {
        try {
            [$user, $created, $generated] = $this->findOrCreateUser($this->argument('email'), $this->option('name'), $this->option('password'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }
        if (! $created && $this->option('password') !== null) {
            $this->warn('User already exists: the password was NOT changed.');
        }
        if (! $user->isActive()) {
            $this->warn('Note: this account is '.$user->status.'; it cannot sign in until reactivated.');
        }

        $outcome = $this->ensureRole($user, Role::SUPER_ADMIN);
        if ($outcome !== 'already') {
            $audit->record('admin.role_change', 'success', null, 'user', $user->id, [
                'reason' => 'bootstrap', 'via' => 'artisan tickabo:make-super-admin', 'action' => 'assign',
                'role' => Role::SUPER_ADMIN, 'outcome' => $outcome, 'user_created' => $created,
            ]);
        }

        $this->info(match ($outcome) {
            'already' => "{$user->email} is already a Super Admin. Nothing changed.",
            'reactivated' => "{$user->email}: Super Admin role re-activated.",
            default => "{$user->email} is now a Super Admin".($created ? ' (new account).' : '.'),
        });
        if ($generated !== null) {
            $this->printPasswordOnce($user->email, $generated);
        }

        return self::SUCCESS;
    }
}
