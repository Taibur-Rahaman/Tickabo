<?php

namespace App\Modules\Tickets\Services;

use App\Modules\Tickets\EntryPass\EntryPass;
use App\Modules\Tickets\EntryPass\EntryPassTicket;
use App\Support\Pdf\PdfDocument;

/**
 * Task 19 (OD-004 / A2): draws an EntryPass as a PDF, one A4 page per ticket, pages numbered "N of M".
 *
 * Presentation only: it receives finished display data and decides nothing about which tickets, QRs or
 * people appear. Every visual choice sits in STYLE so a theme (Task 15) can replace it without touching
 * the data side. Unthemed for now: black on white.
 *
 * Deterministic: the same pass gives the same bytes, so the email attachment and the download are identical.
 * Not final so tests can substitute a renderer that fails.
 */
class EntryPassPdfRenderer
{
    public const GENERIC_TERMS = 'Entry is subject to the organizer\'s terms and the venue\'s rules. Each QR code admits one person, once: the first scan wins, so keep this pass private. Tickets are not transferable unless the organizer says so.';

    /** Task 15 hook: themes replace these values. */
    protected const STYLE = [
        'margin' => 50.0,
        'brand' => 'TICKABO',
        'title_size' => 20.0,
        'body_size' => 12.0,
        'label_size' => 10.0,
        'small_size' => 9.0,
        'label_grey' => 0.4,
        'rule_grey' => 0.75,
        'qr_size' => 230.0,
    ];

    public function render(EntryPass $pass): string
    {
        $pdf = new PdfDocument(title: 'Tickets '.$pass->orderCode);
        $total = count($pass->tickets);
        foreach ($pass->tickets as $i => $ticket) {
            $pdf->addPage();
            $this->page($pdf, $pass, $ticket, $i + 1, $total);
        }

        return $pdf->output();
    }

    protected function page(PdfDocument $pdf, EntryPass $pass, EntryPassTicket $ticket, int $n, int $total): void
    {
        $s = static::STYLE;
        $left = $s['margin'];
        $right = PdfDocument::A4_WIDTH - $s['margin'];
        $width = $right - $left;
        $centre = PdfDocument::A4_WIDTH / 2;
        $counter = $n.' of '.$total;

        // Header: brand left, ticket counter right.
        $pdf->text($left, 62, $s['brand'], 11, true);
        $label = 'Entry pass · Ticket '.$counter;
        $pdf->text($right - $pdf->textWidth($label, 11, true), 62, $label, 11, true);
        $pdf->line($left, 72, $right, 72, 0.75, $s['rule_grey']);

        // Event.
        $y = 104;
        $title = $pdf->wrap($pass->eventTitle, $width, $s['title_size'], true);
        if (count($title) > 2) {
            // head(): the same four-character cut as before, but never through the middle of a Bengali syllable.
            $title = [$title[0], rtrim(PdfDocument::head($title[1], max(1, mb_strlen($title[1]) - 4))).' ...'];
        }
        foreach ($title as $line) {
            $pdf->text($left, $y, $line, $s['title_size'], true);
            $y += 24;
        }
        foreach (array_filter([$pass->venue, $pass->startsAt], fn ($v) => $v !== '') as $line) {
            $pdf->text($left, $y, $line, $s['body_size']);
            $y += 17;
        }

        // Ticket details. Optional rows appear only when there is real data for them.
        $y += 10;
        $rows = [['Ticket type', $ticket->ticketType], ['Ticket code', $ticket->code]];
        if ($ticket->gate !== null) {
            $rows[] = ['Gate', $ticket->gate];
        }
        $rows[] = ['Order', $pass->orderCode];
        $rows[] = ['Holder', $pass->holderName];
        if ($pass->holderPhone !== null) {
            $rows[] = ['Phone', $pass->holderPhone];
        }
        $pdf->line($left, $y - 4, $right, $y - 4, 0.75, $s['rule_grey']);
        foreach ($rows as [$name, $value]) {
            $y += 18;
            $pdf->text($left, $y, $name, $s['label_size'], false, $s['label_grey']);
            $pdf->text($left + 100, $y, $value, $s['body_size'], $name === 'Ticket code');
        }
        $y += 12;
        $pdf->line($left, $y, $right, $y, 0.75, $s['rule_grey']);

        // QR, centred, with its code underneath.
        $y += 18;
        $qr = $s['qr_size'];
        $pdf->png($ticket->qrPng, $centre - $qr / 2, $y, $qr, $qr);
        $y += $qr + 22;
        $pdf->text($centre - $pdf->textWidth($ticket->code, 14, true) / 2, $y, $ticket->code, 14, true);
        $y += 18;
        foreach ($pdf->wrap('Show this QR code at the gate. It admits one person, once. Don\'t share it: whoever scans first gets in.', $width, $s['label_size']) as $line) {
            $pdf->text($centre - $pdf->textWidth($line, $s['label_size']) / 2, $y, $line, $s['label_size']);
            $y += 13;
        }

        // Terms: the event's own text, else a generic line. Cut to the space left above the footer.
        $y += 14;
        $pdf->text($left, $y, 'Terms', $s['label_size'], true);
        $lines = $pdf->wrap($pass->terms ?? self::GENERIC_TERMS, $width, $s['small_size']);
        $room = max(1, (int) floor((790 - $y) / 11.5));
        if (count($lines) > $room) {
            $lines = array_slice($lines, 0, $room);
            $lines[$room - 1] = rtrim($lines[$room - 1], ' .').' ...';
        }
        foreach ($lines as $line) {
            $y += 11.5;
            $pdf->text($left, $y, $line, $s['small_size'], false, 0.2);
        }

        // Footer.
        $pdf->line($left, 800, $right, 800, 0.75, $s['rule_grey']);
        $footer = 'Order '.$pass->orderCode.' · Page '.$counter;
        $pdf->text($centre - $pdf->textWidth($footer, $s['small_size']) / 2, 815, $footer, $s['small_size'], false, $s['label_grey']);
    }
}
