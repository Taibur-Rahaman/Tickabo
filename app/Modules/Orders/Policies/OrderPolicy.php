<?php

namespace App\Modules\Orders\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AccessControl;
use App\Modules\Orders\Models\Order;
use Illuminate\Auth\Access\Response;

/** Customers see only their own orders. Other people's orders answer 404, not 403. */
final class OrderPolicy
{
    public function __construct(private readonly AccessControl $access) {}

    public function view(User $user, Order $order): Response
    {
        return $this->access->can($user, 'orders.view_own') && hash_equals((string) $order->user_id, (string) $user->id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function create(User $user): Response
    {
        return $this->access->can($user, 'orders.create') ? Response::allow() : Response::deny();
    }
}
