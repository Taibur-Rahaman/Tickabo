<?php

namespace App\Modules\Tickets\EntryPass;

/** Task 19: one page of an entry pass. */
final class EntryPassTicket
{
    public function __construct(
        public readonly string $code,       // public ticket code (TK-...)
        public readonly string $ticketType,
        public readonly ?string $gate,      // only when the ticket has an assigned gate
        public readonly string $qrPng,      // QrPng::render(CredentialService::reveal()), identical to the email and account page QR
        // Phase 6: this page's own frozen look when it differs from the pass's (a mixed-category order:
        // the VIP page in the VIP design). Null = the pass's look. Same shape as EntryPass's fields.
        public readonly ?array $look = null, // ['theme' => array, 'banner' => ?string, 'background' => ?string, 'glass' => int]
        // Brief H, H-B1: the ticket's own price as printed in the detail grid's PRICE cell (the
        // HTML preview's price, same formatting) — 'Free' / 'Complimentary' / '৳1,500'. '' = unknown.
        public readonly string $price = '',
    ) {}
}
