<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Models\Organizer;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserRoleAssignment;
use App\Modules\Orders\Models\Payment;
use Illuminate\Support\Facades\DB;

/** Safe, explicit user shape. Never includes password hashes, remember tokens or API tokens. */
final class ProfilePresenter
{
    public function present(User $user): array
    {
        $assignments = UserRoleAssignment::query()->active()
            ->where('user_id', $user->id)->with('role')->orderBy('created_at')->get();

        $orgIds = $assignments->where('scope_type', UserRoleAssignment::SCOPE_ORGANIZER)->pluck('scope_id')->unique()->values();
        $orgs = Organizer::query()->whereIn('id', $orgIds)->get(['id', 'name', 'status'])->keyBy('id');

        // Brief F point 21: the user's own failed/succeeded payment counts, read from the payments table
        // (payments of the user's own orders) — NOT from the Activity log, which no longer keeps
        // payment-fail/success entries. A guest order has no user_id, so it never counts here.
        $payments = DB::table('payments as p')
            ->join('orders as o', 'o.id', '=', 'p.order_id')
            ->where('o.user_id', $user->id)
            ->whereIn('p.status', [Payment::STATUS_SUCCEEDED, Payment::STATUS_FAILED])
            ->selectRaw('p.status, COUNT(*) as n')
            ->groupBy('p.status')->pluck('n', 'status');

        // email_verified_at is read through the raw attributes: a model that was never re-read from the
        // database (e.g. a factory model handed to actingAs) does not carry the key, and strict mode
        // throws on $user->email_verified_at for it. A guard-loaded user always has the full row.
        $verifiedAt = $user->getAttributes()['email_verified_at'] ?? null;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'email_verified_at' => $verifiedAt !== null ? $user->email_verified_at?->toIso8601String() : null,
            'status' => $user->status,
            // Phase 4 language: the stored choice (en|bn). Read through the raw attributes like
            // email_verified_at above: a model that was never re-read from the database does not
            // carry the key, and strict mode throws on $user->locale for it.
            'locale' => $user->getAttributes()['locale'] ?? 'en',
            // Brief L Lane A: the account's own phone from customer sign-up (null for
            // older/organizer accounts). Raw attributes, like locale above.
            'phone' => ($phone = $user->getAttributes()['phone'] ?? null) !== '' ? $phone : null,
            'roles' => $assignments->map(fn (UserRoleAssignment $a) => [
                'role' => $a->role->key,
                'scope_type' => $a->scope_type,
                'scope_id' => $a->scope_id,
            ])->values()->all(),
            // Brief F point 21: how many of this account's payments failed and how many succeeded.
            'payments' => [
                'failed' => (int) ($payments[Payment::STATUS_FAILED] ?? 0),
                'succeeded' => (int) ($payments[Payment::STATUS_SUCCEEDED] ?? 0),
            ],
            'organizer_memberships' => $assignments
                ->filter(fn ($a) => $a->role->key === 'organizer' && $a->scope_type === UserRoleAssignment::SCOPE_ORGANIZER && isset($orgs[$a->scope_id]))
                ->map(fn ($a) => ['id' => $a->scope_id, 'name' => $orgs[$a->scope_id]->name, 'status' => $orgs[$a->scope_id]->status])
                ->unique('id')->values()->all(),
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }
}
