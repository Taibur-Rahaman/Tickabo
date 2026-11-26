<?php

namespace App\Console\Commands;

use App\Modules\Orders\Services\OrderIdempotency;
use Illuminate\Console\Command;

/** Task 18 (OD-033). Scheduled hourly in routes/console.php. Safe to run any time; deletes only expired keys. */
final class PruneIdempotencyKeys extends Command
{
    protected $signature = 'tickabo:prune-idempotency-keys';

    protected $description = 'Delete order Idempotency-Keys past their TTL';

    public function handle(OrderIdempotency $keys): int
    {
        $total = 0;
        do {
            $total += $n = $keys->prune();
        } while ($n > 0);
        $this->info('Expired idempotency keys deleted: '.$total);

        return self::SUCCESS;
    }
}
