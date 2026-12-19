<?php

namespace App\Modules\Tickets\Http\Controllers;

use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\Models\Ticket;
use App\Modules\Tickets\Services\EntryPassBuilder;
use Illuminate\Support\Facades\URL;
use App\Modules\Tickets\Services\TicketRenderer;
use App\Support\PublicCode;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Task 24: the account page ticket emails link to (GET /account/tickets/{code}).
 *
 * The code alone grants nothing. A visitor without a valid bearer token gets the sign-in shell — the
 * same in-page sign-in as /scanner and /organizer/history, because there is no standalone sign-in
 * page in this repo — and sees no ticket data at all. A signed-in holder gets the same themed
 * rendering as GET /api/tickets/{code}/view, from the same TicketRenderer and the same QR helpers;
 * another user's ticket and an unknown code both answer 404 with no hint either way.
 *
 * PATCH-13: the same holder's bearer request marked "X-Tickabo-Panel: mount" (sent only by /panel-assets/session.js)
 * gets this page's signed-in shell instead (customer nav + the empty ticket frame), so the persisted sign-in can be
 * mounted here like on every other panel page; the ticket itself still comes from GET /api/tickets/{code}/view.
 *
 * The raw QR credential is never in the HTML as text — only the rendered QR image carries it.
 * A consumed/refunded ticket shows its real status (TicketRenderer's notice) and no QR.
 */
final class AccountTicketPageController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(private readonly TicketRenderer $renderer) {}

    public function page(Request $request, string $code): Response
    {
        $pdfUrl = null;
        $refundOrderCode = null;
        $user = $request->user('sanctum');
        if ($user !== null && $user->isActive() && PublicCode::isValid('TK', 10, $code)) {
            $ticket = Ticket::query()->where('public_code', $code)->where('holder_user_id', $user->id)->first();
            if ($ticket !== null) {
                // Brief K: the on-screen ticket carries its own Download PDF button (Brief J signed
                // ticket-files link) while the ticket is usable; the anonymous shell never sees it.
                $order = Order::query()->find($ticket->order_id);
                // Brief L (TE-03): the ticket page links to the refund request, prefilled with
                // this order's code. Only the signed-in holder of a paid order ever sees it;
                // the anonymous shell carries no order code.
                if ($order !== null && $order->status === Order::STATUS_PAID) {
                    $refundOrderCode = $order->public_code;
                }
                if ($ticket->status === Ticket::STATUS_ISSUED && $order !== null
                    && $order->status === Order::STATUS_PAID && ! EntryPassBuilder::validationClosed($order)) {
                    $pdfUrl = url(URL::temporarySignedRoute('ticket-files.ticket', now()->addHours(2), ['code' => $ticket->public_code], absolute: false));
                }
                // PATCH-13: session.js mounting the signed-in page into the login shell asks for the page itself
                // (nav + the ticket frame, still no ticket data in it); any other bearer request gets the ticket.
                if ($request->header('X-Tickabo-Panel') !== 'mount') {
                    return CustomerTicketController::htmlResponse($this->renderer->render($ticket));
                }
            } else {
                abort(404);
            }
        }

        return response()->view('account-ticket', [
            'apiBase' => rtrim(url('/api'), '/'),
            'code' => $code,
            'pdfUrl' => $pdfUrl,
            'refundOrderCode' => $refundOrderCode,
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }
}
