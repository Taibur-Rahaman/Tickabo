<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Http\Controllers\Concerns\PlacesOrders;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderBuyer;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Tickets\Models\Ticket;
use App\Support\BdMobile;
use App\Support\PublicCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/**
 * Task 28 (OD-035): guest checkout, i.e. buying without an account.
 *
 *  POST /api/guest/orders         creates a guest order (same rules, body and errors as POST /api/orders, plus
 *                                 the buyer's name / phone / email). Public, rate limited, optional Idempotency-Key.
 *  POST /api/guest/orders/lookup  the buyer's way back to their tickets: order code + the email used at checkout.
 *                                 Public, rate limited. The email travels in the body, never in a URL.
 *
 * No account is created, at any point, for a guest. The buyer's name, email and phone are personal data: they
 * are stored on the order and nowhere else, never logged and never written to audit metadata.
 */
final class GuestOrderController
{
    use PlacesOrders;

    /** One answer for "no such order" and "wrong email", so the lookup cannot be used to probe either. */
    private const NOT_FOUND = 'We could not find an order with that code and email address.';

    public function __construct(private readonly OrderService $orders, private readonly AuditLogger $audit) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->orderRules() + [
            'buyer' => ['required', 'array'],
            // Same rules as POST /api/auth/register for name and email.
            'buyer.name' => ['required', 'string', 'min:2', 'max:100'],
            'buyer.email' => ['required', 'string', 'email:rfc', 'max:255'],
            'buyer.phone' => ['required', 'string', 'max:20'],
        ]);
        // Same rule as the Task 26 refund-request form: a Bangladeshi mobile number, stored as 01XXXXXXXXX.
        $phone = BdMobile::normalize($data['buyer']['phone']);
        if ($phone === null) {
            throw ValidationException::withMessages(['buyer.phone' => 'Enter a valid Bangladeshi mobile number, e.g. 01712345678.']);
        }
        $buyer = ['name' => $data['buyer']['name'], 'email' => $data['buyer']['email'], 'phone' => $phone];
        $lines = $this->orderLines($data);

        return $this->placeOrder($request, fn (?string $key) => $this->orders->createGuest($buyer, $lines, $key, $data['gateway'] ?? null));
    }

    /**
     * Returns the order's status and its tickets (public codes, never a QR credential) with a signed, expiring
     * PDF link per usable ticket, ONLY when the email matches the order's buyer_email. An unknown code, a
     * malformed code, an account's order and a wrong email all get the same 404.
     */
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'public_code' => ['required', 'string', 'max:20'],
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
        ]);
        $code = strtoupper(trim($data['public_code']));
        $order = PublicCode::isValid('OR', 10, $code)
            ? Order::query()->where('public_code', $code)->whereNull('user_id')->first()
            : null;
        // Compared in both cases, so an unknown code costs the same as a wrong address.
        $matches = hash_equals((string) ($order?->buyer_email ?? ''), OrderBuyer::normalizeEmail($data['email']));
        if ($order === null || ! $matches) {
            // Order code only (a public, non-secret code). Never the address that was tried.
            $this->audit->record('guest.order_lookup', 'failure', null, 'order', $order?->id, ['order_code' => substr($code, 0, 20)]);

            return response()->json(['message' => self::NOT_FOUND], 404);
        }

        $event = Event::query()->findOrFail($order->event_id);
        $tickets = Ticket::query()->where('order_id', $order->id)->orderBy('order_item_id')->orderBy('sequence')->get();
        $types = TicketType::query()->whereIn('id', $tickets->pluck('ticket_type_id')->unique()->all())->pluck('name', 'id');
        $expires = now()->addHours(max(1, (int) config('tickabo.tickets.guest_pdf_link_ttl_hours', 24)));
        $paid = $order->status === Order::STATUS_PAID;
        $anyLink = false;

        $rows = $tickets->map(function (Ticket $t) use ($types, $expires, $paid, &$anyLink) {
            $usable = $paid && $t->status === Ticket::STATUS_ISSUED; // the same tickets the Task 19 pass prints
            $anyLink = $anyLink || $usable;

            return [
                'public_code' => $t->public_code,
                'ticket_type' => (string) ($types[$t->ticket_type_id] ?? ''),
                'status' => $t->status,
                // Signed with APP_KEY over path + expiry; a fresh link on every successful lookup. The PDF holds
                // the QR; this response never does.
                'pdf_url' => $usable ? url(URL::temporarySignedRoute('guest.tickets.pdf', $expires, ['code' => $t->public_code], absolute: false)) : null,
            ];
        })->all();

        $this->audit->record('guest.order_lookup', 'success', null, 'order', $order->id, ['order_code' => $order->public_code]);

        return response()->json(['data' => [
            'public_code' => $order->public_code,
            'status' => $order->status,
            'total_minor' => $order->total_minor,
            'currency' => $order->currency,
            'created_at' => $order->created_at?->toIso8601String(),
            'event' => [
                'public_code' => $event->public_code,
                'title' => $event->title,
                'venue' => $event->venue,
                'timezone' => $event->timezone,
                'starts_at' => $event->starts_at?->toIso8601String(),
            ],
            'tickets' => $rows,
            'pdf_links_expire_at' => $anyLink ? $expires->toIso8601String() : null,
        ]], 200, ['Cache-Control' => 'no-store, private']);
    }
}
