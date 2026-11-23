<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\BootstrapsUsers;
use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\Role;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Operator-only bootstrap of an organizer (Task 7), optionally with its first member.
 * Idempotent by organizer name: re-running returns the existing organizer instead of creating a duplicate.
 */
final class MakeOrganizer extends Command
{
    use BootstrapsUsers;

    protected $signature = 'tickabo:make-organizer {name} {--user-email= : Make this user a member (created if missing)} {--user-name= : Display name for a new user}';

    protected $description = 'Create (if needed) an organizer and optionally give a user the organizer role for it';

    public function handle(AuditLogger $audit): int
    {
        $name = trim((string) $this->argument('name'));
        if ($name === '' || mb_strlen($name) > 255) {
            $this->error('Organizer name is required (max 255 characters).');

            return self::INVALID;
        }

        $matches = Organizer::query()->where('name', $name)->orderBy('created_at')->get();
        if ($matches->count() > 1) {
            $this->warn("{$matches->count()} organizers are named \"{$name}\"; using the oldest ({$matches->first()->id}).");
        }
        $organizer = $matches->first();
        $created = false;
        if (! $organizer) {
            $organizer = Organizer::create(['name' => $name, 'status' => 'active']);
            $created = true;
            $audit->record('organizer.created', 'success', null, 'organizer', $organizer->id, [
                'reason' => 'bootstrap', 'via' => 'artisan tickabo:make-organizer', 'name' => $name,
            ]);
        }
        $this->info(($created ? 'Created organizer ' : 'Organizer already exists: ').$organizer->name.' ('.$organizer->id.')');
        if ($organizer->status !== 'active') {
            $this->warn('Note: this organizer is '.$organizer->status.'.');
        }

        $email = $this->option('user-email');
        if ($email === null) {
            return self::SUCCESS;
        }
        try {
            [$user, $userCreated, $generated] = $this->findOrCreateUser($email, $this->option('user-name'), null);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }

        $outcome = $this->ensureRole($user, Role::ORGANIZER, $organizer->id);
        if ($outcome !== 'already') {
            $audit->record('admin.role_change', 'success', null, 'user', $user->id, [
                'reason' => 'bootstrap', 'via' => 'artisan tickabo:make-organizer', 'action' => 'assign',
                'role' => Role::ORGANIZER, 'organizer_id' => $organizer->id, 'outcome' => $outcome, 'user_created' => $userCreated,
            ]);
        }
        $this->info($outcome === 'already'
            ? "{$user->email} is already an organizer member of {$organizer->name}. Nothing changed."
            : "{$user->email} is now an organizer member of {$organizer->name}".($userCreated ? ' (new account).' : '.'));
        if ($generated !== null) {
            $this->printPasswordOnce($user->email, $generated);
        }

        return self::SUCCESS;
    }
}
