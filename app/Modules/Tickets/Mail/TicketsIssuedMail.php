<?php

namespace App\Modules\Tickets\Mail;

use App\Modules\Tickets\Services\TicketPdfFiles;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Task 10: one email per order. Built only by TicketEmailDelivery.
 *
 * Brief J: the tickets ARE the attachments. Each ticket goes as its own PDF file (A4, the Brief I design, the
 * same file the post-purchase page downloads), up to the attachment cap; a bigger order gets one ZIP holding
 * every ticket's PDF. The body is a short confirmation with the event and a ticket summary (code + category).
 * There is no "verify to download" link: nothing has to be opened or looked up to get the ticket.
 *
 * Mail can never lose a ticket: when the PDFs could not be made, the email falls back to the earlier body with
 * each ticket's QR embedded inline (cid:), so the email still carries a usable ticket.
 *
 * Deliberately NOT ShouldQueue: the PDFs and QR PNGs encode raw credentials and must not be serialized into a
 * jobs table. When queues arrive (Phase 3), queue a job that carries ticket ids and builds this mail in the worker.
 */
final class TicketsIssuedMail extends Mailable
{
    /**
     * @param  list<array{code: string, ticket_type: string, qr_png: string}>  $tickets
     * @param  array<string, string>  $ticketPdfs  ticket code => PDF bytes (one attachment each); empty when none
     * @param  ?string  $ticketZip  ZIP bytes holding every ticket's PDF, used instead of $ticketPdfs above the cap
     */
    public function __construct(
        public readonly string $orderCode,
        public readonly string $eventTitle,
        public readonly string $venue,
        public readonly string $startsAt,
        public readonly array $tickets,
        public readonly array $ticketPdfs = [],
        public readonly ?string $ticketZip = null,
        public readonly bool $guest = false,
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
                'hasPdf' => $this->hasTicketPdfs(),
                'zipped' => $this->ticketZip !== null,
                'guest' => $this->guest,
            ],
        );
    }

    public function attachments(): array
    {
        if ($this->ticketZip !== null) {
            $zip = $this->ticketZip;

            return [Attachment::fromData(fn () => $zip, TicketPdfFiles::zipFilename($this->orderCode))->withMime('application/zip')];
        }
        $out = [];
        foreach ($this->ticketPdfs as $code => $bytes) {
            $out[] = Attachment::fromData(fn () => $bytes, TicketPdfFiles::filename((string) $code))->withMime('application/pdf');
        }

        return $out;
    }

    /** True when the tickets travel as files (PDFs, or a ZIP of them). */
    public function hasTicketPdfs(): bool
    {
        return $this->ticketPdfs !== [] || $this->ticketZip !== null;
    }

    /** Kept for callers from Task 19: the email carries the tickets as PDF files. */
    public function hasEntryPassPdf(): bool
    {
        return $this->hasTicketPdfs();
    }

    /** Ticket codes in this email, in order (tests and audit use this; never the credential). */
    public function ticketCodes(): array
    {
        return array_column($this->tickets, 'code');
    }

    /** Attachment file names, in order. */
    public function attachmentNames(): array
    {
        if ($this->ticketZip !== null) {
            return [TicketPdfFiles::zipFilename($this->orderCode)];
        }

        return array_map(fn ($code) => TicketPdfFiles::filename((string) $code), array_keys($this->ticketPdfs));
    }
}
