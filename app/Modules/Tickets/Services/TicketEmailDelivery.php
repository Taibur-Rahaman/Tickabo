<?php

namespace App\Modules\Tickets\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\TicketType;
use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\Mail\TicketsIssuedMail;
use App\Modules\Tickets\Models\Ticket;
use App\Support\Qr\QrPng;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Task 10 (OD-004 / A2): emails an order's tickets to the order owner. Best effort, on the request path
 * (no queue worker until Phase 3).
 *
 * The one rule: mail can never lose a ticket. Nothing here throws. Delivery runs only after the issuing
 * transaction has committed, so a mail failure cannot roll back a payment or an issued ticket, and the
 * account page (GET /api/tickets/{code}) shows the ticket whatever happened to the email.
 *
 * - One email per order, to the ORDER OWNER's address (orders.user_id), never anyone else's.
 * - Only tickets that are still `issued` and not already `sent` go in it. A ticket marked sent is never
 *   emailed again (dedupe on ticket id), so retries and duplicate triggers cannot send it twice.
 * - The QR in the email is rendered from CredentialService::reveal(), the exact value the account page
 *   returns. The raw credential exists only in memory and inside the PNG; it is never put in a URL, a log
 *   line or audit metadata. The only link points at the authenticated account page, keyed by the public
 *   ticket code (which grants nothing on its own, spec §7).
 * - Per-order cache lock: two deliveries of the same order cannot run at once.
 */
final class TicketEmailDelivery
{
    public const SENT = 'sent';
    public const FAILED = 'failed';
    public const NOTHING_TO_SEND = 'nothing_to_send';
    public const BUSY = 'busy';
    public const RATE_LIMITED = 'rate_limited';

    public function __construct(private readonly CredentialService $credentials, private readonly AuditLogger $audit) {}

    /**
     * Call from inside the transaction that issues the order's tickets. The email goes out after that
     * transaction commits (immediately if there is none) and never if it rolls back.
     */
    public function afterIssuance(string $orderId): void
    {
        try {
            // Every ticket issued from Task 10 on starts as pending, so a delivery that never ran (process killed,
            // cache down) is still visible to `tickabo:resend-ticket-email --all-failed`.
            DB::table('tickets')->where('order_id', $orderId)->whereNull('email_status')
                ->update(['email_status' => Ticket::EMAIL_PENDING]);
        } catch (Throwable $e) {
            $this->logFailure($orderId, [], 'issuance', $e);
        }
        try {
            DB::afterCommit(fn () => $this->deliver($orderId, 'issuance'));
        } catch (Throwable $e) {
            $this->logFailure($orderId, [], 'issuance', $e);
        }
    }

    /** Operator resend (tickabo:resend-ticket-email). Rate limited per order so it cannot spam an address. */
    public function resend(Order $order): string
    {
        $key = 'ticket-email-resend:'.$order->id;
        $max = max(1, (int) config('tickabo.tickets.email_resend_per_hour', 3));
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return self::RATE_LIMITED;
        }
        $outcome = $this->deliver($order->id, 'resend');
        if (in_array($outcome, [self::SENT, self::FAILED], true)) {
            RateLimiter::hit($key, 3600); // only real send attempts count
        }

