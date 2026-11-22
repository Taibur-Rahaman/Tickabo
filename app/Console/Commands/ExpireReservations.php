<?php

namespace App\Console\Commands;

use App\Modules\Orders\Services\OrderService;
use Illuminate\Console\Command;

final class ExpireReservations extends Command
{
    protected $signature = 'tickabo:expire-reservations';

    protected $description = 'Release inventory held by unpaid orders past their reservation window';

    public function handle(OrderService $orders): int
    {
        $this->info('Expired orders: '.$orders->expireStale());

        return self::SUCCESS;
    }
}
