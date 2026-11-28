<?php

namespace App\Modules\Orders\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Support\Facades\DB;

/**
 * OD-038 follow-up: claim a buyer's guest orders into their account — but only after the buyer verifies
 * the same email address. A guest order is converted into an account order: user_id is set and the buyer
 * columns are cleared (chk_orders_buyer allows one or the other, never both), and the order's tickets get
 * holder_user_id so they show in /api/tickets and on the account ticket page. The account's name and
 * email are the contact from then on; the guest phone is not retained on the order (account orders never
 * have one). The guest code+email lookup keeps working for orders that are still guests; a claimed order
 * answers 404 there, exactly like any other account order.
 *
 * Runs on the Verified event, so it also covers a buyer who verifies long after registering. Idempotent:
 * only still-guest orders match, so verifying twice claims nothing twice. The buyer email never reaches
 * the audit trail or a log line: audit rows carry the order code only.
 */
final class GuestOrderClaim
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Links every still-guest order bought with the user's email. Returns how many were claimed. */
    public function claimFor(User $user): int
    {
        $email = OrderBuyer::normalizeEmail($user->email);

        return DB::transaction(function () use ($user, $email) {
            $orders = Order::query()->whereNull('user_id')->where('buyer_email', $email)->get(['id', 'public_code']);
            if ($orders->isEmpty()) {
                return 0;
            }
            $ids = $orders->pluck('id')->all();
            Order::query()->whereIn('id', $ids)->update([
                'user_id' => $user->id, 'buyer_name' => null, 'buyer_email' => null, 'buyer_phone' => null,
            ]);
            Ticket::query()->whereIn('order_id', $ids)->whereNull('holder_user_id')->update(['holder_user_id' => $user->id]);
            foreach ($orders as $order) {
                $this->audit->record('order.guest_claimed', 'success', $user->id, 'order', $order->id, ['order_code' => $order->public_code]);
            }

            return $orders->count();
        });
    }
}