        return $outcome;
    }

    /**
     * Orders that still owe an email: a ticket marked failed, or one stuck in pending for longer than
     * $stalePendingMinutes (its delivery never finished). Tickets issued before Task 10 (NULL) are not included.
     *
     * @return list<string> order ids
     */
    public function ordersAwaitingEmail(int $limit, int $stalePendingMinutes = 15): array
    {
        return DB::table('tickets')->where('status', Ticket::STATUS_ISSUED)
            ->where(fn ($q) => $q->where('email_status', Ticket::EMAIL_FAILED)
                ->orWhere(fn ($q) => $q->where('email_status', Ticket::EMAIL_PENDING)
                    ->where('issued_at', '<', now()->subMinutes($stalePendingMinutes))))
            ->distinct()->orderBy('order_id')->limit($limit)->pluck('order_id')->all();
    }

    /** @return string one of the class constants. Never throws. */
    public function deliver(string $orderId, string $trigger): string
    {
        try {
            $lock = Cache::lock('ticket-email:'.$orderId, 120);
            if (! $lock->get()) {
                return self::BUSY;
            }
            try {
                return $this->send($orderId, $trigger);
            } finally {
                $lock->release();
            }
        } catch (Throwable $e) {
            $this->logFailure($orderId, [], $trigger, $e);

            return self::FAILED;
        }
    }

    private function send(string $orderId, string $trigger): string
    {
        $order = Order::query()->find($orderId);
        if (! $order || $order->status !== Order::STATUS_PAID) {
            return self::NOTHING_TO_SEND;
        }
        $tickets = Ticket::query()->where('order_id', $order->id)->where('status', Ticket::STATUS_ISSUED)
            ->where(fn ($q) => $q->whereNull('email_status')->orWhere('email_status', '!=', Ticket::EMAIL_SENT))
            ->orderBy('order_item_id')->orderBy('sequence')->get();
        if ($tickets->isEmpty()) {
            return self::NOTHING_TO_SEND;
        }
        $ids = $tickets->pluck('id')->all();
        $codes = $tickets->pluck('public_code')->all();
        $this->mark($ids, Ticket::EMAIL_PENDING);

        try {
            $owner = User::query()->findOrFail($order->user_id);
            if (! is_string($owner->email) || $owner->email === '') {
                throw new \RuntimeException('Order owner has no email address.');
            }
            $mail = $this->build($order, $tickets->all());
            Mail::to($owner->email, $owner->name)->send($mail);
        } catch (Throwable $e) {
            $this->mark($ids, Ticket::EMAIL_FAILED);
            $this->logFailure($order->id, $codes, $trigger, $e, $order->public_code);

            return self::FAILED;
        }

        $this->mark($ids, Ticket::EMAIL_SENT, now());
        $this->audit->record('tickets.emailed', 'success', null, 'order', $order->id, [
            'ticket_codes' => $codes, 'trigger' => $trigger,
        ]);

        return self::SENT;
    }

    /** @param  list<Ticket>  $tickets */
    private function build(Order $order, array $tickets): TicketsIssuedMail
    {
        $event = Event::query()->findOrFail($order->event_id);
        $types = TicketType::query()->whereIn('id', array_map(fn (Ticket $t) => $t->ticket_type_id, $tickets))->pluck('name', 'id');
        $tz = $event->timezone ?: config('app.timezone', 'UTC');
        $startsAt = $event->starts_at ? Carbon::parse($event->starts_at)->setTimezone($tz) : null;

        $entries = [];
        foreach ($tickets as $t) {
            $raw = $this->credentials->reveal($t); // same value GET /api/tickets/{code} returns
            if ($raw === null) {
                throw new \RuntimeException('Ticket has no active credential.');
            }
            $entries[] = [
                'code' => $t->public_code,
                'ticket_type' => (string) ($types[$t->ticket_type_id] ?? ''),
                'qr_png' => QrPng::render($raw),
                'url' => $this->accountUrl($t->public_code),
            ];
            unset($raw);
        }

        return new TicketsIssuedMail(
            orderCode: $order->public_code,
            eventTitle: (string) $event->title,
            venue: (string) ($event->venue ?? ''),
            startsAt: $startsAt ? $startsAt->format('l, j F Y, g:i A').' ('.$tz.')' : '',
            tickets: $entries,
        );
    }

    /** Authenticated account page for the ticket. Public code only: it grants nothing without the owner's login. */
    private function accountUrl(string $code): string
    {
        $base = config('tickabo.tickets.account_url') ?: rtrim((string) config('app.url'), '/').'/account/tickets';

        return rtrim((string) $base, '/').'/'.rawurlencode($code);
    }

    /** @param  list<string>  $ids */
    private function mark(array $ids, string $status, ?\DateTimeInterface $sentAt = null): void
    {
        // updated_at is left alone on purpose: email status is not a ticket lifecycle change.
        $values = ['email_status' => $status];
        if ($sentAt) {
            $values['email_sent_at'] = $sentAt;
        }
        DB::table('tickets')->whereIn('id', $ids)
            ->where(fn ($q) => $q->whereNull('email_status')->orWhere('email_status', '!=', Ticket::EMAIL_SENT))
            ->update($values);
    }

    /**
     * Log + audit a failure. Records the exception class and a scrubbed message: email addresses and anything
     * shaped like a ticket credential are removed, so SMTP errors that echo the recipient do not leak it here.
     *
     * @param  list<string>  $codes
     */
    private function logFailure(string $orderId, array $codes, string $trigger, Throwable $e, ?string $orderCode = null): void
    {
        try {
            $detail = preg_replace('/[^\s<>"\'(),;:]+@[^\s<>"\'(),;:]+/', '[address]', $e->getMessage()) ?? '';
            $detail = preg_replace('/[A-Za-z0-9_-]{43,}/', '[redacted]', $detail) ?? '';
            $context = [
                'order_code' => $orderCode, 'ticket_codes' => $codes, 'trigger' => $trigger,
                'error' => $e::class, 'detail' => mb_substr($detail, 0, 300),
            ];
            Log::warning('Ticket email could not be sent; tickets remain available on the account page.', $context);
            $this->audit->record('tickets.email_failed', 'failure', null, 'order', $orderId, [
                'ticket_codes' => $codes, 'trigger' => $trigger, 'error' => $e::class,
            ]);
        } catch (Throwable) {
            // Logging must not become the thing that breaks the order flow.
        }
    }
}
