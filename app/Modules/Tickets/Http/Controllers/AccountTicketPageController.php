<?php

namespace App\Modules\Tickets\Http\Controllers;

use App\Modules\Tickets\Models\Ticket;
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
        $user = $request->user('sanctum');
        if ($user !== null && $user->isActive() && PublicCode::isValid('TK', 10, $code)) {
            $ticket = Ticket::query()->where('public_code', $code)->where('holder_user_id', $user->id)->first();
            if ($ticket !== null) {
                return CustomerTicketController::htmlResponse($this->renderer->render($ticket));
            }
            abort(404);
        }

        return response()->view('account-ticket', [
            'apiBase' => rtrim(url('/api'), '/'),
            'code' => $code,
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }
}
