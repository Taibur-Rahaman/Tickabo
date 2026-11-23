<?php

namespace App\Modules\Identity\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

final class UserAccountService
{
    public function __construct(private readonly AuditLogger $audit, private readonly AccessControl $access) {}

    /** Suspension is immediate: status is checked on every request and all API tokens are deleted. */
    public function suspend(User $user, User $actor, string $reason): void
    {
        DB::transaction(function () use ($user, $actor, $reason) {
            $user->forceFill(['status' => User::STATUS_SUSPENDED, 'suspended_at' => now()])->save();
            $user->tokens()->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            $this->audit->record('user.suspended', 'success', $actor->id, 'user', $user->id, ['reason' => $reason]);
        });
        $this->access->forget($user);
    }
}
