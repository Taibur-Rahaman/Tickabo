<?php

namespace App\Modules\Tickets\Services;

use App\Modules\Tickets\EntryPass\EntryPass;
use App\Modules\Tickets\EntryPass\EntryPassTicket;
use App\Support\Pdf\PdfDocument;

/**
 * Task 19 (OD-004 / A2): draws an EntryPass as a PDF, one A4 page per ticket, pages numbered "N of M".
 *
 * Presentation only: it receives finished display data and decides nothing about which tickets, QRs or
 * people appear. The layout is the event's SELECTED design (OD-039): the five Studio designs are five
 * distinct full layouts, and the renderer draws the one the theme names, with the real ticket info placed
 * in the same slots the design has — header artwork (or the theme's primary band), the "<TIER> - ENTRY
 * PASS - N of M" title pill, the bordered 2x3 detail grid, the non-transferable notice, the terms box
 * with the QR beside it, the footer strip, and "Ticketing Partner: Tickabo". The theme (OD-042,
 * resolved by EntryPassBuilder via TicketThemes::forEvent($event, $class)) supplies the colours and the
 * shape: 'layout' stub/banner, 'grid' and 'terms' light/dark, 'page_bg'/'page_fg'. A stub header carries a
 * second QR, the ticket number, a barcode and an ADMIT ONE strip; a banner header is the banner across
 * the whole width.
 *
 * What the PDF primitives cannot do, the design does without: no rounded corners (the pill, grid and
 * boxes are square-cornered), no icons in the grid (the labels carry the meaning), no perforation
 * notches (the dashed line marks the stub edge), and the barcode is a decorative bar pattern drawn from
 * the ticket code — the QR is the only thing that admits anyone. The footer strip is drawn in the theme
 * primary (there is no footer-image field yet); the gate-open time has no source field, so the grid's
 * third cell shows the city. Per-tier gradients are NOT rendered: the five designs replace that rule.
 *
 * Deterministic: the same pass gives the same bytes, so the email attachment and the download are identical.
 * Not final so tests can substitute a renderer that fails.
 */
class EntryPassPdfRenderer
{
    public const GENERIC_TERMS = 'Entry is subject to the organizer\'s terms and the venue\'s rules. Each QR code admits one person, once: the first scan wins, so keep this pass private. Tickets are not transferable unless the organizer says so.';

    public const NOTICE = 'The entry pass is not transferable and not for sale. The organizers are not liable in any way for any unauthorized and unethical purchase/sale or transfer of the pass by a third party.';

    /**
     * The default design (purple-full) for a pass built without a theme, e.g. in tests. Keep in sync with
     * config/ticket_themes.php: the renderer stays usable without the Laravel config.
     */
    private const DEFAULT_THEME = [
        'key' => 'purple-full', 'name' => 'Purple Full-Page', 'layout' => 'banner',
        'primary' => '#4C1D95', 'accent' => '#A855F7', 'on_primary' => '#FFFFFF', 'on_accent' => '#000000',
        'grid' => 'dark', 'terms' => 'dark', 'page_bg' => '#FFFFFF', 'page_fg' => '#000000',
        'has_banner' => false,
    ];

