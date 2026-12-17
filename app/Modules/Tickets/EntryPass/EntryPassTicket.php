<?php

namespace App\Modules\Tickets\EntryPass;

/** Task 19: one page of an entry pass. */
final class EntryPassTicket
{
    public function __construct(
        public readonly string $code,       // public ticket code (TK-...)
        public readonly string $ticketType,
        public readonly ?string $gate,      // only when the ticket has an assigned gate
        // QrPng::render(CredentialService::reveal()), identical to the email and account page QR. Brief I: null
        // only for a ticket that can no longer be used (consumed, refunded, ...), shown on screen without a QR.
        public readonly ?string $qrPng,
        // Phase 6: this page's own frozen look when it differs from the pass's (a mixed-category order:
        // the VIP page in the VIP design). Null = the pass's look. Same shape as EntryPass's fields.
        public readonly ?array $look = null, // ['theme' => array, 'banner' => ?string, 'background' => ?string, 'glass' => int]
        // Brief H, H-B1: the ticket's own price as printed in the detail grid's PRICE cell (the
        // HTML preview's price, same formatting) — 'Free' / 'Complimentary' / '৳1,500'. '' = unknown.
        public readonly string $price = '',
        // Brief I: a line about this ticket's state ("Used at ...", "Refunded. ...", the event was cancelled),
        // shown as a label above the ticket. Null for a usable ticket of a live event.
        public readonly ?string $notice = null,
        // Brief I: "N of M" when the pass holds fewer pages than the numbering covers (the on-screen ticket is
        // one page of its order's pass). Null = this ticket's position in the pass.
        public readonly ?int $number = null,
        public readonly ?int $of = null,
    ) {}
}
