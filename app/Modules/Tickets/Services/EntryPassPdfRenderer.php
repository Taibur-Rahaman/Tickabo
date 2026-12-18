<?php

namespace App\Modules\Tickets\Services;

use App\Modules\Tickets\EntryPass\EntryPass;
use App\Modules\Tickets\Render\TicketPage;
use App\Modules\Tickets\Render\TicketPageComposer;
use App\Modules\Tickets\Render\TicketPagePdf;
use App\Support\Pdf\PdfDocument;

/**
 * Task 19 (OD-004 / A2): an EntryPass as a PDF, one page per ticket, at the paper size the ticket was sold
 * with (A4 unless the frozen theme says Legal / A3).
 *
 * Brief I: this class no longer lays anything out. It used to hold a second, hand-drawn version of the
 * ticket (square corners, Helvetica, its own field set), which is why the download never matched the
 * Studio preview. Every page is now composed by TicketPageComposer — the ONE template, the same one the
 * preview and the on-screen ticket use — and TicketPagePdf only repeats that drawing into the document:
 * what the admin sees in the Studio is the page the customer downloads.
 *
 * Deterministic: the same pass gives the same bytes, so the email attachment and the download are identical.
 * Not final so tests can substitute a renderer that fails.
 */
class EntryPassPdfRenderer
{
    /** The non-transferable notice printed on every ticket (one text, in TicketPageComposer). */
    public const NOTICE = TicketPageComposer::NOTICE;

    public function render(EntryPass $pass): string
    {
        [$pageW, $pageH] = PdfDocument::sizeFor($pass->pageSize);
        $pdf = new PdfDocument(width: $pageW, height: $pageH, title: 'Tickets '.$pass->orderCode);
        foreach ($this->pages($pass) as $page) {
            $pdf->addPage();
            TicketPagePdf::paint($page, $pdf);
        }

        return $pdf->output();
    }

    /**
     * Brief J: ONE ticket of the pass as its own PDF (A4, one page). The page is composed from the whole pass,
     * so it is byte-for-byte the same drawing as that ticket's page in the order PDF: same design, same QR,
     * same "N of M". Only the document around it differs.
     */
    public function renderTicket(EntryPass $pass, int $index): string
    {
        if (! array_key_exists($index, $pass->tickets)) {
            throw new \OutOfRangeException('No ticket at index '.$index.' in this pass.');
        }
        [$pageW, $pageH] = PdfDocument::sizeFor($pass->pageSize);
        $pdf = new PdfDocument(width: $pageW, height: $pageH, title: 'Ticket '.$pass->tickets[$index]->code);
        $pdf->addPage();
        TicketPagePdf::paint((new TicketPageComposer)->compose($pass, $index), $pdf);

        return $pdf->output();
    }

    /**
     * The pass as composed pages, one per ticket, in order: exactly what render() paints. The on-screen
     * ticket and the Studio preview paint these same pages as SVG (TicketRenderer).
     *
     * @return list<TicketPage>
     */
    public function pages(EntryPass $pass): array
    {
        $composer = new TicketPageComposer;
        $pages = [];
        foreach (array_keys($pass->tickets) as $i) {
            $pages[] = $composer->compose($pass, $i);
        }

        return $pages;
    }
}
