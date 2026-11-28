<?php

namespace App\Modules\Tickets\EntryPass;

/**
 * Task 19: everything printed on an order's entry pass, already resolved to display strings. Built only by
 * EntryPassBuilder; rendered by EntryPassPdfRenderer. Data only, no layout: a theme (Task 15) changes how
 * this is drawn, never what it contains.
 *
 * Holds QR images, which encode raw credentials: keep it in memory, never serialize, cache, log or queue it.
 */
final class EntryPass
{
    /**
     * @param  list<EntryPassTicket>  $tickets  one page each, in order
     */
    public function __construct(
        public readonly string $orderCode,
        public readonly string $holderName,
        public readonly ?string $holderPhone, // only when the account stores one; never invented
        public readonly string $eventTitle,
        public readonly string $venue,
        public readonly string $startsAt, // in the event's timezone, e.g. "Saturday, 5 December 2026, 7:00 PM (Asia/Dhaka)"
        public readonly ?string $terms,   // the event's own terms text, or null (the renderer prints a generic line)
        public readonly array $tickets,
        public readonly ?array $theme = null,      // TicketThemes::forEvent() result; null = the default look
        public readonly ?string $bannerPng = null, // flattened RGB PNG bytes for the header, or null (theme band)
        public readonly string $shortDate = '',    // e.g. "5 Dec 2026, 7:00 PM (Asia/Dhaka)"; '' falls back to startsAt
        public readonly string $city = '',         // derived from the venue; '' falls back to the venue
    ) {}

    /** @return list<string> public ticket codes, page order */
    public function codes(): array
    {
        return array_map(fn (EntryPassTicket $t) => $t->code, $this->tickets);
    }

    /** Download / attachment file name. Public order code only. */
    public static function filename(string $orderCode): string
    {
        return 'tickabo-tickets-'.preg_replace('/[^A-Za-z0-9-]/', '', $orderCode).'.pdf';
    }
}
