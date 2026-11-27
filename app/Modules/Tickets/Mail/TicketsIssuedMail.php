<?php

namespace App\Modules\Tickets\Mail;

use App\Modules\Tickets\EntryPass\EntryPass;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Task 10: one email per order with every ticket's details and its QR, embedded inline (cid:) as a PNG.
 * Built only by TicketEmailDelivery.
 *
 * Task 19: also carries the order's PDF entry pass as an attachment when it could be generated. Without it the
 * email is otherwise identical (a PDF failure never blocks the email).
 *
 * Deliberately NOT ShouldQueue: the QR PNGs encode raw credentials and must not be serialized into a jobs
 * table. When queues arrive (Phase 3), queue a job that carries ticket ids and builds this mail in the worker.
 */
final class TicketsIssuedMail extends Mailable
{
    /**
     * @param  list<array{code: string, ticket_type: string, qr_png: string, url: string}>  $tickets
     */
    public function __construct(
        public readonly string $orderCode,
        public readonly string $eventTitle,
        public readonly string $venue,
        public readonly string $startsAt,
        public readonly array $tickets,
        public readonly ?string $entryPassPdf = null, // Task 19: PDF bytes, or null to send without the attachment
        public readonly bool $guest = false,          // Task 28: guest order; links go to the lookup page, not an account
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your tickets: '.$this->eventTitle);
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.tickets-issued',
            text: 'mail.tickets-issued-text',
            with: [
                'orderCode' => $this->orderCode,
                'eventTitle' => $this->eventTitle,
                'venue' => $this->venue,
                'startsAt' => $this->startsAt,
                'tickets' => $this->tickets,
                'hasPdf' => $this->entryPassPdf !== null,
                'guest' => $this->guest,
            ],
        );
    }

    public function attachments(): array
    {
        if ($this->entryPassPdf === null) {
            return [];
        }

        return [Attachment::fromData(fn () => $this->entryPassPdf, EntryPass::filename($this->orderCode))->withMime('application/pdf')];
    }

    public function hasEntryPassPdf(): bool
    {
        return $this->entryPassPdf !== null;
    }

    /** Ticket codes in this email, in order (tests and audit use this; never the credential). */
    public function ticketCodes(): array
    {
        return array_column($this->tickets, 'code');
    }
}
