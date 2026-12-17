<?php

namespace App\Modules\Tickets\EntryPass;

/**
 * Task 19: everything printed on an order's entry pass, already resolved to display strings. Built only by
 * EntryPassBuilder; rendered by EntryPassPdfRenderer. Data only, no layout: a theme (Task 15) changes how
 * this is drawn, never what it contains.
 *
 * Brief I: this is the ONE view-model of a ticket. The Studio preview and the on-screen ticket are built as
 * an EntryPass too (EntryPassBuilder::forPreview / forTicket) and drawn by the same TicketPageComposer, so
 * all three show the same fields from the same data.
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
        public readonly string $shortDate = '',    // the date as printed in the grid and the footer, e.g. "Sat 5 Dec 2026, 7:00 PM (Asia/Dhaka)"; '' falls back to startsAt
        public readonly string $city = '',         // derived from the venue; '' falls back to the venue
        // Phase 6 (FINAL A4 SPEC, layer 1 + 2): the full-page background flattened to an opaque RGB PNG at
        // the page aspect (cover/contain + position already applied), or null = the solid-colour page. The
        // glass veil is applied by the renderer at this opacity (0-100). In memory only, like the QRs.
        public readonly ?string $backgroundPng = null,
        public readonly int $glassOpacity = 12,
        // Brief H, H-B1: the shared ticket view-model — the header lines overlaid on the artwork
        // (the event's stored lines, frozen in the first ticket's sale-time snapshot) and the
        // header date pill ("5 DEC • 2026", same rule as the HTML preview). Null/empty = the
        // line does not render; never a sample value on a real ticket.
        public readonly ?string $season = null,
        public readonly ?string $tagline = null,
        public readonly ?string $artists = null,
        public readonly string $datePill = '',
        // Brief H, H-B1 (gap G3): the paper size the ticket was sold at (A4 | Legal | A3, from
        // the frozen theme) — the issued PDF is printed at this size, not always A4.
        public readonly string $pageSize = 'A4',
        // Brief I: the event's public code (EV-...), printed in the small footer line; '' = not printed.
        public readonly string $eventCode = '',
        // Brief I: true only for the Studio preview — the page is labelled as a preview (its holder name,
        // ticket ID and order ID are samples and its QR is not a credential). Never true for a real ticket.
        public readonly bool $preview = false,
    ) {}

    /**
     * The same pass drawn in another look: one page of a mixed-category order renders in its own
     * category's frozen design (a VIP page in the VIP design), everything else unchanged.
     */
    public function withLook(?array $theme, ?string $bannerPng, ?string $backgroundPng, int $glassOpacity): self
    {
        return new self($this->orderCode, $this->holderName, $this->holderPhone, $this->eventTitle, $this->venue,
            $this->startsAt, $this->terms, $this->tickets, $theme, $bannerPng, $this->shortDate, $this->city,
            $backgroundPng, $glassOpacity, $this->season, $this->tagline, $this->artists, $this->datePill, $this->pageSize,
            $this->eventCode, $this->preview);
    }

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
