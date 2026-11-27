<?php

namespace App\Modules\Orders\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;

/**
 * Task 28 (OD-035): the person behind an order, for the places that address them (payment provider customer
 * fields, the PDF entry pass). A guest order answers from its own buyer columns; an account order from the
 * users row, exactly as before. No users row is read, created or needed for a guest.
 *
 * Personal data: keep it in memory. Never log it or put it in a URL.
 */
final class OrderContact
{
    private function __construct(
        public readonly bool $guest,
        public readonly ?string $name,
        public readonly ?string $email,
        public readonly ?string $phone, // guests only; accounts store no phone
    ) {}

    public static function of(Order $order): self
    {
        if ($order->user_id === null) {
            return new self(true, $order->buyer_name, $order->buyer_email, $order->buyer_phone);
        }
        $user = User::query()->find($order->user_id, ['id', 'name', 'email']);

        return new self(false, $user?->name, $user?->email, null);
    }
}
