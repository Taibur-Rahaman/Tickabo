<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\RefundRequest;
use App\Support\PublicCode;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Task 26: customer refund REQUESTS (self-serve request, organizer/admin executes).
 *
 *  GET  /refund-request      public page shell (same pattern as the reset-password page)
 *  POST /api/refund-requests public endpoint, rate limited (see RouteProtectionTest::PUBLIC_ROUTES)
 *
 * Requesting is NOT refunding. This flow only creates one Pending record; it never calls
 * RefundService::refund(), never changes the order, tickets or payments, and never moves money.
 * Execution stays organizer/admin-only through the existing refund routes (RUNBOOK_REFUND.md).
 * One request per order, enforced in code and by the unique index — a second request for the same
 * order is blocked even if the details differ, and gets the same response shape.
 */
final class RefundRequestController
{
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; "
        ."connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

    public function __construct(private readonly AuditLogger $audit) {}

    public function page(): Response
    {
        return response()->view('refund-request', [
            'apiBase' => rtrim(url('/api'), '/'),
        ])->withHeaders([
            'Content-Security-Policy' => self::CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-cache, no-store',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'order_code' => ['required', 'string', 'max:20'],
            'name' => ['required', 'string', 'max:255'],
            'mobile' => ['required', 'string', 'max:20'],
            'event' => ['required', 'string', 'max:255'],
            'ticket_price' => ['required', 'string', 'max:20'],
            'bkash_trxid' => ['required', 'string', 'max:32'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        // The order must exist. Same message whether the code is malformed or unknown: no enumeration.
        $code = strtoupper(trim($data['order_code']));
        $order = PublicCode::isValid('OR', 10, $code)
            ? Order::query()->where('public_code', $code)->first()
            : null;
        if ($order === null) {
            throw ValidationException::withMessages(['order_code' => 'We could not find that order. Check the order code and try again.']);
        }

        // One request per order — checked first, so a second request is blocked even if its details differ.
        $existing = RefundRequest::query()->where('order_id', $order->id)->first();
        if ($existing !== null) {
            return response()->json(['data' => $this->row($order, $existing, true)]);
        }

        $event = Event::query()->findOrFail($order->event_id);
        // If the customer gave an event CODE it must be this order's event; a name is taken as given
        // (the record's event is always the order's event — never trusted from the form).
        if (PublicCode::isValid('EV', 6, strtoupper(trim($data['event']))) && strtoupper(trim($data['event'])) !== $event->public_code) {
            throw ValidationException::withMessages(['event' => 'That event does not match this order.']);
        }

        // The price is never trusted from the form: it must equal the order total, or one ticket's unit price.
        $priceMinor = $this->parseTakaToMinor($data['ticket_price']);
        $unitPrices = $order->items()->pluck('unit_price_minor')->all();
        if ($priceMinor === null || ($priceMinor !== (int) $order->total_minor && ! in_array($priceMinor, $unitPrices, true))) {
            throw ValidationException::withMessages(['ticket_price' => 'That price does not match this order. Check the amount you paid.']);
        }

        $mobile = $this->normalizeMobile($data['mobile']);
        if ($mobile === null) {
            throw ValidationException::withMessages(['mobile' => 'Enter a valid Bangladeshi mobile number, e.g. 01712345678.']);
        }

        $trxid = strtoupper(trim($data['bkash_trxid']));
        if (! preg_match('/^[A-Z0-9]{8,20}$/', $trxid)) {
            throw ValidationException::withMessages(['bkash_trxid' => 'Enter the bKash transaction ID from your payment.']);
        }

        try {
            $created = DB::transaction(function () use ($order, $event, $data, $priceMinor, $mobile, $trxid) {
                // Lock the order so two simultaneous requests cannot both create a record.
                Order::query()->lockForUpdate()->findOrFail($order->id);
                if (RefundRequest::query()->where('order_id', $order->id)->exists()) {
                    return null;
                }

                return RefundRequest::create([
                    'order_id' => $order->id,
                    'event_id' => $event->id,
                    'requester_name' => trim($data['name']),
                    'mobile' => $mobile,
                    'ticket_price_minor' => $priceMinor,
                    'bkash_trxid' => $trxid,
                    'reason' => trim($data['reason']),
                    'status' => RefundRequest::STATUS_PENDING,
                ]);
            }, attempts: 3);
        } catch (QueryException $e) {
            // Unique index on order_id: a concurrent duplicate lost the race. MySQL says "Duplicate entry",
            // SQLite says "UNIQUE constraint failed" — both name the refund_requests table.
            $msg = $e->getMessage();
            if (str_contains($msg, 'refund_requests') && (str_contains($msg, 'Duplicate') || str_contains($msg, 'UNIQUE constraint'))) {
                $existing = RefundRequest::query()->where('order_id', $order->id)->firstOrFail();

                return response()->json(['data' => $this->row($order, $existing, true)]);
            }
            throw $e;
        }
        if ($created === null) {
            $existing = RefundRequest::query()->where('order_id', $order->id)->firstOrFail();

            return response()->json(['data' => $this->row($order, $existing, true)]);
        }

        // Who/when/order only — no PII in the audit metadata (the record itself holds name/mobile).
        $this->audit->record('refund.requested', 'success', null, 'order', $order->id, [
            'refund_request_id' => $created->id, 'order_code' => $order->public_code, 'status' => RefundRequest::STATUS_PENDING,
        ]);

        return response()->json(['data' => $this->row($order, $created, false)], 201);
    }

    /** @return array{order_code: string, status: string, requested_at: string, already_requested: bool, message: string} */
    private function row(Order $order, RefundRequest $req, bool $already): array
    {
        $event = Event::query()->findOrFail($order->event_id);
        $date = $req->created_at->setTimezone($event->timezone ?: 'Asia/Dhaka')->format('j M Y');

        return [
            'order_code' => $order->public_code,
            'status' => 'Pending',
            'requested_at' => $req->created_at->toIso8601String(),
            'already_requested' => $already,
            'message' => $already
                ? "A refund was already requested for this order on {$date}. Status: Pending."
                : 'Refund request received. Status: Pending — the organizer will review it and return the money by hand.',
        ];
    }

    /** "2500", "2,500", "৳2,500" and "2500.50" all parse; anything else is null. */
    private function parseTakaToMinor(string $raw): ?int
    {
        $clean = str_replace(['৳', ',', ' '], '', trim($raw));
        if (! preg_match('/^\d+(\.\d{1,2})?$/', $clean)) {
            return null;
        }

        return (int) round((float) $clean * 100);
    }

    /** "+8801712345678", "8801712345678" and "01712-345678" all normalize to 01712345678; anything else is null. */
    private function normalizeMobile(string $raw): ?string
    {
        $digits = preg_replace('/[^0-9+]/', '', trim($raw)) ?? '';
        $digits = preg_replace('/^\+?88/', '', $digits) ?? '';

        return preg_match('/^01[3-9]\d{8}$/', $digits) ? $digits : null;
    }
}
