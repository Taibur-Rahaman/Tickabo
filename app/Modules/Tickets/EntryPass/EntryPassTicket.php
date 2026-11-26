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
    ) {}
}
