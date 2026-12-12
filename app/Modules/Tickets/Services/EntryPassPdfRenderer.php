<?php

namespace App\Modules\Tickets\Services;

use App\Modules\Tickets\EntryPass\EntryPass;
use App\Modules\Tickets\EntryPass\EntryPassBackdrop;
use App\Modules\Tickets\EntryPass\EntryPassTicket;
use App\Modules\Tickets\Themes\TicketThemes;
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
    /**
     * Brief H, H-B1 (gap G4): the terms printed when a pass carries no custom terms. This is the
     * standard ten (TicketRenderer::STANDARD_TERMS) — the same ten the HTML ticket prints. The
     * old 3-sentence generic line (GENERIC_TERMS, kept for compatibility) is no longer used as
     * the fallback: a buyer holding the PDF used to read different Rules from the buyer
     * holding the HTML ticket.
     */
    private static function defaultTerms(): string
    {
        return implode("\n", TicketRenderer::STANDARD_TERMS);
    }

    /**
     * Retained for compatibility: the old generic fallback line. No longer printed — see
     * defaultTerms().
     */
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
        // Brief H, H-B1 (gap G3): the document is the pass's paper size (A4 unless the frozen
        // theme says Legal/A3) — the Studio's page-size pick finally reaches the issued PDF.
        [$pageW, $pageH] = self::pageDims($pass);
        $pdf = new PdfDocument(width: $pageW, height: $pageH, title: 'Tickets '.$pass->orderCode);
        $total = count($pass->tickets);
        foreach ($pass->tickets as $i => $ticket) {
            $pdf->addPage();
            // Phase 6: a page whose ticket carries its own frozen look (another category of a mixed order)
            // is drawn in that look; a page with a full-page background is drawn layered. Everything else
            // goes through page() exactly as before, so a no-background pass keeps its bytes.
            $page = $ticket->look === null ? $pass : $pass->withLook($ticket->look['theme'] ?? null,
                $ticket->look['banner'] ?? null, $ticket->look['background'] ?? null, (int) ($ticket->look['glass'] ?? 12));
            if ($page->backgroundPng !== null) {
                $this->layeredPage($pdf, $page, $ticket, $i + 1, $total);
            } else {
                $this->page($pdf, $page, $ticket, $i + 1, $total);
            }
        }

        return $pdf->output();
    }

    /** Brief H, H-B1 (gap G3): the pass's paper size in points — A4 unless the frozen theme says Legal/A3. */
    private static function pageDims(EntryPass $pass): array
    {
        return PdfDocument::sizeFor($pass->pageSize);
    }

    /** Brief H, H-B1 (gap G2): a PNG's height/width aspect, or null when it cannot be read. Never throws. */
    private static function pngAspect(?string $png): ?float
    {
        if ($png === null || $png === '') {
            return null;
        }
        $size = @getimagesizefromstring($png);
        if ($size === false || $size[0] <= 0 || $size[1] <= 0) {
            return null;
        }

        return $size[1] / $size[0];
    }

    /**
     * Brief H, H-B1 (gap G2): the rectangle an image of aspect $aspect (height/width) occupies
     * inside a $w x $h slot, centred, never stretched — [x, y, w, h].
     *
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private static function containedRect(float $x, float $y, float $w, float $h, float $aspect): array
    {
        $drawnW = min($w, $h / $aspect);
        $drawnH = $drawnW * $aspect;

        return [$x + ($w - $drawnW) / 2, $y + ($h - $drawnH) / 2, $drawnW, $drawnH];
    }

    /**
     * Brief H, H-B1 — the ONE header block, shared by both PDF paths (and the same lines the
     * HTML preview overlays on the artwork): the title lines, then season / tagline / artists
     * when the pass carries them, then the date pill. Each line carries its size, weight and
     * leading; `height` is the block's total height, so the caller can centre it in the header.
     * A pass without the lines is just the title, exactly as before.
     *
     * @param  list<string>  $titleLines
     * @return array{lines: list<array{text: string, size: float, bold: bool, lh: float, pill: bool}>, height: float}
     */
    private function headerBlock(EntryPass $pass, array $titleLines, float $titleSize, float $titleLh): array
    {
        $lines = [];
        foreach ($titleLines as $line) {
            $lines[] = ['text' => $line, 'size' => $titleSize, 'bold' => true, 'lh' => $titleLh, 'pill' => false];
        }
        if ($pass->season !== null && $pass->season !== '') {
            $lines[] = ['text' => mb_strtoupper($pass->season), 'size' => 9.0, 'bold' => false, 'lh' => 13.0, 'pill' => false];
        }
        if ($pass->tagline !== null && $pass->tagline !== '') {
            $lines[] = ['text' => $pass->tagline, 'size' => 11.0, 'bold' => false, 'lh' => 15.0, 'pill' => false];
        }
        if ($pass->artists !== null && $pass->artists !== '') {
            $lines[] = ['text' => 'with', 'size' => 9.0, 'bold' => false, 'lh' => 12.0, 'pill' => false];
            $lines[] = ['text' => $pass->artists, 'size' => 11.0, 'bold' => false, 'lh' => 15.0, 'pill' => false];
        }
        if ($pass->datePill !== '') {
            $lines[] = ['text' => $pass->datePill, 'size' => 9.5, 'bold' => true, 'lh' => 24.0, 'pill' => true];
        }
        $height = 0.0;
        foreach ($lines as $line) {
            $height += $line['lh'];
        }

        return ['lines' => $lines, 'height' => $height];
    }

    /**
     * Brief H, H-B1: draws a header block centred on $cx, its top at $top. The pill line is a
     * bordered box around the short date (the PDF engine has no rounded corners, so the pill is
     * square-cornered — the border + centred text is as close as it gets). $y here is the top of
     * the block; each line's baseline sits one font size below its line top.
     *
     * @param  array{lines: list<array{text: string, size: float, bold: bool, lh: float, pill: bool}>, height: float}  $block
     */
    private function drawHeaderBlock(PdfDocument $pdf, array $block, float $cx, float $top, string $colour, string $pillBorder): void
    {
        $y = $top;
        foreach ($block['lines'] as $line) {
            if ($line['pill']) {
                $pillW = $pdf->textWidth($line['text'], $line['size'], true) + 28;
                $pillX = $cx - $pillW / 2;
                $pdf->rect($pillX, $y, $pillW, 20, 1, 0, $pillBorder);
                $pdf->text($cx - $pdf->textWidth($line['text'], $line['size'], true) / 2, $y + 14, $line['text'], $line['size'], true, 0, $colour);
            } else {
                $pdf->text($cx - $pdf->textWidth($line['text'], $line['size'], true) / 2, $y + $line['size'], $line['text'], $line['size'], $line['bold'], 0, $colour);
            }
            $y += $line['lh'];
        }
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
        // Header-text tone (Layered Ticket demo: Text tone Auto / light / dark): an explicit light/dark
        // tone uses the banner-aware header text colour for the title; Auto keeps the old colours.
        $headerTone = $t['display_options']['header_text_tone'] ?? 'auto';
        $headerTitleColour = in_array($headerTone, ['light', 'dark'], true) ? ($t['text_color_on_header'] ?? null) : null;
        $left = $s['margin'];
        [$pageW, $pageH] = self::pageDims($pass);
        $right = $pageW - $s['margin'];
        $width = $right - $left;
        $centre = $pageW / 2;
        // Brief H, H-B1 (gap G3): the footer sits the same distance from the bottom on every
        // paper size (A4: 792 = 841.89 − 49.89), not at a fixed A4 coordinate.
        $footerY = $pageH - 49.89;

        // Page background.
        $pdf->fillRect(0, 0, $pageW, $pageH, $pageBg);

        // Header. Brief H, H-B1: ONE header — the title, season, tagline, artists and date pill
        // sit ON the artwork (or in the band when there is none), exactly as the HTML preview
        // shows them; there is no title band below the artwork any more, so the header is the
        // artwork only. The banner is drawn inset (10 mm margins, like the rest of the ticket)
        // with a border — the PDF engine has no rounded corners, so the inset + border is the
        // closest it gets to the demo's inset rounded card.
        $headerColour = $headerTitleColour ?? $onPrimary;
        if (($t['layout'] ?? 'banner') === 'stub') {
            $artW = $width - $s['stub_panel_w'];
            $titleLines = $this->titleLines($pdf, $pass->eventTitle, $artW - 32);
            $block = $this->headerBlock($pass, $titleLines, $s['title_size'], 24.0);
            $headerBottom = $this->stubHeader($pdf, $pass, $ticket, $primary, $accent, $onPrimary, $onAccent, $t['head_bg'] ?? null,
                $left, $s['margin'], $artW, $block, $headerColour, (string) ($t['fit'] ?? 'image'));
            $y = $headerBottom;
        } else {
            $titleLines = $this->titleLines($pdf, $pass->eventTitle, $width - 32);
            $block = $this->headerBlock($pass, $titleLines, $s['title_size'], 24.0);
            if ($pass->bannerPng !== null) {
                // Brief H, H-B1 (gap G2): 'image' shows the whole artwork — the slot height follows
                // the image's own aspect (capped so a tall image cannot eat the page, and never
                // shorter than the header block); 'page' fills the fixed 2.25:1 slot, cover-cropped
                // by the builder, as before.
                $aspect = ($t['fit'] ?? 'image') === 'image' ? self::pngAspect($pass->bannerPng) : null;
                if ($aspect !== null) {
                    $slotH = min(max(max($width * $aspect, 80.0), $block['height'] + 16), 340.0);
                    $pdf->fillRect($left, $s['margin'], $width, $slotH, $t['head_bg'] ?? $primary);
                    [$bx, $by, $bw, $bh] = self::containedRect($left, $s['margin'], $width, $slotH, $aspect);
                    $pdf->png($pass->bannerPng, $bx, $by, $bw, $bh);
                    $pdf->rect($left, $s['margin'], $width, $slotH, 1, 0, $t['border'] ?? $accent);
                    $headerBottom = $s['margin'] + $slotH;
                    $blockTop = $s['margin'] + ($slotH - $block['height']) / 2;
                } else {
                    $pdf->png($pass->bannerPng, $left, $s['margin'], $width, $s['full_art_h']);
                    $pdf->rect($left, $s['margin'], $width, $s['full_art_h'], 1, 0, $t['border'] ?? $accent);
                    $headerBottom = $s['margin'] + $s['full_art_h'];
                    $blockTop = $s['margin'] + ($s['full_art_h'] - $block['height']) / 2;
                }
            } else {
                // A custom theme's hand-picked header-box background (head_bg) wins for the band.
                // The band grows when the header lines need it (a long title + all three lines).
                $bandH = max($s['full_band_h'], $block['height'] + 28);
                $pdf->fillRect($left, $s['margin'], $width, $bandH, $t['head_bg'] ?? $primary);
                $pdf->rect($left, $s['margin'], $width, $bandH, 1, 0, $t['border'] ?? $accent);
                $headerBottom = $s['margin'] + $bandH;
                $blockTop = $s['margin'] + ($bandH - $block['height']) / 2;
            }
            $this->drawHeaderBlock($pdf, $block, $centre, $blockTop, $headerColour, $accent);
            $y = $headerBottom;
        }

        // Title pill: "<TIER> - ENTRY PASS - N of M" on the primary, with accent rules either side.
        $titleLine = $this->titleLine($pdf, $ticket, $n, $total);
        $pillW = min($width, $pdf->textWidth($titleLine, $s['title_line_size'], true) + 32);
        $pillX = $centre - $pillW / 2;
        $pillY = $y + 14;
        // Phase 6: a custom theme's own pill/footer colour (absent on built-in themes: the primary, as before).
        $pdf->fillRect($pillX, $pillY, $pillW, 26, $t['pill_bg'] ?? $primary);
        $pdf->text($centre - $pdf->textWidth($titleLine, $s['title_line_size'], true) / 2, $pillY + 18, $titleLine, $s['title_line_size'], true, 0,
            isset($t['pill_bg']) ? TicketThemes::readableOn($t['pill_bg']) : $onPrimary);
        $ruleY = $pillY + 13;
        $pdf->line($left, $ruleY, $pillX - 12, $ruleY, 1.5, 0, $accent);
        $pdf->line($pillX + $pillW + 12, $ruleY, $right, $ruleY, 1.5, 0, $accent);

        // Detail grid: 2 columns x 3 rows. A cell with no data shows an em dash, never a blank.
        $gridTop = $pillY + 26 + 16;
        $rowH = $s['grid_row'];
        $mid = $left + $width / 2;
        $darkGrid = ($t['grid'] ?? 'dark') === 'dark';
        $gridFill = $t['grid_bg'] ?? ($darkGrid ? $primary : '#FFFFFF');
        $gridBorder = $t['border'] ?? ($darkGrid ? $accent : $primary);
        $gridLabel = $darkGrid ? $accent : $primary;
        // A custom theme's hand-picked info-box text (card_ink, contrast-guarded in resolve()) wins.
        $gridValue = $t['card_ink'] ?? ($darkGrid ? '#FFFFFF' : '#111827');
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
        $label($rx, $gridTop + 2 * $rowH + 15, 'PRICE');
        // Brief H, H-B1: the PRICE cell the HTML preview has (the old CITY cell is gone — the
        // city is the venue's tail, already shown in the DATE & VENUE cell's sub-line).
        $value($rx, $gridTop + 2 * $rowH + 31, $ticket->price !== '' ? $ticket->price : '—');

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
        // A custom theme's hand-picked terms text (terms_ink, contrast-guarded in resolve()) wins.
        $boxText = $t['terms_ink'] ?? ($darkTerms ? '#F3F4F6' : '#111827');
        $boxMuted = $darkTerms ? '#D1D5DB' : '#4B5563';
        // Brief H, H-B1: FULL terms, never truncated — the terms type and the QR shrink (in
        // steps) until the whole box fits above the footer. The old code cut the last line with
        // ' ...'; that cut is gone: every term prints in full on the one page.
        $termsFit = null;
        foreach ([[9.5, 120.0], [9.0, 120.0], [8.5, 108.0], [8.0, 96.0], [7.5, 96.0]] as [$termsSize, $qrTry]) {
            $lines = [];
            foreach (preg_split('/\R/u', $pass->terms ?? self::defaultTerms()) ?: [] as $paragraph) {
                $paragraph = trim($paragraph);
                if ($paragraph === '') {
                    continue;
                }
                foreach ($pdf->wrap('• '.$paragraph, 340, $termsSize) as $line) {
                    $lines[] = $line;
                }
            }
            $lh = $termsSize + 3;
            $bottom = max($boxTop + 36 + count($lines) * $lh, $boxTop + 8 + $qrTry + 14 + 8) + 12;
            $termsFit = ['size' => $termsSize, 'lh' => $lh, 'lines' => $lines, 'bottom' => $bottom, 'qr' => $qrTry];
            if ($bottom <= $footerY - 8) {
                break;
            }
        }
        $termLines = $termsFit['lines'];
        $termsLh = $termsFit['lh'];
        $termsSize = $termsFit['size'];
        $bulletY = $boxTop + 36;
        $boxBottom = $termsFit['bottom'];
        $pdf->fillRect($left, $boxTop, $width, $boxBottom - $boxTop, $t['terms_bg'] ?? ($darkTerms ? $primary : '#FFFFFF'));
        $pdf->rect($left, $boxTop, $width, $boxBottom - $boxTop, 0.75, 0, $t['border'] ?? ($darkTerms ? $accent : $primary));
        if ($darkTerms) {
            $pdf->text($left + 12, $boxTop + 20, 'Terms & Conditions', 11, true, 0, $accent);
        } else {
            $tabW = $pdf->textWidth('Terms & Conditions', 11, true) + 20;
            $pdf->fillRect($left + 12, $boxTop + 4, $tabW, 20, $primary);
            $pdf->text($left + 22, $boxTop + 18, 'Terms & Conditions', 11, true, 0, $onPrimary);
        }
        $ty = $bulletY;
        foreach ($termLines as $line) {
            $pdf->text($left + 12, $ty, $line, $termsSize, false, 0, $boxText);
            $ty += $termsLh;
        }
        $qr = $termsFit['qr'];
        $qrX = $right - $qr - 12;
        $pdf->png($ticket->qrPng, $qrX, $boxTop + 8, $qr, $qr);
        $caption = 'Scan at the gate';
        $pdf->text($qrX + ($qr - $pdf->textWidth($caption, $s['caption_size'])) / 2, $boxTop + 8 + $qr + 14, $caption, $s['caption_size'], false, 0, $boxMuted);

        // Footer strip: event title left, short date right, on the theme primary.
        $footerFill = $t['pill_bg'] ?? $primary;
        $onPrimary = isset($t['pill_bg']) ? TicketThemes::readableOn($t['pill_bg']) : $onPrimary;
        $pdf->fillRect(0, $footerY, $pageW, $s['footer_h'], $footerFill);
        $footerDate = $pass->shortDate !== '' ? $pass->shortDate : $pass->startsAt;
        $pdf->text($right - $pdf->textWidth($footerDate, 11) - 10, $footerY + 18, $footerDate, 11, false, 0, $onPrimary);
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
        $pdf->text($left + 10, $footerY + 18, $footerTitle, 11, false, 0, $onPrimary);

        // Partner line, under the strip, on the page background.
        $partnerY = $footerY + $s['footer_h'] + 14;
        $partnerW = $pdf->textWidth('Ticketing Partner: ', 9) + $pdf->textWidth('Tickabo', 9, true);
        $partnerX = $centre - $partnerW / 2;
        $pdf->text($partnerX, $partnerY, 'Ticketing Partner: ', 9, false, 0, $onPage);
        $pdf->text($partnerX + $pdf->textWidth('Ticketing Partner: ', 9), $partnerY, 'Tickabo', 9, true, 0, $darkPage ? $accent : $primary);
    }

    /**
     * Compaction steps for the layered page (FINAL A4 SPEC, NO-HEIGHT-SHRINK RULE): the ticket always spans
     * the full 190 mm content width; when the content is too tall for one A4 page the insides get tighter
     * — gaps, grid rows, terms type and the QR — never the width. Level 0 is the normal look.
     */
    protected const LAYERED = [
        0 => ['gap' => 14.0, 'row' => 46.0, 'title' => 20.0, 'title_lh' => 24.0, 'band' => 80.0, 'stub_h' => 150.0, 'notice' => 9.5, 'terms' => 9.5, 'terms_lh' => 12.5, 'qr' => 116.0],
        1 => ['gap' => 10.0, 'row' => 42.0, 'title' => 18.0, 'title_lh' => 22.0, 'band' => 66.0, 'stub_h' => 134.0, 'notice' => 9.0, 'terms' => 9.0, 'terms_lh' => 11.5, 'qr' => 104.0],
        2 => ['gap' => 7.0, 'row' => 38.0, 'title' => 16.0, 'title_lh' => 19.0, 'band' => 56.0, 'stub_h' => 120.0, 'notice' => 8.5, 'terms' => 8.5, 'terms_lh' => 10.5, 'qr' => 92.0],
        // Brief H, H-B1: two tighter steps, so the full terms (never truncated) plus the header
        // lines and the date pill still fit one A4 page with long names.
        3 => ['gap' => 5.0, 'row' => 36.0, 'title' => 15.0, 'title_lh' => 18.0, 'band' => 50.0, 'stub_h' => 110.0, 'notice' => 8.0, 'terms' => 8.0, 'terms_lh' => 10.0, 'qr' => 84.0],
        4 => ['gap' => 4.0, 'row' => 34.0, 'title' => 14.0, 'title_lh' => 17.0, 'band' => 46.0, 'stub_h' => 104.0, 'notice' => 7.5, 'terms' => 7.5, 'terms_lh' => 9.5, 'qr' => 76.0],
    ];

    /** 10 mm side margins on A4 (FINAL A4 SPEC: ~190 mm usable width). */
    protected const LAYERED_MARGIN = 28.35;

    /** Opacity (percent) of the translucent info containers over the veiled background. */
    protected const PANEL_OPACITY = ['grid' => 88, 'terms' => 88, 'footer' => 92];

    /**
     * Phase 6 (FINAL A4 SPEC, authoritative): the layered page of a ticket that has a full-page background.
     *   1 background artwork over the WHOLE page; 2 the glass veil at the theme's opacity over the ticket area;
     *   3 the header artwork ON the background (header and stub cells are transparent — no solid panel hides
     *   the background, and the background is never repeated inside the header); 4 the translucent info
     *   containers; 5 the ticket info; 6 the server QR; 7 the footer strip + "Ticketing Partner: Tickabo".
     * Layers 1, 2 and 4 are pre-flattened into one opaque image (EntryPassBackdrop): the PDF has no alpha.
     * Text over the artwork takes its colour from the backdrop under it (contrast guard: never white on
     * white or black on black), honouring the manual white/black choice when it reads.
     * One A4 page per ticket, content 190 mm wide; compaction (LAYERED) before anything is ever cut.
     */
    protected function layeredPage(PdfDocument $pdf, EntryPass $pass, EntryPassTicket $ticket, int $n, int $total): void
    {
        $t = $pass->theme ?? self::DEFAULT_THEME;
        $L = null;
        foreach (array_keys(static::LAYERED) as $level) {
            $L = $this->layeredLayout($pdf, $pass, $ticket, $t, $level, $n, $total);
            if ($L['fits']) {
                break;
            }
        }
        if (! $L['fits']) {
            // Brief H, H-B1: even the tightest step cannot hold every line — shrink the terms
            // type (and the QR with it) until it fits, instead of cutting terms with ' ...'.
            // The terms are never truncated: every term prints in full on the one page.
            $termsW = $width - $L['p']['qr'] - 46;
            for ($size = $L['p']['terms']; $size >= 7.0; $size -= 0.5) {
                $lines = [];
                foreach (preg_split('/\R/u', $pass->terms ?? self::defaultTerms()) ?: [] as $paragraph) {
                    $paragraph = trim($paragraph);
                    if ($paragraph === '') {
                        continue;
                    }
                    foreach ($pdf->wrap('• '.ltrim($paragraph, "•-* \t"), $termsW, $size) as $i => $line) {
                        $lines[] = $i === 0 ? $line : '   '.$line;
                    }
                }
                $lh = $size + 2;
                $h = max(34 + count($lines) * $lh + 8, $L['p']['qr'] + 30);
                if ($L['terms_top'] + $h <= $L['terms_limit']) {
                    $L['terms_lines'] = $lines;
                    $L['terms_h'] = $h;
                    $L['p']['terms'] = $size;
                    $L['p']['terms_lh'] = $lh;
                    $L['fits'] = true;
                    break;
                }
                $L['terms_lines'] = $lines;
                $L['terms_h'] = $h;
                $L['p']['terms'] = $size;
                $L['p']['terms_lh'] = $lh;
            }
        }

        $p = $L['p'];
        $left = $L['left'];
        $width = $L['width'];
        $right = $left + $width;
        [$pageW, $pageH] = self::pageDims($pass);
        $centre = $pageW / 2;
        $primary = $t['primary'];
        $accent = $t['accent'];
        $onPrimary = $t['on_primary'] ?? TicketThemes::readableOn($primary);
        $onAccent = $t['on_accent'] ?? TicketThemes::readableOn($accent);
        $border = $t['border'] ?? $accent;
        $manual = (string) ($t['display_options']['text_color'] ?? $t['text_color'] ?? 'auto');
        $gridFill = $t['grid_bg'] ?? ((($t['grid'] ?? 'dark') === 'dark') ? $primary : '#FFFFFF');
        $termsFill = $t['terms_bg'] ?? ((($t['terms'] ?? 'dark') === 'dark') ? $primary : '#FFFFFF');
        $stripFill = $t['pill_bg'] ?? $primary;
        $pillFill = $t['pill_bg'] ?? $primary;
        $glass = max(0, min(100, $pass->glassOpacity));

        // Layers 1 + 2 + 4: background, glass veil over the ticket area, translucent containers.
        $backdrop = EntryPassBackdrop::open((string) $pass->backgroundPng, $pageW);
        $lum = fn (float $x, float $y, float $w, float $h) => $backdrop?->luminance($x, $y, $w, $h) ?? 0.0;
        $ticketTop = $L['top'];
        $ticketBottom = $L['partner_y'] + 8;
        $backdrop?->veil($left, $ticketTop, $width, $ticketBottom - $ticketTop, $glass);
        $backdrop?->panel($left, $L['grid_top'], $width, 3 * $p['row'], $gridFill, static::PANEL_OPACITY['grid']);
        $backdrop?->panel($left, $L['terms_top'], $width, $L['terms_h'], $termsFill, static::PANEL_OPACITY['terms']);
        $backdrop?->panel($left, $L['strip_y'], $width, 24, $stripFill, static::PANEL_OPACITY['footer']);
        $titleColour = self::guardText($manual, $lum($L['title_box'][0], $L['title_box'][1], $L['title_box'][2], $L['title_box'][3]));
        $noticeColour = self::guardText($manual, $lum($left, $L['notice_top'], $width, max(1, $L['notice_h'])));
        $partnerColour = self::guardText($manual, $lum($left, $L['partner_y'] - 10, $width, 14));
        $pdf->pngShared($backdrop?->png() ?? (string) $pass->backgroundPng, 0, 0, $pageW, $pageH);
        unset($backdrop);

        // Layer 3: the header, transparent over the background — artwork, outline, stub parts.
        // Brief H, H-B1 (gap G2): with fit 'image' the artwork is drawn contained (whole image,
        // never stretched); with 'page' it fills its slot, as before.
        $bannerAspect = ($t['fit'] ?? 'image') === 'image' ? self::pngAspect($pass->bannerPng) : null;
        $top = $L['top'];
        $hh = $L['header_h'];
        if ($L['layout'] === 'stub') {
            $artW = $L['art_w'];
            if ($pass->bannerPng !== null) {
                if ($bannerAspect !== null) {
                    [$bx, $by, $bw, $bh] = self::containedRect($left, $top, $artW, $hh, $bannerAspect);
                    $pdf->pngShared($pass->bannerPng, $bx, $by, $bw, $bh);
                } else {
                    $pdf->pngShared($pass->bannerPng, $left, $top, $artW, $hh);
                }
            }
            $pdf->rect($left, $top, $width, $hh, 1, 0, $border);
            $panelX = $left + $artW;
            $pdf->dashedLine($panelX, $top + 6, $panelX, $top + $hh - 6, 1, 0, $border);
            $stripW = 36.0;
            $innerW = $width - $artW - $stripW;
            $qr = min(64.0, $innerW - 16);
            $pdf->png($ticket->qrPng, $panelX + ($innerW - $qr) / 2, $top + 8, $qr, $qr);
            // Brief H, H-B1: the ticket number under the QR, as in the HTML stub.
            $code = $ticket->code;
            $pdf->text($panelX + ($innerW - $pdf->textWidth($code, 8, true)) / 2, $top + 8 + $qr + 12, $code, 8, true, 0, $onPrimary);
            $barW = min(48.0, $innerW - 24);
            $barX = $panelX + ($innerW - $barW) / 2;
            $barY = $top + 8 + $qr + 20;
            $barH = max(20.0, $hh - ($barY - $top) - 8);
            $this->barcode($pdf, $ticket->code, $barX, $barY, $barW, $barH);
            $stripX = $right - $stripW;
            $pdf->fillRect($stripX, $top, $stripW, $hh, $accent);
            $label = 'ADMIT ONE';
            $pdf->textUp($stripX + $stripW / 2 + 5, $top + $hh / 2 + $pdf->textWidth($label, 13, true) / 2, $label, 13, true, 0, $onAccent);
        } else {
            if ($pass->bannerPng !== null) {
                if ($bannerAspect !== null) {
                    [$bx, $by, $bw, $bh] = self::containedRect($left, $top, $width, $hh, $bannerAspect);
                    $pdf->pngShared($pass->bannerPng, $bx, $by, $bw, $bh);
                } else {
                    $pdf->pngShared($pass->bannerPng, $left, $top, $width, $hh);
                }
            }
            $pdf->rect($left, $top, $width, $hh, 1, 0, $border);
        }
        // Brief H, H-B1: the header block — title + season / tagline / artists + date pill —
        // drawn ON the artwork, centred in the header, exactly as the HTML preview shows it.
        $this->drawHeaderBlock($pdf, $L['header_block'], $L['title_cx'], $L['title_y'], $titleColour, $border);

        // Title pill: "<TIER> - ENTRY PASS - N of M" ("1 of 1" for a single ticket).
        $titleLine = $this->titleLine($pdf, $ticket, $n, $total);
        $pillW = min($width, $pdf->textWidth($titleLine, $p['title'] - 7, true) + 32);
        $pillX = $centre - $pillW / 2;
        $pillY = $L['pill_y'];
        $pdf->fillRect($pillX, $pillY, $pillW, 24, $pillFill);
        $onPill = TicketThemes::readableOn($pillFill);
        $pdf->text($centre - $pdf->textWidth($titleLine, $p['title'] - 7, true) / 2, $pillY + 16.5, $titleLine, $p['title'] - 7, true, 0, $onPill);
        $pdf->line($left, $pillY + 12, $pillX - 12, $pillY + 12, 1.5, 0, $accent);
        $pdf->line($pillX + $pillW + 12, $pillY + 12, $right, $pillY + 12, 1.5, 0, $accent);

        // Layer 4 + 5: the detail grid on its translucent panel.
        $gridTop = $L['grid_top'];
        $row = $p['row'];
        $mid = $left + $width / 2;
        $gridValue = TicketThemes::readableOn($gridFill);
        $gridLabel = TicketThemes::contrast($accent, $gridFill) >= 3.0 ? $accent : $gridValue;
        $gridMuted = $gridValue;
        $pdf->rect($left, $gridTop, $width, 3 * $row, 0.75, 0, $border);
        $pdf->line($mid, $gridTop, $mid, $gridTop + 3 * $row, 0.5, 0, $border);
        $pdf->line($left, $gridTop + $row, $right, $gridTop + $row, 0.5, 0, $border);
        $pdf->line($left, $gridTop + 2 * $row, $right, $gridTop + 2 * $row, 0.5, 0, $border);
        $colW = $width / 2 - 20;
        $lx = $left + 10;
        $rx = $mid + 10;
        $ly = $row <= 40 ? 12 : 14;
        $vy = $row <= 40 ? 25 : 29;
        $sy = $row <= 40 ? 35 : 41;
        $cell = function (float $x, float $y, string $label, string $value, ?string $sub, bool $bold = false) use ($pdf, $gridLabel, $gridValue, $gridMuted, $colW, $ly, $vy, $sy) {
            $pdf->text($x, $y + $ly, $label, 7.5, true, 0, $gridLabel);
            $pdf->text($x, $y + $vy, self::fit($pdf, $value, $colW, 11, $bold), 11, $bold, 0, $gridValue);
            if ($sub !== null && $sub !== '') {
                $pdf->text($x, $y + $sy, self::fit($pdf, $sub, $colW, 9), 9, false, 0, $gridMuted);
            }
        };
        $date = $pass->shortDate !== '' ? $pass->shortDate : $pass->startsAt;
        $cell($lx, $gridTop, 'TICKET ID', $ticket->code, null, true);
        $cell($rx, $gridTop, 'GATE', $ticket->gate ?? '—', null);
        $cell($lx, $gridTop + $row, 'ORDER ID', $pass->orderCode, null);
        $cell($rx, $gridTop + $row, 'DATE & VENUE', $date, $pass->venue);
        $cell($lx, $gridTop + 2 * $row, 'TICKET HOLDER', $pass->holderName !== '' ? $pass->holderName : '—', $pass->holderPhone);
        // Brief H, H-B1: the PRICE cell the HTML preview has (the old CITY cell is gone — the
        // city is the venue's tail, already shown in the DATE & VENUE cell's sub-line).
        $cell($rx, $gridTop + 2 * $row, 'PRICE', $ticket->price !== '' ? $ticket->price : '—', null);

        // Non-transferable notice, full width, on the veiled background.
        $y = $L['notice_top'] + $p['notice'];
        foreach ($L['notice_lines'] as $line) {
            $pdf->text($left, $y, $line, $p['notice'], false, 0, $noticeColour);
            $y += $p['notice'] + 3;
        }

        // Terms panel with the QR beside it (the QR stays black on white with its quiet zone).
        $boxTop = $L['terms_top'];
        $boxH = $L['terms_h'];
        $termsText = TicketThemes::readableOn($termsFill);
        $termsHead = TicketThemes::contrast($accent, $termsFill) >= 3.0 ? $accent : $termsText;
        $pdf->rect($left, $boxTop, $width, $boxH, 0.75, 0, $border);
        $pdf->text($left + 12, $boxTop + 20, 'Terms & Conditions', 11, true, 0, $termsHead);
        $ty = $boxTop + 34;
        foreach ($L['terms_lines'] as $line) {
            $pdf->text($left + 12, $ty, $line, $p['terms'], false, 0, $termsText);
            $ty += $p['terms_lh'];
        }
        $qr = $p['qr'];
        $qrX = $right - $qr - 12;
        $pdf->line($qrX - 10, $boxTop + 10, $qrX - 10, $boxTop + $boxH - 10, 0.5, 0, $border);
        $pdf->png($ticket->qrPng, $qrX, $boxTop + 10, $qr, $qr);
        $caption = 'Scan at the gate';
        $pdf->text($qrX + ($qr - $pdf->textWidth($caption, 8)) / 2, $boxTop + 10 + $qr + 13, $caption, 8, false, 0, $termsText);

        // Layer 7: footer strip (event title | date) and the partner line.
        $stripY = $L['strip_y'];
        $onStrip = TicketThemes::readableOn($stripFill);
        $pdf->rect($left, $stripY, $width, 24, 0.75, 0, $border);
        $footerDate = $pass->shortDate !== '' ? $pass->shortDate : $pass->startsAt;
        $pdf->text($right - $pdf->textWidth($footerDate, 10) - 10, $stripY + 16, $footerDate, 10, false, 0, $onStrip);
        $avail = $width - $pdf->textWidth($footerDate, 10) - 40;
        $pdf->text($left + 10, $stripY + 16, self::fit($pdf, $pass->eventTitle, $avail, 10), 10, false, 0, $onStrip);
        $partnerY = $L['partner_y'];
        $partnerW = $pdf->textWidth('Ticketing Partner: ', 9) + $pdf->textWidth('Tickabo', 9, true);
        $partnerX = $centre - $partnerW / 2;
        $pdf->text($partnerX, $partnerY, 'Ticketing Partner: ', 9, false, 0, $partnerColour);
        $pdf->text($partnerX + $pdf->textWidth('Ticketing Partner: ', 9), $partnerY, 'Tickabo', 9, true, 0, $partnerColour);
    }

    /**
     * Positions for one compaction level of the layered page. Pure measuring, no drawing.
     *
     * @return array<string, mixed>
     */
    protected function layeredLayout(PdfDocument $pdf, EntryPass $pass, EntryPassTicket $ticket, array $t, int $level, int $n, int $total): array
    {
        $p = static::LAYERED[$level];
        $left = static::LAYERED_MARGIN;
        [$pageW, $pageH] = self::pageDims($pass);
        $width = $pageW - 2 * $left;
        $top = static::LAYERED_MARGIN;
        $layout = ($t['layout'] ?? 'banner') === 'stub' ? 'stub' : 'banner';
        $banner = $pass->bannerPng !== null;
        $artW = $layout === 'stub' ? $width - 150.0 : $width;
        // Brief H, H-B1: the title is ALWAYS inside the header now — with a banner too, as the
        // HTML preview shows it — together with the season / tagline / artists lines and the
        // date pill, in one block centred in the header. No title block below the artwork any
        // more, so the header is the artwork only and the page is shorter by exactly that block.
        // Gap G2: with fit 'image' the header height follows the artwork's own aspect (capped);
        // with 'page' the artwork keeps its 2.25:1 slot aspect (EntryPassBuilder crops it to
        // 1200x533): never stretched either way.
        $bannerAspect = $banner && ($t['fit'] ?? 'image') === 'image' ? self::pngAspect($pass->bannerPng) : null;
        $headerH = $banner
            ? ($bannerAspect !== null ? min(max($artW * $bannerAspect, 60.0), 340.0) : $artW / 2.25)
            : ($layout === 'stub' ? $p['stub_h'] : $p['band']);
        $titleW = $artW - 24;
        $titleLines = $pdf->wrap($pass->eventTitle, $titleW, $p['title'], true);
        if (count($titleLines) > 2) {
            $titleLines = [$titleLines[0], rtrim(PdfDocument::head($titleLines[1], max(1, mb_strlen($titleLines[1]) - 4))).' ...'];
        }
        $block = $this->headerBlock($pass, $titleLines, $p['title'], $p['title_lh']);
        // Without a banner the band grows when the header lines need it (a long title + all
        // three lines + the pill); with a banner the slot is tall enough as drawn — unless the
        // fit-image slot came out shorter than the header block, in which case it grows to hold it.
        if (! $banner) {
            $headerH = max($headerH, $block['height'] + 20);
        } elseif ($bannerAspect !== null) {
            $headerH = max($headerH, min($block['height'] + 20, 340.0));
        }
        $titleY = $top + ($headerH - $block['height']) / 2;
        $titleBox = [$left, $top, $artW, $headerH];
        $afterHeader = $top + $headerH;
        $titleCx = $layout === 'stub' ? $left + $artW / 2 : $pageW / 2;
        $pillY = $afterHeader + $p['gap'];
        $gridTop = $pillY + 24 + $p['gap'];
        $noticeTop = $gridTop + 3 * $p['row'] + $p['gap'] * 0.7;
        $noticeLines = $pdf->wrap(self::NOTICE, $width, $p['notice']);
        $noticeH = count($noticeLines) * ($p['notice'] + 3);
        $termsTop = $noticeTop + $noticeH + $p['gap'] * 0.6;
        $termsLines = [];
        $termsW = $width - $p['qr'] - 46;
        foreach (preg_split('/\R/u', $pass->terms ?? self::defaultTerms()) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }
            foreach ($pdf->wrap('• '.ltrim($paragraph, "•-* \t"), $termsW, $p['terms']) as $i => $line) {
                $termsLines[] = $i === 0 ? $line : '   '.$line;
            }
        }
        $termsH = max(34 + count($termsLines) * $p['terms_lh'] + 8, $p['qr'] + 30);
        $partnerY = $pageH - static::LAYERED_MARGIN + 4;
        $stripY = $partnerY - 14 - 24;
        $termsLimit = $stripY - $p['gap'];

        return [
            'p' => $p, 'level' => $level, 'layout' => $layout, 'left' => $left, 'width' => $width, 'top' => $top,
            'art_w' => $artW, 'header_h' => $headerH, 'title_lines' => $titleLines, 'title_y' => $titleY,
            'header_block' => $block,
            'title_box' => $titleBox, 'title_cx' => $titleCx, 'pill_y' => $pillY, 'grid_top' => $gridTop,
            'notice_top' => $noticeTop, 'notice_lines' => $noticeLines, 'notice_h' => $noticeH,
            'terms_top' => $termsTop, 'terms_lines' => $termsLines, 'terms_h' => $termsH, 'terms_limit' => $termsLimit,
            'strip_y' => $stripY, 'partner_y' => $partnerY,
            'fits' => $termsTop + $termsH <= $termsLimit,
        ];
    }

    /** Contrast guard for text over the backdrop (one rule for the PDF and the HTML ticket). */
    protected static function guardText(string $manual, float $luminance): string
    {
        return TicketThemes::guardText($manual, $luminance);
    }

    /** $text cut with an ellipsis to fit $width (a long name or title never runs out of its cell). */
    protected static function fit(PdfDocument $pdf, string $text, float $width, float $size, bool $bold = false): string
    {
        if ($pdf->textWidth($text, $size, $bold) <= $width) {
            return $text;
        }
        $cut = mb_strlen($text);
        while ($cut > 1 && $pdf->textWidth(PdfDocument::head($text, $cut).'…', $size, $bold) > $width) {
            $cut--;
        }

        return rtrim(PdfDocument::head($text, $cut)).'…';
    }

    /** Decorative bars from the ticket code on a white card (the QR is what admits anyone). */
    protected function barcode(PdfDocument $pdf, string $code, float $x, float $y, float $w, float $h): void
    {
        $pdf->fillRect($x, $y, $w, $h, '#FFFFFF');
        $cursor = $x + 3;
        $maxX = $x + $w - 3;
        $chars = str_split($code !== '' ? $code : 'X');
        $i = 0;
        while ($cursor < $maxX - 1) {
            $c = ord($chars[$i % count($chars)]);
            $bar = 1 + ($c % 3);
            if ($cursor + $bar > $maxX) {
                break;
            }
            $pdf->fillRect($cursor, $y + 3, $bar, $h - 6, '#000000');
            $cursor += $bar + 1 + (($c >> 2) % 2);
            $i++;
        }
    }

    /**
     * The stub header: the art panel (banner, or the primary band with the header block in it when
     * there is no banner) and, past the dashed perforation, the stub panel — the ticket QR, the
     * ticket number, a barcode drawn from the ticket code, and the ADMIT ONE strip. Brief H, H-B1:
     * the header is inset (10 mm margins, like the rest of the ticket) instead of full-bleed, the
     * title + season / tagline / artists + date pill sit ON the art panel (never below it), and
     * the ticket number IS printed under the QR — the demo shows it there, and the HTML stub
     * shows it too (portal QA #7's omission is superseded by the one-renderer rule: the PDF
     * draws what the preview shows).
     *
     * @param  array{lines: list<array{text: string, size: float, bold: bool, lh: float, pill: bool}>, height: float}  $block
     */
    private function stubHeader(PdfDocument $pdf, EntryPass $pass, EntryPassTicket $ticket, string $primary, string $accent, string $onPrimary, string $onAccent, ?string $headerFill = null, float $x0 = 0, float $top = 0, float $artW = 405.0, array $block = ['lines' => [], 'height' => 0.0], string $headerColour = '#FFFFFF', string $fit = 'image'): float
    {
        $s = static::STYLE;
        $panelX = $x0 + $artW;
        $panelW = $s['stub_panel_w'];
        $h = $s['header_h'];

        if ($pass->bannerPng !== null) {
            // Brief H, H-B1 (gap G2): 'image' shows the whole artwork contained in the art panel
            // (band behind it); 'page' fills the panel, cover-cropped by the builder.
            $aspect = $fit === 'image' ? self::pngAspect($pass->bannerPng) : null;
            if ($aspect !== null) {
                $pdf->fillRect($x0, $top, $artW, $h, $headerFill ?? $primary);
                [$bx, $by, $bw, $bh] = self::containedRect($x0, $top, $artW, $h, $aspect);
                $pdf->png($pass->bannerPng, $bx, $by, $bw, $bh);
            } else {
                $pdf->png($pass->bannerPng, $x0, $top, $artW, $h);
            }
        } else {
            // A custom theme's hand-picked header-box background (head_bg) wins for the art panel.
            $pdf->fillRect($x0, $top, $artW, $h, $headerFill ?? $primary);
        }
        $pdf->rect($x0, $top, $artW + $panelW, $h, 1, 0, $accent);
        // The header block, centred in the art panel.
        $this->drawHeaderBlock($pdf, $block, $x0 + $artW / 2, $top + ($h - $block['height']) / 2, $headerColour, $accent);
        $pdf->fillRect($panelX, $top, $panelW, $h, $primary);
        $pdf->dashedLine($panelX, $top + 6, $panelX, $top + $h - 6, 1, 0, $onPrimary);

        // The ticket QR, top of the stub panel.
        $qr = 68;
        $qrX = $panelX + (146 - $qr) / 2;
        $pdf->png($ticket->qrPng, $qrX, $top + 8, $qr, $qr);

        // The ticket number under the QR, as in the HTML stub (demo shape).
        $code = $ticket->code;
        $pdf->text($panelX + (146 - $pdf->textWidth($code, 8, true)) / 2, $top + 8 + $qr + 12, $code, 8, true, 0, $onPrimary);

        // Barcode: black bars on a white card, drawn from the ticket code (decorative — the QR admits).
        $barX = $panelX + 73;
        $barY = $top + 102;
        $barW = 54;
        $barH = 72;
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
        $pdf->fillRect($stripX, $top, 44, $h, $accent);
        $pdf->textUp($stripX + 22, $top + 126, 'ADMIT ONE', 14, true, 0, $onAccent);

        return $top + $h;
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
