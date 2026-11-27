<?php

namespace App\Modules\Tickets\Http\Controllers;

use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\EntryPassBuilder;
use App\Modules\Tickets\Services\EntryPassPdfRenderer;
use App\Support\PublicCode;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Task 28 (OD-035): GET /api/guest/tickets/{code}/pdf, a guest ticket's PDF entry pass behind a signed,
 * expiring URL. The link is handed out only by a successful guest lookup (order code + buyer email) and is
 * signed with APP_KEY over the path and the expiry, so it cannot be built, extended or pointed at another
 * ticket by anyone else. Rendered by the Task 19 builder and renderer (same page, same QR), on demand.
 *
 * Guest tickets only: a ticket that belongs to an account answers 404 here whatever the signature says, so
 * Task 19's owner-only download (GET /api/orders/{code}/tickets.pdf) stays the only way to an account's pass.
 */
final class GuestTicketPdfController
{
    public function __construct(private readonly EntryPassBuilder $passes, private readonly EntryPassPdfRenderer $renderer) {}

    public function __invoke(Request $request, string $code): Response
    {
        if (! $request->hasValidRelativeSignature()) {
            return response()->json(['message' => 'This download link is not valid any more. Look up your order again to get a new one.'], 403);
        }
        abort_unless(PublicCode::isValid('TK', 10, $code), 404);
        $ticket = Ticket::query()->where('public_code', $code)->whereNull('holder_user_id')->firstOrFail();
        $order = Order::query()->whereKey($ticket->order_id)->whereNull('user_id')->firstOrFail();

        // Same rule as the Task 19 pass: a paid order's tickets that can still be used.
        if ($order->status !== Order::STATUS_PAID || $ticket->status !== Ticket::STATUS_ISSUED) {
            return response()->json(['message' => 'This ticket can no longer be downloaded.'], 422);
        }

        return response($this->renderer->render($this->passes->build($order, [$ticket])), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="tickabo-ticket-'.$ticket->public_code.'.pdf"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
