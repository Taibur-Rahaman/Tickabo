<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\CheckoutToken;
use App\Modules\Tickets\Services\TicketFileLinks;
use App\Support\PublicCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Brief J: POST /api/checkout/orders/{code}/tickets — the post-purchase page's data.
 *
 * Body: { "token": "<checkout token>" } (the one POST /api/guest/orders returned to this browser). When the
 * token is the order's own (CheckoutToken::matches), answers the order's status and its tickets, each with a
 * signed link to its own PDF (download + view) and, for several tickets, one ZIP link (TicketFileLinks).
 * While the payment is still being confirmed the status says so and there are no links yet; the page asks
 * again.
 *
 * Guest orders only: an account's order is listed in My tickets, as before. An unknown code, a malformed code,
 * an account's order, a wrong or expired token all get the same 404, so the endpoint cannot be used to probe
 * which orders exist, and one order's token never opens another's tickets.
 */
final class CheckoutTicketsController
{
    private const NOT_FOUND = 'We could not open this order from this browser. Your ticket email has the PDFs attached.';

    public function __construct(private readonly TicketFileLinks $links, private readonly AuditLogger $audit) {}

    public function __invoke(Request $request, string $code): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:100']]);
        $code = strtoupper(trim($code));
        $order = PublicCode::isValid('OR', 10, $code)
            ? Order::query()->where('public_code', $code)->whereNull('user_id')->first()
            : null;
        if ($order === null || ! CheckoutToken::matches($order, $data['token'])) {
            $this->audit->record('checkout.tickets', 'failure', null, 'order', $order?->id, ['order_code' => substr($code, 0, 20)]);

            return response()->json(['message' => self::NOT_FOUND], 404, ['Cache-Control' => 'no-store, private']);
        }

        return response()->json(['data' => $this->links->present($order)], 200, ['Cache-Control' => 'no-store, private']);
    }
}
