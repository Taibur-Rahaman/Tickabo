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
        $right = PdfDocument::A4_WIDTH - $s['margin'];
        $width = $right - $left;
        $centre = PdfDocument::A4_WIDTH / 2;

        // Page background.
        $pdf->fillRect(0, 0, PdfDocument::A4_WIDTH, PdfDocument::A4_HEIGHT, $pageBg);

        // Header. With a banner the title goes below the artwork; without one it sits in the band.
        $titleWidth = ($t['layout'] ?? 'banner') === 'stub' && $pass->bannerPng === null ? $s['stub_art_w'] - 32 : $width;
        $titleLines = $this->titleLines($pdf, $pass->eventTitle, $titleWidth);
        if (($t['layout'] ?? 'banner') === 'stub') {
            $headerBottom = $this->stubHeader($pdf, $pass, $ticket, $primary, $accent, $onPrimary, $onAccent, $t['head_bg'] ?? null);
            if ($pass->bannerPng === null) {
                $ty = count($titleLines) > 1 ? 92 : 104;
                foreach ($titleLines as $line) {
                    $pdf->text($s['stub_art_w'] / 2 - $pdf->textWidth($line, $s['title_size'], true) / 2, $ty, $line, $s['title_size'], true, 0, $headerTitleColour ?? $onPrimary);
                    $ty += 24;
                }
            }
            $y = $headerBottom;
        } else {
            if ($pass->bannerPng !== null) {
                $pdf->png($pass->bannerPng, 0, 0, PdfDocument::A4_WIDTH, $s['full_art_h']);
                $headerBottom = $s['full_art_h'];
            } else {
                // A custom theme's hand-picked header-box background (head_bg) wins for the band.
                $pdf->fillRect(0, 0, PdfDocument::A4_WIDTH, $s['full_band_h'], $t['head_bg'] ?? $primary);
                $ty = count($titleLines) > 1 ? 50 : 62;
                foreach ($titleLines as $line) {
                    $pdf->text($centre - $pdf->textWidth($line, $s['title_size'], true) / 2, $ty, $line, $s['title_size'], true, 0, $headerTitleColour ?? $onPrimary);
                    $ty += 24;
                }
                $headerBottom = $s['full_band_h'];
            }
            $y = $headerBottom;
        }
        if ($pass->bannerPng !== null) {
            // Below the artwork, in the theme primary on a light page, white on a dark one — unless
            // the designer set an explicit header-text tone, which wins.
            $titleColour = $headerTitleColour ?? ($darkPage ? '#FFFFFF' : $primary);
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
        // A custom theme's hand-picked terms text (terms_ink, contrast-guarded in resolve()) wins.
        $boxText = $t['terms_ink'] ?? ($darkTerms ? '#F3F4F6' : '#111827');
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
            $pdf->text($left + 12, $ty, $line, $s['small_size'], false, 0, $boxText);
            $ty += 12.5;
        }
        $qr = $s['qr_size'];
        $qrX = $right - $qr - 12;
        $pdf->png($ticket->qrPng, $qrX, $boxTop + 8, $qr, $qr);
        $caption = 'Scan at the gate';
        $pdf->text($qrX + ($qr - $pdf->textWidth($caption, $s['caption_size'])) / 2, $boxTop + 8 + $qr + 14, $caption, $s['caption_size'], false, 0, $boxMuted);

        // Footer strip: event title left, short date right, on the theme primary.
        $footerFill = $t['pill_bg'] ?? $primary;
        $onPrimary = isset($t['pill_bg']) ? TicketThemes::readableOn($t['pill_bg']) : $onPrimary;
        $pdf->fillRect(0, $s['footer_y'], PdfDocument::A4_WIDTH, $s['footer_h'], $footerFill);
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
     * Compaction steps for the layered page (FINAL A4 SPEC, NO-HEIGHT-SHRINK RULE): the ticket always spans
     * the full 190 mm content width; when the content is too tall for one A4 page the insides get tighter
     * — gaps, grid rows, terms type and the QR — never the width. Level 0 is the normal look.
     */
    protected const LAYERED = [
        0 => ['gap' => 14.0, 'row' => 46.0, 'title' => 20.0, 'title_lh' => 24.0, 'band' => 80.0, 'stub_h' => 150.0, 'notice' => 9.5, 'terms' => 9.5, 'terms_lh' => 12.5, 'qr' => 116.0],
        1 => ['gap' => 10.0, 'row' => 42.0, 'title' => 18.0, 'title_lh' => 22.0, 'band' => 66.0, 'stub_h' => 134.0, 'notice' => 9.0, 'terms' => 9.0, 'terms_lh' => 11.5, 'qr' => 104.0],
        2 => ['gap' => 7.0, 'row' => 38.0, 'title' => 16.0, 'title_lh' => 19.0, 'band' => 56.0, 'stub_h' => 120.0, 'notice' => 8.5, 'terms' => 8.5, 'terms_lh' => 10.5, 'qr' => 92.0],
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
            // Even the tightest step cannot hold every line: the terms are cut with ' ...' (as page() does).
            $room = max(1, (int) floor(($L['terms_limit'] - $L['terms_top'] - 34 - 8) / $L['p']['terms_lh']));
            if (count($L['terms_lines']) > $room) {
                $L['terms_lines'] = array_slice($L['terms_lines'], 0, $room);
                $L['terms_lines'][$room - 1] = rtrim($L['terms_lines'][$room - 1], ' .').' ...';
            }
            $L['terms_h'] = max(34 + count($L['terms_lines']) * $L['p']['terms_lh'] + 8, $L['p']['qr'] + 30);
        }

        $p = $L['p'];
        $left = $L['left'];
        $width = $L['width'];
        $right = $left + $width;
        $centre = PdfDocument::A4_WIDTH / 2;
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
        $backdrop = EntryPassBackdrop::open((string) $pass->backgroundPng);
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
        $pdf->pngShared($backdrop?->png() ?? (string) $pass->backgroundPng, 0, 0, PdfDocument::A4_WIDTH, PdfDocument::A4_HEIGHT);
        unset($backdrop);

        // Layer 3: the header, transparent over the background — artwork, outline, stub parts.
        $top = $L['top'];
        $hh = $L['header_h'];
        if ($L['layout'] === 'stub') {
            $artW = $L['art_w'];
            if ($pass->bannerPng !== null) {
                $pdf->pngShared($pass->bannerPng, $left, $top, $artW, $hh);
            }
            $pdf->rect($left, $top, $width, $hh, 1, 0, $border);
            $panelX = $left + $artW;
            $pdf->dashedLine($panelX, $top + 6, $panelX, $top + $hh - 6, 1, 0, $border);
            $stripW = 36.0;
            $innerW = $width - $artW - $stripW;
            $qr = min(64.0, $innerW - 16);
            $pdf->png($ticket->qrPng, $panelX + ($innerW - $qr) / 2, $top + 8, $qr, $qr);
            $barW = min(48.0, $innerW - 24);
            $barX = $panelX + ($innerW - $barW) / 2;
            $barY = $top + 8 + $qr + 8;
            $barH = max(20.0, $hh - ($barY - $top) - 8);
            $this->barcode($pdf, $ticket->code, $barX, $barY, $barW, $barH);
            $stripX = $right - $stripW;
            $pdf->fillRect($stripX, $top, $stripW, $hh, $accent);
            $label = 'ADMIT ONE';
            $pdf->textUp($stripX + $stripW / 2 + 5, $top + $hh / 2 + $pdf->textWidth($label, 13, true) / 2, $label, 13, true, 0, $onAccent);
        } else {
            if ($pass->bannerPng !== null) {
                $pdf->pngShared($pass->bannerPng, $left, $top, $width, $hh);
            }
            $pdf->rect($left, $top, $width, $hh, 1, 0, $border);
        }
        $ty = $L['title_y'];
        foreach ($L['title_lines'] as $line) {
            $pdf->text($L['title_cx'] - $pdf->textWidth($line, $p['title'], true) / 2, $ty, $line, $p['title'], true, 0, $titleColour);
            $ty += $p['title_lh'];
        }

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
        $city = $pass->city !== '' ? $pass->city : ($pass->venue !== '' ? self::cityFromVenue($pass->venue) : '—');
        $cell($lx, $gridTop, 'TICKET ID', $ticket->code, null, true);
        $cell($rx, $gridTop, 'GATE', $ticket->gate ?? '—', null);
        $cell($lx, $gridTop + $row, 'ORDER ID', $pass->orderCode, null);
        $cell($rx, $gridTop + $row, 'DATE & VENUE', $date, $pass->venue);
        $cell($lx, $gridTop + 2 * $row, 'TICKET HOLDER', $pass->holderName !== '' ? $pass->holderName : '—', $pass->holderPhone);
        $cell($rx, $gridTop + 2 * $row, 'CITY', $city !== '' ? $city : '—', null);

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
        $width = PdfDocument::A4_WIDTH - 2 * $left;
        $top = static::LAYERED_MARGIN;
        $layout = ($t['layout'] ?? 'banner') === 'stub' ? 'stub' : 'banner';
        $banner = $pass->bannerPng !== null;
        $artW = $layout === 'stub' ? $width - 150.0 : $width;
        // The header artwork keeps its 2.25:1 slot aspect (EntryPassBuilder crops it to 1200x533): never stretched.
        $headerH = $banner ? $artW / 2.25 : ($layout === 'stub' ? $p['stub_h'] : $p['band']);
        $titleInside = ! $banner;
        $titleW = $titleInside ? $artW - 24 : $width;
        $titleLines = $pdf->wrap($pass->eventTitle, $titleW, $p['title'], true);
        if (count($titleLines) > 2) {
            $titleLines = [$titleLines[0], rtrim(PdfDocument::head($titleLines[1], max(1, mb_strlen($titleLines[1]) - 4))).' ...'];
        }
        $titleBlock = count($titleLines) * $p['title_lh'];
        if ($titleInside) {
            $titleY = $top + ($headerH - $titleBlock) / 2 + $p['title'] - 2;
            $titleBox = [$left, $top, $artW, $headerH];
            $afterHeader = $top + $headerH;
            $titleCx = $left + $artW / 2;
        } else {
            $titleY = $top + $headerH + $p['gap'] + $p['title'];
            $titleBox = [$left, $top + $headerH, $width, $titleBlock + $p['gap']];
            $afterHeader = $top + $headerH + $p['gap'] + $titleBlock;
            $titleCx = PdfDocument::A4_WIDTH / 2;
        }
        $pillY = $afterHeader + $p['gap'];
        $gridTop = $pillY + 24 + $p['gap'];
        $noticeTop = $gridTop + 3 * $p['row'] + $p['gap'] * 0.7;
        $noticeLines = $pdf->wrap(self::NOTICE, $width, $p['notice']);
        $noticeH = count($noticeLines) * ($p['notice'] + 3);
        $termsTop = $noticeTop + $noticeH + $p['gap'] * 0.6;
        $termsLines = [];
        $termsW = $width - $p['qr'] - 46;
        foreach (preg_split('/\R/u', $pass->terms ?? self::GENERIC_TERMS) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }
            foreach ($pdf->wrap('• '.ltrim($paragraph, "•-* \t"), $termsW, $p['terms']) as $i => $line) {
                $termsLines[] = $i === 0 ? $line : '   '.$line;
            }
        }
        $termsH = max(34 + count($termsLines) * $p['terms_lh'] + 8, $p['qr'] + 30);
        $partnerY = PdfDocument::A4_HEIGHT - static::LAYERED_MARGIN + 4;
        $stripY = $partnerY - 14 - 24;
        $termsLimit = $stripY - $p['gap'];

        return [
            'p' => $p, 'level' => $level, 'layout' => $layout, 'left' => $left, 'width' => $width, 'top' => $top,
            'art_w' => $artW, 'header_h' => $headerH, 'title_lines' => $titleLines, 'title_y' => $titleY,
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
     * The stub header: the art panel (banner, or the primary band with the title in it when there is no
     * banner) and, past the dashed perforation, the stub panel — the ticket QR, a barcode drawn from the
     * ticket code, and the ADMIT ONE strip. No ticket code text is printed under the QR (portal QA #7):
     * the code already appears once, in the detail grid's TICKET ID cell. Returns the header's bottom y.
     */
    private function stubHeader(PdfDocument $pdf, EntryPass $pass, EntryPassTicket $ticket, string $primary, string $accent, string $onPrimary, string $onAccent, ?string $headerFill = null): float
    {
        $s = static::STYLE;
        $artW = $s['stub_art_w'];
        $panelX = $artW;
        $panelW = $s['stub_panel_w'];
        $h = $s['header_h'];

        if ($pass->bannerPng !== null) {
            $pdf->png($pass->bannerPng, 0, 0, $artW, $h);
        } else {
            // A custom theme's hand-picked header-box background (head_bg) wins for the art panel.
            $pdf->fillRect(0, 0, $artW, $h, $headerFill ?? $primary);
        }
        $pdf->fillRect($panelX, 0, $panelW, $h, $primary);
        $pdf->dashedLine($panelX, 6, $panelX, $h - 6, 1, 0, $onPrimary);

        // The ticket QR, top of the stub panel.
        $qr = 68;
        $qrX = $panelX + (146 - $qr) / 2;
        $pdf->png($ticket->qrPng, $qrX, 8, $qr, $qr);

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
