<?php

namespace App\Modules\Tickets\Services;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\EntryPass\EntryPass;
use App\Modules\Tickets\Mail\TicketsIssuedMail;
use App\Modules\Tickets\Models\Ticket;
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
 * - The QR is rendered from CredentialService::reveal(), the exact value the account page returns. The raw
 *   credential exists only in memory and inside the PDFs (or the inline PNGs of the fallback); it is never put
 *   in a URL, a log line or audit metadata. Brief J: the email has no link at all.
 * - Per-order cache lock: two deliveries of the same order cannot run at once.
 * - Brief J: the tickets are attachments, one PDF per ticket (the same file the post-purchase page and the
 *   admin console download), or one ZIP of them above email_pdf_attachment_cap. A PDF failure never blocks the
 *   email: it is logged and audited (`tickets.pdf_failed`, ticket codes only) and the email goes out with each
 *   ticket's QR inline instead, so it still holds a usable ticket.
 * - Task 28 (OD-035): a guest order (orders.user_id NULL) has no owner account. Its one email goes to the
 *   order's own buyer_email, with the same tickets and PDFs, under the same dedupe, lock, failure and resend
 *   rules. No users row is read or created. Whether the address the buyer typed can receive mail is
 *   not something this class can know: `sent` means the mail server accepted it, exactly as for accounts.
 */
final class TicketEmailDelivery
{
    public const SENT = 'sent';
    public const FAILED = 'failed';
    public const NOTHING_TO_SEND = 'nothing_to_send';
    public const BUSY = 'busy';
    public const RATE_LIMITED = 'rate_limited';

