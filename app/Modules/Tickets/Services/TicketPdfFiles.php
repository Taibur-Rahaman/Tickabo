<?php

namespace App\Modules\Tickets\Services;

use App\Modules\Orders\Models\Order;
use App\Modules\Tickets\EntryPass\EntryPass;
use App\Modules\Tickets\Models\Ticket;
use RuntimeException;
use ZipArchive;

/**
 * Brief J: a ticket as its OWN file. One A4 PDF per ticket, drawn by the Brief I pipeline
 * (EntryPassBuilder -> TicketPageComposer -> TicketPagePdf) from the order's whole pass, so each file is
 * exactly that ticket's page of the order PDF: same frozen sale-time look, same QR, same "N of M".
 *
 * Used by every place that hands a buyer or an admin the ticket files: the post-purchase page, the admin
 * Custom Ticket page / order view, and the ticket email's attachments. Only usable tickets (a paid order's
 * `issued` tickets) have a file: a scanned, refunded or cancelled ticket cannot get anyone in, so it is not
 * printed (same rule as the order PDF).
 *
 * The bytes hold QR credentials: they are built on demand, returned to the caller and never stored, cached,
 * logged or queued.
 */
final class TicketPdfFiles
{
    public function __construct(
        private readonly EntryPassBuilder $passes,
        private readonly EntryPassPdfRenderer $renderer,
    ) {}

    /** Download name of one ticket's PDF. Public ticket code only. */
    public static function filename(string $ticketCode): string
    {
        return 'tickabo-ticket-'.preg_replace('/[^A-Za-z0-9-]/', '', $ticketCode).'.pdf';
    }

    /** Download name of an order's ZIP of ticket PDFs. Public order code only. */
    public static function zipFilename(string $orderCode): string
    {
        return 'tickabo-tickets-'.preg_replace('/[^A-Za-z0-9-]/', '', $orderCode).'.zip';
    }

    /** True when this server can build ZIP files (the zip extension is present). */
    public static function canZip(): bool
    {
        return class_exists(ZipArchive::class);
    }

    /** The order's usable tickets, page order. Empty for an unpaid order. @return list<Ticket> */
    public function usableTickets(Order $order): array
    {
        return $order->status === Order::STATUS_PAID ? $this->passes->usableTickets($order) : [];
    }

    /**
     * One ticket's PDF, or null when the ticket has no file (its order is not paid or it is no longer usable).
     *
     * @throws RuntimeException if a usable ticket has no active credential
     */
    public function forTicket(Ticket $ticket): ?string
    {
        $order = Order::query()->find($ticket->order_id);
        if ($order === null || $ticket->status !== Ticket::STATUS_ISSUED) {
            return null;
        }
        $usable = $this->usableTickets($order);
        foreach ($usable as $i => $candidate) {
            if ($candidate->id === $ticket->id) {
                return $this->renderer->renderTicket($this->passes->build($order, $usable), $i);
            }
        }

        return null;
    }

    /**
     * Every usable ticket of the order as its own PDF, keyed by public ticket code, page order. With $only, just
     * those codes (still numbered against the whole order). Built from ONE pass, so N tickets cost one build.
     *
     * @param  list<string>|null  $only  public ticket codes to include, or null for all
     * @return array<string, string> ticket code => PDF bytes
     */
    public function forOrder(Order $order, ?array $only = null): array
    {
        $usable = $this->usableTickets($order);
        if ($usable === []) {
            return [];
        }
        $pass = $this->passes->build($order, $usable);

        return $this->renderPass($pass, $only);
    }

    /**
     * @param  list<string>|null  $only
     * @return array<string, string>
     */
    public function renderPass(EntryPass $pass, ?array $only = null): array
    {
        $files = [];
        foreach ($pass->tickets as $i => $t) {
            if ($only !== null && ! in_array($t->code, $only, true)) {
                continue;
            }
            $files[$t->code] = $this->renderer->renderTicket($pass, $i);
        }

        return $files;
    }

    /**
     * A ZIP holding one PDF per ticket (named by ticket code). Null when there is nothing to put in it or the
     * zip extension is missing. Built in a temporary file that is removed before returning.
     *
     * @param  array<string, string>  $files  ticket code => PDF bytes
     */
    public function zip(array $files): ?string
    {
        if ($files === [] || ! self::canZip()) {
            return null;
        }
        $path = tempnam(sys_get_temp_dir(), 'tkz');
        if ($path === false) {
            return null;
        }
        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                return null;
            }
            foreach ($files as $code => $bytes) {
                $zip->addFromString(self::filename((string) $code), $bytes);
            }
            $zip->close();
            $out = file_get_contents($path);

            return $out === false ? null : $out;
        } finally {
            @unlink($path);
        }
    }
}
