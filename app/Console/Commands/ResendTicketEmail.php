<?php

namespace App\Console\Commands;

use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\Services\TicketEmailDelivery;
use App\Support\PublicCode;
use Illuminate\Console\Command;

/**
 * Task 10: re-sends ticket emails that did not go out. Operator/CLI only (no HTTP route).
 *
 * Only tickets that are still issued and not yet `sent` are included, so a ticket is never emailed twice.
 * Each order is limited to tickabo.tickets.email_resend_per_hour attempts per hour. The recipient is
 * always the order owner. Output shows order and ticket codes only, never addresses or credentials.
 */
final class ResendTicketEmail extends Command
{
    protected $signature = 'tickabo:resend-ticket-email
        {order? : Public order code, e.g. OR-XXXXXXXXXX}
        {--all-failed : Resend every order with a failed (or stuck pending) ticket email}
        {--limit=50 : With --all-failed, the most orders to process in one run}';

    protected $description = 'Re-send the ticket email for an order whose email failed (never re-sends a ticket already sent)';

    public function handle(TicketEmailDelivery $delivery): int
    {
        $code = $this->argument('order');
        if (($code === null) === (! $this->option('all-failed'))) {
            $this->error('Give either an order code or --all-failed.');

            return self::INVALID;
        }

        if ($code !== null) {
            $order = PublicCode::isValid('OR', 10, $code) ? Order::query()->where('public_code', $code)->first() : null;
            if (! $order) {
                $this->error('Order not found.');

                return self::FAILURE;
            }
            $outcome = $delivery->resend($order);
            $this->line("{$order->public_code}: {$outcome}");

            return $outcome === TicketEmailDelivery::FAILED || $outcome === TicketEmailDelivery::RATE_LIMITED ? self::FAILURE : self::SUCCESS;
        }

        $limit = max(1, min(500, (int) $this->option('limit')));
        $counts = [];
        foreach ($delivery->ordersAwaitingEmail($limit) as $orderId) {
            $order = Order::query()->find($orderId);
            if (! $order) {
                continue;
            }
            $outcome = $delivery->resend($order);
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
            $this->line("{$order->public_code}: {$outcome}");
        }
        ksort($counts);
        $this->info('Done. '.($counts ? implode(', ', array_map(fn ($k, $v) => "{$k}={$v}", array_keys($counts), $counts)) : 'Nothing to resend.'));

        return self::SUCCESS;
    }
}
