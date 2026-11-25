<?php

namespace App\Modules\Tickets\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Task 10: one email per order with every ticket's details and its QR, embedded inline (cid:) as a PNG.
 * Built only by TicketEmailDelivery.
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
            ],
        );
    }

    /** Ticket codes in this email, in order (tests and audit use this; never the credential). */
    public function ticketCodes(): array
    {
        return array_column($this->tickets, 'code');
    }
}