    protected const STYLE = [
        'margin' => 28.35,
        'title_size' => 20.0,
        'title_line_size' => 13.0,
        'body_size' => 11.0,
        'label_size' => 7.5,
        'small_size' => 9.5,
        'caption_size' => 8.0,
        'grid_row' => 48.0,
        'qr_size' => 120.0,
        'stub_art_w' => 405.0,
        'stub_panel_w' => 190.0,
        'header_h' => 180.0,
        'full_art_h' => 264.0,
        'full_band_h' => 96.0,
        'footer_y' => 792.0,
        'footer_h' => 28.0,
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
        $t = $pass->theme ?? self::DEFAULT_THEME;
        $primary = $t['primary'];
        $accent = $t['accent'];
        $onPrimary = $t['on_primary'];
        $onAccent = $t['on_accent'] ?? '#000000';
        $pageBg = $t['page_bg'] ?? '#FFFFFF';
        $onPage = $t['page_fg'] ?? '#000000';
        $darkPage = $onPage === '#FFFFFF';
        $muted = $darkPage ? '#D1D5DB' : '#374151';
        $left = $s['margin'];
        $right = PdfDocument::A4_WIDTH - $s['margin'];
        $width = $right - $left;
        $centre = PdfDocument::A4_WIDTH / 2;

        // Page background.
        $pdf->fillRect(0, 0, PdfDocument::A4_WIDTH, PdfDocument::A4_HEIGHT, $pageBg);

        // Header. With a banner the title goes below the artwork; without one it sits in the band.
        $titleWidth = ($t['layout'] ?? 'banner') === 'stub' && $pass->bannerPng === null ? $s['stub_art_w'] - 32 : $width;
        $titleLines = $this->titleLines($pdf, $pass->eventTitle, $titleWidth);
        if (($t['layout'] ?? 'banner') === 'stub') {
            $headerBottom = $this->stubHeader($pdf, $pass, $ticket, $primary, $accent, $onPrimary, $onAccent);
            if ($pass->bannerPng === null) {
                $ty = count($titleLines) > 1 ? 92 : 104;
                foreach ($titleLines as $line) {
                    $pdf->text($s['stub_art_w'] / 2 - $pdf->textWidth($line, $s['title_size'], true) / 2, $ty, $line, $s['title_size'], true, 0, $onPrimary);
                    $ty += 24;
                }
            }
            $y = $headerBottom;
        } else {
            if ($pass->bannerPng !== null) {
                $pdf->png($pass->bannerPng, 0, 0, PdfDocument::A4_WIDTH, $s['full_art_h']);
                $headerBottom = $s['full_art_h'];
            } else {
                $pdf->fillRect(0, 0, PdfDocument::A4_WIDTH, $s['full_band_h'], $primary);
                $ty = count($titleLines) > 1 ? 50 : 62;
                foreach ($titleLines as $line) {
                    $pdf->text($centre - $pdf->textWidth($line, $s['title_size'], true) / 2, $ty, $line, $s['title_size'], true, 0, $onPrimary);
                    $ty += 24;
                }
                $headerBottom = $s['full_band_h'];
            }
            $y = $headerBottom;
        }
        if ($pass->bannerPng !== null) {
            // Below the artwork, in the theme primary on a light page, white on a dark one.
            $titleColour = $darkPage ? '#FFFFFF' : $primary;
            $ty = $y + 28;
            foreach ($titleLines as $line) {
                $pdf->text($centre - $pdf->textWidth($line, $s['title_size'], true) / 2, $ty, $line, $s['title_size'], true, 0, $titleColour);
                $ty += 24;
            }
            $y = $ty;
        }

        // Title pill: "<TIER> - ENTRY PASS - N of M" on the primary, with accent rules either side.
        $titleLine = $this->titleLine($pdf, $ticket, $n, $total);
        $pillW = min($width, $pdf->textWidth($titleLine, $s['title_line_size'], true) + 32);
        $pillX = $centre - $pillW / 2;
        $pillY = $y + 14;
        $pdf->fillRect($pillX, $pillY, $pillW, 26, $primary);
        $pdf->text($centre - $pdf->textWidth($titleLine, $s['title_line_size'], true) / 2, $pillY + 18, $titleLine, $s['title_line_size'], true, 0, $onPrimary);
        $ruleY = $pillY + 13;
        $pdf->line($left, $ruleY, $pillX - 12, $ruleY, 1.5, 0, $accent);
        $pdf->line($pillX + $pillW + 12, $ruleY, $right, $ruleY, 1.5, 0, $accent);

        // Detail grid: 2 columns x 3 rows. A cell with no data shows an em dash, never a blank.
        $gridTop = $pillY + 26 + 16;
        $rowH = $s['grid_row'];
        $mid = $left + $width / 2;
        $darkGrid = ($t['grid'] ?? 'dark') === 'dark';
        $gridFill = $darkGrid ? $primary : '#FFFFFF';
        $gridBorder = $darkGrid ? $accent : $primary;
        $gridLabel = $darkGrid ? $accent : $primary;
        $gridValue = $darkGrid ? '#FFFFFF' : '#111827';
        $gridMuted = $darkGrid ? '#D1D5DB' : '#6B7280';
        $pdf->fillRect($left, $gridTop, $width, 3 * $rowH, $gridFill);
        $pdf->rect($left, $gridTop, $width, 3 * $rowH, 0.75, 0, $gridBorder);
        $pdf->line($mid, $gridTop, $mid, $gridTop + 3 * $rowH, 0.5, 0, $gridBorder);
        $pdf->line($left, $gridTop + $rowH, $right, $gridTop + $rowH, 0.5, 0, $gridBorder);
        $pdf->line($left, $gridTop + 2 * $rowH, $right, $gridTop + 2 * $rowH, 0.5, 0, $gridBorder);
        $label = fn (float $x, float $y, string $text) => $pdf->text($x, $y, $text, $s['label_size'], true, 0, $gridLabel);
        $value = fn (float $x, float $y, string $text, bool $bold = false) => $pdf->text($x, $y, $text, $s['body_size'], $bold, 0, $gridValue);
        $colW = $width / 2 - 20;
        $lx = $left + 10;
        $rx = $mid + 10;

        $label($lx, $gridTop + 15, 'TICKET ID');
        $value($lx, $gridTop + 31, $ticket->code, true);
        $label($rx, $gridTop + 15, 'GATE');
        $value($rx, $gridTop + 31, $ticket->gate ?? '—');

        $label($lx, $gridTop + $rowH + 15, 'ORDER ID');
        $value($lx, $gridTop + $rowH + 31, $pass->orderCode);
        $label($rx, $gridTop + $rowH + 15, 'DATE & VENUE');
        $date = $pass->shortDate !== '' ? $pass->shortDate : $pass->startsAt;
        $value($rx, $gridTop + $rowH + 31, $date);
        $venueLines = $pdf->wrap($pass->venue, $colW, 10);
        $venueLine = $venueLines[0] ?? '';
        if (count($venueLines) > 1) {
            $venueLine = rtrim(PdfDocument::head($venueLine, max(1, mb_strlen($venueLine) - 1))).' …';
        }
        if ($venueLine !== '') {
            $pdf->text($rx, $gridTop + $rowH + 44, $venueLine, 10, false, 0, $gridMuted);
        }

        $label($lx, $gridTop + 2 * $rowH + 15, 'TICKET HOLDER');
        $value($lx, $gridTop + 2 * $rowH + 31, $pass->holderName);
        if ($pass->holderPhone !== null) {
            $pdf->text($lx, $gridTop + 2 * $rowH + 44, $pass->holderPhone, $s['small_size'], false, 0, $gridMuted);
        }
        $label($rx, $gridTop + 2 * $rowH + 15, 'CITY');
        $city = $pass->city !== '' ? $pass->city : ($pass->venue !== '' ? self::cityFromVenue($pass->venue) : '—');
        $value($rx, $gridTop + 2 * $rowH + 31, $city);

        // Non-transferable notice, full width.
        $y = $gridTop + 3 * $rowH + 18;
        foreach ($pdf->wrap(self::NOTICE, $width, $s['small_size']) as $line) {
            $pdf->text($left, $y, $line, $s['small_size'], false, 0, $muted);
            $y += 12.5;
        }

        // Terms box with the QR beside it. The QR stays black on white with its quiet zone, never recoloured.
        $y += 16;
        $boxTop = $y;
        $darkTerms = ($t['terms'] ?? 'dark') === 'dark';
        $boxText = $darkTerms ? '#F3F4F6' : '#111827';
        $boxMuted = $darkTerms ? '#D1D5DB' : '#4B5563';
        $termLines = [];
        foreach (preg_split('/\R/u', $pass->terms ?? self::GENERIC_TERMS) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }
            foreach ($pdf->wrap('• '.$paragraph, 340, $s['small_size']) as $line) {
                $termLines[] = $line;
            }
        }
        $bulletY = $boxTop + 36;
        $room = max(1, (int) floor((774 - $bulletY) / 12.5));
        if (count($termLines) > $room) {
            $termLines = array_slice($termLines, 0, $room);
            $termLines[$room - 1] = rtrim($termLines[$room - 1], ' .').' ...';
        }
        $boxBottom = max($bulletY + count($termLines) * 12.5, $boxTop + 8 + $s['qr_size'] + 14 + 8) + 12;
        $pdf->fillRect($left, $boxTop, $width, $boxBottom - $boxTop, $darkTerms ? $primary : '#FFFFFF');
        $pdf->rect($left, $boxTop, $width, $boxBottom - $boxTop, 0.75, 0, $darkTerms ? $accent : $primary);
        if ($darkTerms) {
            $pdf->text($left + 12, $boxTop + 20, 'Terms & Conditions', 11, true, 0, $accent);
        } else {
            $tabW = $pdf->textWidth('Terms & Conditions', 11, true) + 20;
            $pdf->fillRect($left + 12, $boxTop + 4, $tabW, 20, $primary);
            $pdf->text($left + 22, $boxTop + 18, 'Terms & Conditions', 11, true, 0, $onPrimary);
        }
        $ty = $bulletY;
        foreach ($termLines as $line) {
            $pdf->text($left + 12, $ty, $line, $s['small_size'], false, 0, $boxText);
            $ty += 12.5;
        }
        $qr = $s['qr_size'];
        $qrX = $right - $qr - 12;
        $pdf->png($ticket->qrPng, $qrX, $boxTop + 8, $qr, $qr);
        $caption = 'Scan at the gate';
        $pdf->text($qrX + ($qr - $pdf->textWidth($caption, $s['caption_size'])) / 2, $boxTop + 8 + $qr + 14, $caption, $s['caption_size'], false, 0, $boxMuted);