    public function __construct(
        private readonly CredentialService $credentials,
        private readonly AuditLogger $audit,
        private readonly ?EntryPassBuilder $passes = null,       // Task 19; optional so existing constructions keep working
        private readonly ?EntryPassPdfRenderer $renderer = null, // Task 19; resolved lazily when not injected
        private readonly ?TicketPdfFiles $files = null,           // Brief J; built from the two above when not injected
    ) {}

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
            [$toEmail, $toName] = $this->recipient($order);
            $pass = $this->passes()->build($order, $tickets->all());
            // Brief J: one PDF per ticket (or one ZIP above the cap). Never throws; [[], null] = no files, and
            // the email then carries each ticket's QR inline instead, so it still holds a usable ticket.
            [$pdfs, $zip] = $this->ticketFiles($order, $pass, $trigger);
            $mail = $this->build($pass, $pdfs, $zip, $order->user_id === null);
            Mail::to($toEmail, $toName)->send($mail);
        } catch (Throwable $e) {
            $this->mark($ids, Ticket::EMAIL_FAILED);
            $this->logFailure($order->id, $codes, $trigger, $e, $order->public_code);

            return self::FAILED;
        }

        $this->mark($ids, Ticket::EMAIL_SENT, now());
        $this->audit->record('tickets.emailed', 'success', null, 'order', $order->id, [
            'ticket_codes' => $codes, 'trigger' => $trigger, 'pdf_attached' => $pdfs !== [] || $zip !== null,
            'pdf_files' => $zip !== null ? 'zip' : count($pdfs),
        ]);

        return self::SENT;
    }

    /**
     * Who the order's email goes to: the owner account, or for a guest order (Task 28) the buyer_email given at
     * checkout. Throws when there is no address, which the caller records as a failed delivery.
     *
     * @return array{0: string, 1: ?string} [email, name]
     */
    private function recipient(Order $order): array
    {
        // Brief F point 24: an admin-generated complimentary ticket is owned
        // by the generating admin, but the ticket belongs to the guest named
        // on the order — email it to them, not to the admin.
        if ($order->admin_complimentary && is_string($order->issued_for_email) && $order->issued_for_email !== '') {
            return [$order->issued_for_email, $order->issued_for_name];
        }
        if ($order->user_id === null) {
            if (! is_string($order->buyer_email) || $order->buyer_email === '') {
                throw new \RuntimeException('Guest order has no buyer email address.');
            }

            return [$order->buyer_email, $order->buyer_name];
        }
        $owner = User::query()->findOrFail($order->user_id);
        if (! is_string($owner->email) || $owner->email === '') {
            throw new \RuntimeException('Order owner has no email address.');
        }

        return [$owner->email, $owner->name];
    }

    /** @param  array<string, string>  $pdfs */
    private function build(EntryPass $pass, array $pdfs, ?string $zip, bool $guest = false): TicketsIssuedMail
    {
        // Ticket data comes from EntryPassBuilder (same QR: CredentialService::reveal(), the value
        // GET /api/tickets/{code} returns), so the email and the PDFs cannot disagree.
        $entries = [];
        foreach ($pass->tickets as $t) {
            $entries[] = [
                'code' => $t->code,
                'ticket_type' => $t->ticketType,
                'qr_png' => $t->qrPng,
            ];
        }

        return new TicketsIssuedMail(
            orderCode: $pass->orderCode,
            eventTitle: $pass->eventTitle,
            venue: $pass->venue,
            startsAt: $pass->startsAt,
            tickets: $entries,
            ticketPdfs: $zip === null ? $pdfs : [],
            ticketZip: $zip,
            guest: $guest,
        );
    }

    /**
     * Brief J: the emailed tickets as files. Each is its own PDF, drawn from the order's whole pass (so it is
     * that ticket's page of the order PDF: same design, same "N of M") — the same file the post-purchase page
     * and the admin console download. Above email_pdf_attachment_cap tickets, one ZIP of them instead. Never
     * throws: on any failure it logs, audits (`tickets.pdf_failed`, ticket codes only) and returns no files.
     *
     * @return array{0: array<string, string>, 1: ?string} [ticket code => PDF bytes, ZIP bytes or null]
     */
    private function ticketFiles(Order $order, EntryPass $emailPass, string $trigger): array
    {
        try {
            $usable = $this->passes()->usableTickets($order);
            $codes = array_map(fn (Ticket $t) => (string) $t->public_code, $usable);
            $pass = $codes === $emailPass->codes() ? $emailPass : $this->passes()->build($order, $usable);
            $pdfs = $this->files()->renderPass($pass, $emailPass->codes());
            $cap = max(1, (int) config('tickabo.tickets.email_pdf_attachment_cap', 10));
            if (count($pdfs) > $cap) {
                $zip = $this->files()->zip($pdfs);
                if ($zip !== null) {
                    return [[], $zip];
                }
            }

            return [$pdfs, null];
        } catch (Throwable $e) {
            try {
                Log::warning('Ticket PDFs could not be generated; the email is sent with the QR codes inline instead.', [
                    'order_code' => $order->public_code, 'ticket_codes' => $emailPass->codes(), 'trigger' => $trigger,
                    'error' => $e::class, 'detail' => $this->scrub($e),
                ]);
                $this->audit->record('tickets.pdf_failed', 'failure', null, 'order', $order->id, [
                    'ticket_codes' => $emailPass->codes(), 'trigger' => $trigger, 'error' => $e::class,
                ]);
            } catch (Throwable) {
                // Logging must not become the thing that blocks the email.
            }

            return [[], null];
        }
    }

    private function files(): TicketPdfFiles
    {
        return $this->files ?? new TicketPdfFiles($this->passes(), $this->renderer());
    }

    private function passes(): EntryPassBuilder
    {
        return $this->passes ?? app(EntryPassBuilder::class);
    }

    private function renderer(): EntryPassPdfRenderer
    {
        return $this->renderer ?? app(EntryPassPdfRenderer::class);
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
            $context = [
                'order_code' => $orderCode, 'ticket_codes' => $codes, 'trigger' => $trigger,
                'error' => $e::class, 'detail' => $this->scrub($e),
            ];
            Log::warning('Ticket email could not be sent; tickets remain available on the account page.', $context);
            $this->audit->record('tickets.email_failed', 'failure', null, 'order', $orderId, [
                'ticket_codes' => $codes, 'trigger' => $trigger, 'error' => $e::class,
            ]);
        } catch (Throwable) {
            // Logging must not become the thing that breaks the order flow.
        }
    }

    /** Exception message with email addresses and anything shaped like a ticket credential removed. */
    private function scrub(Throwable $e): string
    {
        $detail = preg_replace('/[^\s<>"\'(),;:]+@[^\s<>"\'(),;:]+/', '[address]', $e->getMessage()) ?? '';
        $detail = preg_replace('/[A-Za-z0-9_-]{43,}/', '[redacted]', $detail) ?? '';

        return mb_substr($detail, 0, 300);
    }
}
