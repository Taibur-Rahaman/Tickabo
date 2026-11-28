<?php

namespace App\Modules\Identity\Listeners;

use App\Modules\Orders\Services\GuestOrderClaim;
use Illuminate\Auth\Events\Verified;

/** OD-038: the moment a buyer verifies their email, their guest orders move into the account. */
final class ClaimGuestOrders
{
    public function __construct(private readonly GuestOrderClaim $claim) {}

    public function handle(Verified $event): void
    {
        $this->claim->claimFor($event->user);
    }
}
