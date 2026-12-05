<?php

namespace App\Modules\Tickets\Http\Controllers;

use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\Models\Ticket;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * P1 (minimal): the customer's own orders + tickets list (GET /account).
 *
 * Same shell pattern as Task 24 (GET /account/tickets/{code}): no session/cookie/CSRF, the bearer
 * token lives in the shared panel session (PATCH-13: /panel-assets/session.js), and the sign-in form is inline. A visitor without a bearer token gets
 * the sign-in shell and sees no order or ticket data at all. A signed-in customer gets the list
 * rendered server-side (the same fields GET /api/orders and GET /api/tickets return — no new
 * endpoint, no API change); after an in-page sign-in the JS fetches those two endpoints and
 * renders the same list client-side. Ownership is absolute: both queries are scoped to the
 * signed-in customer, so another customer's orders and tickets can never appear.
 *
 * The raw QR credential is never in this page (the list shows ticket codes and states only; the
 * themed ticket with its QR lives behind /account/tickets/{code}). No "commission"/"fee" text
 * appears anywhere on the page.
 */
final class CustomerAccountPageController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function page(Request $request): Response
    {
        $user = $request->user('sanctum');
        $orders = null;
        $tickets = null;
        if ($user !== null && $user->isActive()) {
            $orders = $this->ordersFor($user->id);
            $tickets = $this->ticketsFor($user->id);
        }

        return response()->view('account', [
            'apiBase' => rtrim(url('/api'), '/'),
            'orders' => $orders,
            'tickets' => $tickets,
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }

    /**
     * Same fields as GET /api/orders (PlacesOrders::presentOrder), minus the payment block — the
     * list needs code, status, total and date only — plus the same signed PDF link, so the plain
     * anchor on this page downloads (portal QA #10: the browser sends no bearer token).
     */
    private function ordersFor(string $userId): array
    {
        return Order::query()->where('user_id', $userId)->latest()->limit(100)->get()
            ->map(fn (Order $o) => [
                'public_code' => $o->public_code,
                'status' => $o->status,
                'total_minor' => $o->total_minor,
                'currency' => $o->currency,
                'pdf_url' => $o->status === Order::STATUS_PAID
                    ? url(URL::temporarySignedRoute('orders.tickets.pdf.signed', now()->addHours(2), ['code' => $o->public_code], absolute: false))
                    : null,
                'created_at' => $o->created_at?->toIso8601String(),
            ])->all();
    }

    /**
     * Same fields as GET /api/tickets list rows (CustomerTicketController::row), same holder-only
     * scope — duplicated here because that query is private to the API controller and this page
     * must not add an endpoint to fetch them.
     */
    private function ticketsFor(string $userId): array
    {
        $rows = DB::table('tickets as t')
            ->join('events as e', 'e.id', '=', 't.event_id')
            ->join('ticket_types as tt', 'tt.id', '=', 't.ticket_type_id')
            ->join('orders as o', 'o.id', '=', 't.order_id')
            ->select(['t.public_code', 't.status', 't.issued_at', 't.consumed_at',
                'e.public_code as event_code', 'e.title as event_title', 'e.venue as event_venue', 'e.starts_at as event_starts_at',
                'tt.name as ticket_type', 'o.public_code as order_code'])
            ->where('t.holder_user_id', $userId)
            ->orderByDesc('t.issued_at')->orderBy('t.id')
            ->get();
        $iso = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->toIso8601ZuluString() : null;

        return $rows->map(fn ($r) => [
            'code' => $r->public_code,
            'status' => $r->status,
            'ticket_type' => $r->ticket_type,
            'order_code' => $r->order_code,
            'event' => ['code' => $r->event_code, 'title' => $r->event_title, 'venue' => $r->event_venue, 'starts_at' => $iso($r->event_starts_at)],
            'issued_at' => $iso($r->issued_at),
            'consumed_at' => $iso($r->consumed_at),
        ])->all();
    }
}