        // Footer strip: event title left, short date right, on the theme primary.
        $pdf->fillRect(0, $s['footer_y'], PdfDocument::A4_WIDTH, $s['footer_h'], $primary);
        $footerDate = $pass->shortDate !== '' ? $pass->shortDate : $pass->startsAt;
        $pdf->text($right - $pdf->textWidth($footerDate, 11) - 10, $s['footer_y'] + 18, $footerDate, 11, false, 0, $onPrimary);
        $footerTitle = $pass->eventTitle;
        $avail = $width - $pdf->textWidth($footerDate, 11) - 40;
        while ($pdf->textWidth($footerTitle, 11) > $avail && mb_strlen($footerTitle) > 1) {
            $footerTitle = mb_substr($footerTitle, 0, -1);
        }
        if ($footerTitle !== $pass->eventTitle) {
            $footerTitle = rtrim($footerTitle).'…';
        }
        // Regular weight, not bold: the event title is already bold in the header, and a second bold
        // drawing would duplicate it for readers that list the bold runs (Bengali test).
        $pdf->text($left + 10, $s['footer_y'] + 18, $footerTitle, 11, false, 0, $onPrimary);

        // Partner line, under the strip, on the page background.
        $partnerY = $s['footer_y'] + $s['footer_h'] + 14;
        $partnerW = $pdf->textWidth('Ticketing Partner: ', 9) + $pdf->textWidth('Tickabo', 9, true);
        $partnerX = $centre - $partnerW / 2;
        $pdf->text($partnerX, $partnerY, 'Ticketing Partner: ', 9, false, 0, $onPage);
        $pdf->text($partnerX + $pdf->textWidth('Ticketing Partner: ', 9), $partnerY, 'Tickabo', 9, true, 0, $darkPage ? $accent : $primary);
    }

    /**
     * The stub header: the art panel (banner, or the primary band with the title in it when there is no
     * banner) and, past the dashed perforation, the stub panel — the ticket QR, the ticket number running
     * down, a barcode drawn from the ticket code, and the ADMIT ONE strip. Returns the header's bottom y.
     */
    private function stubHeader(PdfDocument $pdf, EntryPass $pass, EntryPassTicket $ticket, string $primary, string $accent, string $onPrimary, string $onAccent): float
    {
        $s = static::STYLE;
        $artW = $s['stub_art_w'];
        $panelX = $artW;
        $panelW = $s['stub_panel_w'];
        $h = $s['header_h'];

        if ($pass->bannerPng !== null) {
            $pdf->png($pass->bannerPng, 0, 0, $artW, $h);
        } else {
            $pdf->fillRect(0, 0, $artW, $h, $primary);
        }
        $pdf->fillRect($panelX, 0, $panelW, $h, $primary);
        $pdf->dashedLine($panelX, 6, $panelX, $h - 6, 1, 0, $onPrimary);

        // The ticket QR, top of the stub panel.
        $qr = 68;
        $qrX = $panelX + (146 - $qr) / 2;
        $pdf->png($ticket->qrPng, $qrX, 8, $qr, $qr);

        // Ticket number running down the panel, under the QR.
        $pdf->textUp($panelX + 33, $h - 4, 'TICKET NO. '.$ticket->code, 7, false, 0, $onPrimary);

        // Barcode: black bars on a white card, drawn from the ticket code (decorative — the QR admits).
        $barX = $panelX + 73;
        $barY = 96;
        $barW = 54;
        $barH = 78;
        $pdf->fillRect($barX, $barY, $barW, $barH, '#FFFFFF');
        $cursor = $barX + 2;
        $maxX = $barX + $barW - 2;
        $chars = str_split($ticket->code);
        $i = 0;
        while ($cursor < $maxX - 1) {
            $c = ord($chars[$i % count($chars)]);
            $bar = 1 + ($c % 3);
            if ($cursor + $bar > $maxX) {
                break;
            }
            $pdf->fillRect($cursor, $barY, $bar, $barH, '#000000');
            $cursor += $bar + 1 + (($c >> 2) % 2);
            $i++;
        }

        // ADMIT ONE strip, right edge.
        $stripX = $panelX + $panelW - 44;
        $pdf->fillRect($stripX, 0, 44, $h, $accent);
        $pdf->textUp($stripX + 22, 126, 'ADMIT ONE', 14, true, 0, $onAccent);

        return $h;
    }

    /** "<TIER> - ENTRY PASS - N of M", the tier cut with an ellipsis when it would overflow the pill. */
    private function titleLine(PdfDocument $pdf, EntryPassTicket $ticket, int $n, int $total): string
    {
        $tier = $ticket->ticketType;
        $suffix = ' - ENTRY PASS - '.$n.' of '.$total;
        while ($pdf->textWidth(mb_strtoupper($tier).$suffix, static::STYLE['title_line_size'], true) > 491 && mb_strlen($tier) > 1) {
            $tier = mb_substr($tier, 0, -1);
        }
        if ($tier !== $ticket->ticketType) {
            $tier = rtrim($tier).'…';
        }

        return mb_strtoupper($tier).$suffix;
    }

    /** The event title wrapped to at most two lines, the second cut with ' ...' when it is too long. */
    private function titleLines(PdfDocument $pdf, string $title, float $width): array
    {
        $lines = $pdf->wrap($title, $width, static::STYLE['title_size'], true);
        if (count($lines) > 2) {
            // head(): the same four-character cut as before, but never through the middle of a Bengali syllable.
            $lines = [$lines[0], rtrim(PdfDocument::head($lines[1], max(1, mb_strlen($lines[1]) - 4))).' ...'];
        }

        return $lines;
    }

    /** The city is the part of the venue after the last comma ("Test Hall, Dhaka" -> "Dhaka"). */
    private static function cityFromVenue(string $venue): string
    {
        $parts = explode(',', $venue);

        return trim((string) end($parts));
    }
}
