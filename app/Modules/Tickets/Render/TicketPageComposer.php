<?php

namespace App\Modules\Tickets\Render;

use App\Modules\Tickets\EntryPass\EntryPass;
use App\Modules\Tickets\EntryPass\EntryPassBackdrop;
use App\Modules\Tickets\Services\TicketRenderer;
use App\Modules\Tickets\Themes\TicketThemes;
use App\Support\Pdf\FontBook;
use App\Support\Pdf\PdfDocument;
use InvalidArgumentException;

/**
 * Brief I: THE ticket template. One class lays a ticket out, once, for everything that shows a ticket:
 * the Studio preview, the on-screen ticket and the PDF the customer downloads. It turns one ticket of an
 * EntryPass into a TicketPage (a finished drawing); TicketPageSvg and TicketPagePdf then repeat that
 * drawing. There is no second layout anywhere — the HTML table (tickets/themed.blade.php) and the old
 * hand-drawn PDF pages are gone — so the preview and the download cannot disagree.
 *
 * The look is the one the Studio preview has always shown, in every theme (OD-042: stub / banner layouts,
 * light / dark page, grid and terms, serif-italic or sans title, outlined or solid class pill):
 *   - header: the artwork (or the theme band) with rounded corners; on it the title, then season /
 *     tagline / "with" + artists when the event has them, then the rounded date pill. A stub layout adds
 *     the perforated stub: QR on white, the barcode under it, the ticket number running DOWN beside them
 *     (never under a QR — owner rule), and the ADMIT ONE strip;
 *   - the "<CLASS> - ENTRY PASS - N of M" pill;
 *   - the detail grid, ONE canonical field set (FIELDS): Ticket ID, Date & Venue (the venue under the
 *     date), Order ID, Gate (OD-049), Name ("Name · phone"), Price;
 *   - the non-transferable notice; the Terms & Conditions box with the QR and CAPTION beside it;
 *   - the footer strip (title | date, centred), "Ticketing Partner: Tickabo" and the small theme line.
 *
 * Fit (FINAL A4 SPEC): the ticket always spans the full content width (10 mm margins) and is never scaled
 * as a picture. Its inside is fitted to the sheet instead, so the content runs from the top margin to the
 * bottom margin — no empty lower half, nothing cut, never a second page:
 *   - type, padding and gaps are set at ONE fixed density per paper size (density()), chosen so an ordinary
 *     ticket nearly fills the sheet. It does not depend on the ticket's text, so a sample holder name in
 *     the preview and a real one in the download are set at the same sizes and break at the same places;
 *   - the room that is left is shared out as air: into the header band and evenly between the blocks;
 *   - only when the text is too long for the sheet (long custom terms, mostly) is anything set smaller:
 *     first the terms alone, then, if that is not enough, everything together.
 *
 * Presentation only: it receives finished display data and decides nothing about which tickets, QRs or
 * people appear. Deterministic: the same pass gives the same page.
 */
final class TicketPageComposer
{
    /** The design space is the A4 width; other paper sizes are this width with their own height and a scale. */
    public const BASE_WIDTH = 595.28;

    /** 10 mm page margin on all four sides (FINAL A4 SPEC: about 190 mm usable width). */
    public const MARGIN = 28.35;

    /**
     * The canonical detail grid, in reading order (two columns, three rows). ONE field set for the preview,
     * the on-screen ticket and the PDF: the preview's own cells, with the gate (OD-049: printed on the
     * ticket) where the preview repeated the venue — the venue rides under the date, as the
     * "DATE & VENUE" label says.
     */
    public const FIELDS = ['TICKET ID', 'DATE & VENUE', 'ORDER ID', 'GATE', 'NAME', 'PRICE'];

    public const NOTICE = 'The entry pass is not transferable and not for sale. The organizers are not liable in any way for any unauthorized and unethical purchase/sale or transfer of the pass by a third party.';

    /** The one caption under the terms QR, in the preview and in the PDF alike. */
    public const CAPTION = 'Show this QR at the gate. Do not share it.';

    public const PREVIEW_LABEL = 'PREVIEW · sample name, ticket ID and order ID · this QR is not a ticket';

    public const SMALL_PRINT = 'Valid once. Screenshots work, but whoever shows it first gets in.';

    /**
     * The density of an A4 ticket: every size the Studio preview used (its CSS pixels as points) times
     * this. At 1.0 an ordinary ticket filled about three quarters of the sheet; at 1.2 it nearly fills it.
     */
    private const DENSITY = 1.2;

    /** The lowest density the inside may be tightened to when the text is too long for the sheet. */
    private const K_MIN = 0.45;

    /** How far the terms type alone is reduced before everything else starts to shrink. */
    private const TERMS_MIN = 0.62;

    /**
     * The default design (purple-full) for a pass built without a theme, e.g. in tests. Keep in sync with
     * config/ticket_themes.php: the renderer stays usable without the Laravel config.
     */
    private const DEFAULT_THEME = [
        'key' => 'purple-full', 'name' => 'Purple Full-Page', 'layout' => 'banner', 'page' => 'light', 'page_bg' => '#FFFFFF', 'page_fg' => '#000000',
        'grid' => 'dark', 'terms' => 'dark', 'primary' => '#4C1D95', 'accent' => '#A855F7', 'on_primary' => '#FFFFFF', 'on_accent' => '#000000',
        'strip_from' => '#4C1D95', 'strip_to' => '#7C3AED', 'strip_fg' => '#FFFFFF', 'title' => 'serif-italic', 'pill' => 'solid',
    ];

    public function compose(EntryPass $pass, int $index): TicketPage
    {
        $ticket = $pass->tickets[$index] ?? throw new InvalidArgumentException('The pass has no ticket '.$index.'.');
        // A page whose ticket carries its own frozen look (another category of a mixed order) is drawn in it.
        $own = $ticket->look !== null;
        $t = ($own ? ($ticket->look['theme'] ?? null) : $pass->theme) ?? self::DEFAULT_THEME;
        $banner = $own ? ($ticket->look['banner'] ?? null) : $pass->bannerPng;
        $background = $own ? ($ticket->look['background'] ?? null) : $pass->backgroundPng;
        $glass = max(0, min(100, $own ? (int) ($ticket->look['glass'] ?? TicketThemes::GLASS_OPACITY_DEFAULT) : $pass->glassOpacity));

        [$paperW, $paperH] = PdfDocument::sizeFor($pass->pageSize);
        $scale = $paperW / self::BASE_WIDTH;
        $pageW = self::BASE_WIDTH;
        $pageH = $paperH / $scale;
        $paper = isset(PdfDocument::PAGE_SIZES[$pass->pageSize]) ? $pass->pageSize : 'A4';
        $page = new TicketPage($pageW, $pageH, $scale, $paper);

        $m = self::MARGIN;
        $left = $m;
        $width = $pageW - 2 * $m;
        $right = $left + $width;
        $top = $m;
        $available = $pageH - 2 * $m;

        // ---------------------------------------------------------------- colours (the theme's, as the preview has always resolved them)
        $hex = fn (mixed $v, string $fallback): string => is_string($v) && preg_match(TicketThemes::HEX, $v) ? strtoupper($v) : $fallback;
        $primary = $hex($t['primary'] ?? null, '#4C1D95');
        $accent = $hex($t['accent'] ?? null, '#A855F7');
        $onPrimary = $hex($t['on_primary'] ?? null, TicketThemes::readableOn($primary));
        $pageBg = $hex($t['page_bg'] ?? null, '#FFFFFF');
        $pageFg = $hex($t['text_color_resolved'] ?? ($t['page_fg'] ?? null), TicketThemes::readableOn($pageBg));
        $darkPage = ($t['page'] ?? (TicketThemes::readableOn($pageBg) === '#FFFFFF' ? 'dark' : 'light')) === 'dark';
        $stub = ($t['layout'] ?? 'banner') === 'stub';
        $gradient = is_array($t['class_gradient'] ?? null) ? $t['class_gradient'] : null;
        $gradFrom = $hex($gradient['from'] ?? null, $primary);
        $gradTo = $hex($gradient['to'] ?? null, $primary);
        $gradAngle = (float) ($gradient['angle'] ?? 135);
        $onGrad = $hex($gradient['on_gradient'] ?? null, $onPrimary);
        $gridDark = ($t['grid'] ?? 'dark') === 'dark';
        $termsDark = ($t['terms'] ?? 'dark') === 'dark';
        $gridBg = $hex($t['grid_bg'] ?? null, $gridDark ? $primary : '#FFFFFF');
        $gridFg = $hex($t['card_ink'] ?? null, isset($t['grid_bg']) ? TicketThemes::readableOn($gridBg) : ($gridDark ? $onPrimary : '#111827'));
        $gridMuted = isset($t['grid_bg']) ? $gridFg : ($gridDark ? $onPrimary : '#4B5563');
        $gridBorder = $hex($t['border'] ?? null, $gridDark ? $accent : '#E5E7EB');
        $termsBg = $hex($t['terms_bg'] ?? null, $termsDark ? $primary : '#FFFFFF');
        $termsFg = $hex($t['terms_ink'] ?? null, isset($t['terms_bg']) ? TicketThemes::readableOn($termsBg) : ($termsDark ? $onPrimary : '#111827'));
        $termsMuted = isset($t['terms_bg']) ? $termsFg : ($termsDark ? $onPrimary : '#4B5563');
        $termsBorder = $hex($t['border'] ?? null, $termsDark ? $accent : '#E5E7EB');
        $termsHead = $accent; // as the preview has always drawn it
        $headBorder = $hex($t['border'] ?? null, $accent);
        $stripFrom = $hex($t['strip_from'] ?? null, $primary);
        $stripTo = $hex($t['strip_to'] ?? null, $accent);
        $stripFg = $hex($t['strip_fg'] ?? null, TicketThemes::readableOn($stripFrom));
        $titleFace = ($t['title'] ?? 'serif-italic') === 'sans-bold' ? FontBook::SANS_BOLD : FontBook::SERIF_BOLD_ITALIC;
        $options = is_array($t['display_options'] ?? null) ? $t['display_options'] : [];
        $manual = (string) ($options['text_color'] ?? 'auto');
        $tone = (string) ($options['header_text_tone'] ?? 'auto');
        $toneManual = $tone === 'light' ? 'white' : ($tone === 'dark' ? 'black' : 'auto');
        $stretch = ($t['background_fit'] ?? 'cover') === 'stretch';
        $fitImage = ($t['fit'] ?? 'image') === 'image' && ! $stretch;
        $headerTop = ($t['header_position'] ?? 'center') === 'top';
        $hasBg = $background !== null;

        // Over a full-page background, text takes its colour from what is actually under it, seen through
        // the glass (never white on white or black on black); a manual white/black choice is kept when it reads.
        $backdrop = $hasBg ? EntryPassBackdrop::open($background, $pageW) : null;
        $backdrop?->veil($left, $top, $width, $available, $glass);
        $over = fn (float $x, float $y, float $w, float $h, string $fallback): string => $backdrop === null
            ? $fallback
            : TicketThemes::guardText($manual, $backdrop->luminance($x, $y, $w, max(1.0, $h)));

        // ---------------------------------------------------------------- what the ticket says
        $date = $pass->shortDate !== '' ? $pass->shortDate : $pass->startsAt;
        $number = $ticket->number ?? $index + 1;
        $of = $ticket->of ?? count($pass->tickets);
        $terms = TicketRenderer::termLinesFrom($pass->terms);
        // [label, value, face, line under the value, what follows the value on its line]. The holder is
        // "Name · phone" on one line, as the preview shows it; the venue rides under the date.
        $phone = $pass->holderPhone !== null && trim($pass->holderPhone) !== '' ? trim($pass->holderPhone) : null;
        $cells = [
            ['TICKET ID', $ticket->code, FontBook::MONO_BOLD, null, null],
            ['DATE & VENUE', $date !== '' ? $date : '—', FontBook::SANS_BOLD, $pass->venue !== '' ? $pass->venue : null, null],
            ['ORDER ID', $pass->orderCode, FontBook::MONO_BOLD, null, null],
            ['GATE', $ticket->gate !== null && $ticket->gate !== '' ? $ticket->gate : '—', FontBook::SANS_BOLD, null, null],
            ['NAME', $pass->holderName !== '' ? $pass->holderName : '—', FontBook::SANS_BOLD, null, $phone],
            ['PRICE', $ticket->price !== '' ? $ticket->price : '—', FontBook::SANS_BOLD, null, null],
        ];
        $themeName = trim((string) ($t['name'] ?? ''));
        $small = implode(' · ', array_filter([$themeName !== '' ? $themeName.' theme' : '', $pass->eventCode, self::SMALL_PRINT], fn ($v) => $v !== ''));
        $bannerAspect = $banner !== null ? self::aspect($banner) : null;

        // ---------------------------------------------------------------- measure: every block's height at a density
        $measure = function (float $k, float $tk) use ($pass, $ticket, $stub, $width, $titleFace, $cells, $terms, $banner, $bannerAspect, $fitImage, $number, $of): array {
            $L = ['k' => $k, 'tk' => $tk];
            $L['gap'] = 7.5 * $k;

            // Header.
            $L['stubW'] = $stub ? 105 * $k : 0.0;
            $L['artW'] = $width - $L['stubW'];
            $block = self::headerBlock($pass, $titleFace, ($stub ? 22.5 : 24.0) * $k, $k, $L['artW'] - 24 * $k);
            $L['head'] = $block;
            $headH = $banner !== null && $fitImage && $bannerAspect !== null
                ? min(max($L['artW'] * $bannerAspect, 90 * $k), 240 * $k)
                : 135 * $k;
            $L['headH'] = max($headH, $block['height'] + 20 * $k, $stub ? 96 * $k : 0.0);

            // Class pill.
            $L['pillSize'] = 10.5 * $k;
            $L['pillSpacing'] = 0.75 * $k;
            $suffix = ' - ENTRY PASS - '.$number.' of '.$of;
            $room = $width - 33 * $k - FontBook::width($suffix, FontBook::SANS_BOLD, $L['pillSize'], $L['pillSpacing']) - $L['pillSpacing'];
            $L['pillText'] = FontBook::fit(mb_strtoupper($ticket->ticketType), FontBook::SANS_BOLD, $L['pillSize'], max(20.0, $room), $L['pillSpacing']).$suffix;
            $L['pillH'] = 24.1 * $k;

            // Detail grid: three rows of two cells; a row is as tall as its taller cell.
            $padX = 10.5 * $k;
            $padY = 7.5 * $k;
            $inner = $width / 2 - 2 * $padX;
            $L['grid'] = ['padX' => $padX, 'padY' => $padY, 'label' => 8.25 * $k, 'labelLh' => 9.5 * $k, 'value' => 12.0 * $k, 'sub' => 9.75 * $k, 'subLh' => 11.7 * $k, 'cells' => [], 'rows' => []];
            foreach ($cells as $i => [$label, $value, $face, $sub, $tail]) {
                // A value that is a little too wide is set a little smaller before it is wrapped.
                $whole = $tail !== null ? $value.' · '.$tail : $value;
                [$size, $fits] = self::valueSize($whole, $face, $L['grid']['value'], $inner);
                if ($fits || $tail === null) {
                    $valueLines = self::lines($whole, $face, $size, $inner, 2);
                } else {
                    // The name and the number do not fit side by side: the number takes the next line, so
                    // neither is ever cut to make room for the other.
                    [$size] = self::valueSize($value, $face, $L['grid']['value'], $inner);
                    $valueLines = [...self::lines($value, $face, $size, $inner, 2), FontBook::fit($tail, $face, $size, $inner)];
                }
                $subLines = $sub !== null && $sub !== '' ? self::lines($sub, FontBook::SANS, $L['grid']['sub'], $inner, 2) : [];
                $lh = $size * 1.15;
                $height = 2 * $padY + $L['grid']['labelLh'] + 1.5 * $k + count($valueLines) * $lh + ($subLines === [] ? 0.0 : 1.0 * $k + count($subLines) * $L['grid']['subLh']);
                $L['grid']['cells'][$i] = ['label' => $label, 'face' => $face, 'size' => $size, 'lh' => $lh, 'value' => $valueLines, 'sub' => $subLines, 'height' => $height];
                $L['grid']['rows'][intdiv($i, 2)] = max($L['grid']['rows'][intdiv($i, 2)] ?? 0.0, $height);
            }
            $L['gridH'] = array_sum($L['grid']['rows']);

            // Non-transferable notice.
            $L['noticeSize'] = 9.0 * $k;
            $L['noticeLh'] = 11.7 * $k;
            $L['noticeLines'] = FontBook::wrap(self::NOTICE, FontBook::SANS, $L['noticeSize'], $width);
            $L['noticeH'] = count($L['noticeLines']) * $L['noticeLh'];

            // Terms box: heading + bullets on the left, the QR and its caption on the right.
            $pad = 9.0 * $k;
            $qrCol = 135.0 * $k;
            $qr = 105.0 * $k;
            $qrBox = $qr + 9.0 * $k;
            $capSize = 9.0 * $k;
            $capLh = 11.25 * $k;
            $capLines = FontBook::wrap($ticket->qrPng !== null ? self::CAPTION : 'This ticket has no QR code.', FontBook::SANS, $capSize, $qrCol - 18 * $k);
            $size = 9.75 * $k * $tk;
            $lh = $size * 1.55;
            $indent = 13.5 * $k;
            $textW = $width - $qrCol - 2 * $pad - $indent;
            $items = [];
            $count = 0;
            foreach ($terms as $term) {
                $lines = FontBook::wrap($term, FontBook::SANS, $size, $textW);
                $items[] = $lines;
                $count += count($lines);
            }
            $headLh = 13.8 * $k;
            $L['terms'] = ['pad' => $pad, 'qrCol' => $qrCol, 'qr' => $qr, 'qrBox' => $qrBox, 'capSize' => $capSize, 'capLh' => $capLh, 'capLines' => $capLines,
                'size' => $size, 'lh' => $lh, 'indent' => $indent, 'items' => $items, 'headSize' => 12.0 * $k, 'headLh' => $headLh, 'headGap' => 6.0 * $k];
            $L['termsH'] = max($pad + $headLh + 6.0 * $k + $count * $lh + $pad, 12 * $k + $qrBox + 6 * $k + count($capLines) * $capLh + 12 * $k);

            // Footer strip, partner line, small line.
            $L['stripH'] = 28.0 * $k;
            $L['partnerGap'] = 9.0 * $k;
            $L['partnerH'] = 12.0 * $k;
            $L['smallGap'] = 6.0 * $k;
            $L['smallH'] = 9.5 * $k;

            $L['total'] = $L['headH']
                + $L['gap'] + $L['pillH'] + 1.5 * $k
                + $L['gap'] + $L['gridH']
                + $L['gap'] + $L['noticeH']
                + $L['gap'] + $L['termsH']
                + $L['gap'] + $L['stripH']
                + $L['partnerGap'] + $L['partnerH']
                + $L['smallGap'] + $L['smallH'];

            return $L;
        };

        // ---------------------------------------------------------------- fit: the paper's density; tighter only when the text is too long
        $density = self::density($available);
        $L = $measure($density, 1.0);
        if ($L['total'] > $available) {
            $L = self::densest($measure, $density, $density, 1.0, $available, false, self::TERMS_MIN)
                ?? self::densest($measure, self::K_MIN, $density, self::TERMS_MIN, $available, true)
                ?? $measure(self::K_MIN, self::TERMS_MIN);
        }
        $k = $L['k'];
        // The room that is left goes into the header band when it has no artwork to keep in proportion,
        // then evenly between the blocks: the footer always sits on the bottom margin.
        $spare = max(0.0, $available - $L['total']);
        if ($spare > 0.0 && ! ($banner !== null && $fitImage && $bannerAspect !== null)) {
            $grow = min($spare * 0.45, 0.5 * $L['headH']);
            $L['headH'] += $grow;
            $spare -= $grow;
        }
        $air = $spare / 7;

        // ---------------------------------------------------------------- paint
        // Layer 1: the full-page background artwork when the design has one — the first thing drawn, over
        // the whole page, with no solid fill under or over it (FINAL A4 SPEC) — otherwise the page colour.
        if ($hasBg) {
            $page->image($background, 0, 0, $pageW, $pageH, 'background', null, true);
        } else {
            $page->rect(0, 0, $pageW, $pageH, ['fill' => $pageBg, 'part' => 'page']);
        }
        // Layer 2: the glass veil over the ticket area (a stored design value; 0 = none).
        if ($glass > 0) {
            $page->rect($left, $top, $width, $available, ['fill' => '#FFFFFF', 'opacity' => $glass / 100, 'part' => 'veil']);
        }

        // Header: artwork or theme band, rounded; a stub layout keeps the right-hand corners for the stub.
        $y = $top;
        $headH = $L['headH'];
        $artW = $L['artW'];
        $radius = 9.0 * $k;
        $artRadius = $stub ? [$radius, 0.0, 0.0, $radius] : $radius;
        $artShape = TicketPage::roundedRect($left, $y, $artW, $headH, $artRadius);
        if (! $hasBg) {
            $page->path($artShape, isset($t['head_bg']) ? ['fill' => $hex($t['head_bg'], $primary), 'part' => 'header']
                : ['gradient' => self::axis($left, $y, $artW, $headH, $gradAngle, $gradFrom, $gradTo), 'part' => 'header']);
        }
        if ($banner !== null && $bannerAspect !== null) {
            if ($stretch) {
                [$ix, $iy, $iw, $ih] = [$left, $y, $artW, $headH];
            } else {
                // Cover the slot (it follows the artwork's own shape when the fit is "image", so nothing
                // is cropped then); the slot's rounded outline crops whatever overhangs.
                $iw = max($artW, $headH / $bannerAspect);
                $ih = $iw * $bannerAspect;
                $ix = $left + ($artW - $iw) / 2;
                $iy = $headerTop ? $y : $y + ($headH - $ih) / 2;
            }
            $page->image($banner, $ix, $iy, $iw, $ih, 'header', $artShape, true);
        }
        $page->path($artShape, ['stroke' => $headBorder, 'strokeWidth' => 0.75, 'part' => 'header.outline']);

        // The header lines, centred on the artwork.
        $headLum = $banner !== null ? (TicketThemes::imageLuminance($banner) ?? self::luminance($primary))
            : ($backdrop !== null ? $backdrop->luminance($left, $y, $artW, $headH)
                : self::luminance(isset($t['head_bg']) ? $hex($t['head_bg'], $primary) : self::mix($gradFrom, $gradTo)));
        $headFg = $banner === null && $backdrop === null && $toneManual === 'auto' && ! isset($t['head_bg'])
            ? $onGrad
            : TicketThemes::guardText($toneManual, $headLum);
        $cx = $left + $artW / 2;
        $ly = $y + ($headH - $L['head']['height']) / 2;
        foreach ($L['head']['lines'] as $line) {
            $ly += $line['gap'];
            if ($line['kind'] === 'pill') {
                $textW = FontBook::width($line['text'], $line['face'], $line['size'], $line['spacing']);
                $icon = 7.5 * $k;
                $pillW = $textW + $icon + 3.5 * $k + 21 * $k;
                $px = $cx - $pillW / 2;
                $page->rect($px, $ly, $pillW, $line['lh'], ['fill' => '#FFFFFF', 'opacity' => 0.14, 'radius' => $line['lh'] / 2, 'part' => 'date-pill']);
                $page->rect($px, $ly, $pillW, $line['lh'], ['stroke' => $headFg, 'strokeWidth' => 1.125 * $k, 'radius' => $line['lh'] / 2, 'part' => 'date-pill.outline']);
                // The calendar mark: a small rounded square with a heavy top edge.
                $ix = $px + 10.5 * $k;
                $iy = $ly + ($line['lh'] - $icon) / 2;
                $page->rect($ix, $iy, $icon, $icon, ['stroke' => $headFg, 'strokeWidth' => 1.0 * $k, 'radius' => 1.4 * $k, 'part' => 'date-pill.icon']);
                $page->rect($ix, $iy, $icon, 2.2 * $k, ['fill' => $headFg, 'radius' => [1.4 * $k, 1.4 * $k, 0.0, 0.0], 'part' => 'date-pill.icon']);
                $page->text($line['text'], $ix + $icon + 3.5 * $k, self::capLine($ly + $line['lh'] / 2, $line['size'], $line['face']), $line['face'], $line['size'], $headFg,
                    ['spacing' => $line['spacing'], 'part' => 'date-pill']);
            } else {
                $page->textCentred($line['text'], $cx, self::baseline($ly, $line['lh'], $line['size'], $line['face']), $line['face'], $line['size'], $headFg,
                    ['spacing' => $line['spacing'], 'opacity' => $line['opacity'], 'part' => $line['kind']]);
            }
            $ly += $line['lh'];
        }

        // The stub: QR, barcode, the ticket number running down beside them, and the ADMIT ONE strip.
        if ($stub) {
            $sx = $left + $artW;
            $stubW = $L['stubW'];
            $stubShape = TicketPage::roundedRect($sx, $y, $stubW, $headH, [0.0, $radius, $radius, 0.0]);
            if (! $hasBg) {
                $page->path($stubShape, ['fill' => $pageBg, 'part' => 'stub']);
            }
            $stubFg = $over($sx, $y, $stubW, $headH, $pageFg);
            $stripW = 22.5 * $k;
            $stripX = $right - $stripW;
            $page->path(TicketPage::roundedRect($stripX, $y, $stripW, $headH, [0.0, $radius, $radius, 0.0]),
                ['gradient' => ['x1' => $stripX, 'y1' => $y, 'x2' => $stripX, 'y2' => $y + $headH, 'from' => $stripFrom, 'to' => $stripTo], 'part' => 'stub.admit']);
            $admit = 10.5 * $k;
            $admitSpacing = 2.25 * $k;
            $admitLen = FontBook::width('ADMIT ONE', FontBook::SANS_BOLD, $admit, $admitSpacing);
            if ($admitLen > $headH - 12 * $k) {
                $shrink = ($headH - 12 * $k) / $admitLen;
                [$admit, $admitSpacing, $admitLen] = [$admit * $shrink, $admitSpacing * $shrink, $admitLen * $shrink];
            }
            $page->text('ADMIT ONE', $stripX + $stripW / 2 - self::cap(FontBook::SANS_BOLD) * $admit / 2, $y + ($headH - $admitLen) / 2, FontBook::SANS_BOLD, $admit, $stripFg,
                ['spacing' => $admitSpacing, 'rotate' => 90.0, 'part' => 'stub.admit']);
            $page->path($stubShape, ['stroke' => $headBorder, 'strokeWidth' => 0.75, 'part' => 'stub.outline']);
            // The perforation between the artwork and the stub.
            $page->line($sx, $y + 3 * $k, $sx, $y + $headH - 3 * $k, $headBorder, 2.25 * $k, [4.5 * $k, 2.25 * $k], 'stub.perforation');

            // Ticket number, reading down, in its own column left of the strip — beside the QR, never under it.
            $noW = 12.0 * $k;
            $noX = $stripX - $noW;
            $noSize = 7.5 * $k;
            $noSpacing = 0.75 * $k;
            $noLabel = 'TICKET NO.';
            $noGap = FontBook::width(' ', FontBook::SANS, $noSize) + $noSpacing;
            $noLen = FontBook::width($noLabel, FontBook::SANS, $noSize, $noSpacing) + $noGap + FontBook::width($ticket->code, FontBook::SANS_BOLD, $noSize, $noSpacing);
            if ($noLen > $headH - 10 * $k) {
                $shrink = ($headH - 10 * $k) / $noLen;
                [$noSize, $noSpacing, $noGap, $noLen] = [$noSize * $shrink, $noSpacing * $shrink, $noGap * $shrink, $noLen * $shrink];
            }
            $noBase = $noX + $noW / 2 - self::cap(FontBook::SANS) * $noSize / 2;
            $ny = $y + ($headH - $noLen) / 2;
            $ny += $page->text($noLabel, $noBase, $ny, FontBook::SANS, $noSize, $stubFg, ['spacing' => $noSpacing, 'rotate' => 90.0, 'part' => 'stub.ticket-no.label']) + $noGap;
            $page->text($ticket->code, $noBase, $ny, FontBook::SANS_BOLD, $noSize, $stubFg, ['spacing' => $noSpacing, 'rotate' => 90.0, 'part' => 'stub.ticket-no']);

            // QR on its white box, the decorative barcode under it (the QR is what admits anyone).
            $colX = $sx + 1.5 * $k;
            $colW = $noX - $colX;
            $qr = min(48.0 * $k, $colW - 12 * $k);
            $box = $qr + 6 * $k;
            $barW = min(48.0 * $k, $colW - 8 * $k);
            $barH = 24.0 * $k;
            $stack = $box + 4.5 * $k + $barH;
            $qy = $y + ($headH - $stack) / 2;
            $qx = $colX + ($colW - $box) / 2;
            self::qr($page, $ticket->qrPng, $qx, $qy, $box, 3 * $k, 'stub.qr');
            $bx = $colX + ($colW - $barW) / 2;
            $by = $qy + $box + 4.5 * $k;
            $page->rect($bx, $by, $barW, $barH, ['fill' => '#FFFFFF', 'part' => 'stub.barcode']);
            self::barcode($page, $ticket->code, $bx + 3 * $k, $by + 2.25 * $k, $barW - 6 * $k, $barH - 4.5 * $k);
        }
        $y += $headH;

        // Class pill: "<CLASS> - ENTRY PASS - N of M".
        $y += $L['gap'] + $air;
        $pillTextW = FontBook::width($L['pillText'], FontBook::SANS_BOLD, $L['pillSize'], $L['pillSpacing']);
        $pillW = min($width, $pillTextW + 33 * $k);
        $pillX = $pageW / 2 - $pillW / 2;
        if (($t['pill'] ?? 'solid') === 'solid') {
            $pillFill = $hex($t['pill_bg'] ?? null, $primary);
            $pillFg = isset($t['pill_bg']) ? TicketThemes::readableOn($pillFill) : $onPrimary;
            $page->rect($pillX, $y, $pillW, $L['pillH'], ['fill' => $pillFill, 'radius' => $L['pillH'] / 2, 'part' => 'pill']);
        } else {
            $pillFg = $darkPage ? $accent : $primary;
            if ($backdrop !== null) {
                // An outlined pill sits straight on the artwork: keep the theme colour while it reads there.
                $under = $backdrop->luminance($pillX, $y, $pillW, $L['pillH']);
                $ink = self::luminance($pillFg);
                if ((max($under, $ink) + 0.05) / (min($under, $ink) + 0.05) < 2.0) {
                    $pillFg = TicketThemes::guardText($manual, $under);
                }
            }
            $page->rect($pillX + 0.75 * $k, $y + 0.75 * $k, $pillW - 1.5 * $k, $L['pillH'] - 1.5 * $k, ['stroke' => $pillFg, 'strokeWidth' => 1.5 * $k, 'radius' => $L['pillH'] / 2, 'part' => 'pill']);
        }
        $page->textCentred($L['pillText'], $pageW / 2, self::capLine($y + $L['pillH'] / 2, $L['pillSize'], FontBook::SANS_BOLD), FontBook::SANS_BOLD, $L['pillSize'], $pillFg,
            ['spacing' => $L['pillSpacing'], 'part' => 'pill']);
        $y += $L['pillH'] + 1.5 * $k;

        // Detail grid.
        $y += $L['gap'] + $air;
        $G = $L['grid'];
        $page->rect($left, $y, $width, $L['gridH'], ['fill' => $gridBg, 'radius' => 7.5 * $k, 'part' => 'grid']);
        $mid = $left + $width / 2;
        $rowY = $y;
        foreach ($G['rows'] as $r => $rowH) {
            foreach ([0, 1] as $c) {
                $cell = $G['cells'][2 * $r + $c];
                $cellX = ($c === 0 ? $left : $mid) + $G['padX'];
                $cy = $rowY + ($rowH - $cell['height']) / 2 + $G['padY'];
                $page->text($cell['label'], $cellX, self::baseline($cy, $G['labelLh'], $G['label'], FontBook::SANS), FontBook::SANS, $G['label'], $gridMuted,
                    ['spacing' => 0.75 * $k, 'part' => 'grid.label']);
                $cy += $G['labelLh'] + 1.5 * $k;
                foreach ($cell['value'] as $line) {
                    $page->text($line, $cellX, self::baseline($cy, $cell['lh'], $cell['size'], $cell['face']), $cell['face'], $cell['size'], $gridFg, ['part' => 'grid.value']);
                    $cy += $cell['lh'];
                }
                $cy += $cell['sub'] === [] ? 0.0 : 1.0 * $k;
                foreach ($cell['sub'] as $line) {
                    $page->text($line, $cellX, self::baseline($cy, $G['subLh'], $G['sub'], FontBook::SANS), FontBook::SANS, $G['sub'], $gridMuted, ['part' => 'grid.sub']);
                    $cy += $G['subLh'];
                }
            }
            $rowY += $rowH;
            if ($r < count($G['rows']) - 1) {
                $page->line($left, $rowY, $right, $rowY, $gridBorder, 0.75, null, 'grid.rule');
            }
        }
        $page->line($mid, $y, $mid, $y + $L['gridH'], $gridBorder, 0.75, null, 'grid.rule');
        $page->rect($left, $y, $width, $L['gridH'], ['stroke' => $gridBorder, 'strokeWidth' => 0.75, 'radius' => 7.5 * $k, 'part' => 'grid.outline']);
        $y += $L['gridH'];

        // Non-transferable notice.
        $y += $L['gap'] + $air;
        $noticeFg = $over($left, $y, $width, $L['noticeH'], $pageFg);
        foreach ($L['noticeLines'] as $line) {
            $page->text($line, $left, self::baseline($y, $L['noticeLh'], $L['noticeSize'], FontBook::SANS), FontBook::SANS, $L['noticeSize'], $noticeFg, ['part' => 'notice']);
            $y += $L['noticeLh'];
        }

        // Terms & Conditions with the QR beside them.
        $y += $L['gap'] + $air;
        $T = $L['terms'];
        $page->rect($left, $y, $width, $L['termsH'], ['fill' => $termsBg, 'radius' => 7.5 * $k, 'part' => 'terms']);
        $ty = $y + $T['pad'];
        $page->text('Terms & Conditions', $left + $T['pad'], self::baseline($ty, $T['headLh'], $T['headSize'], FontBook::SANS_BOLD), FontBook::SANS_BOLD, $T['headSize'], $termsHead, ['part' => 'terms.heading']);
        $ty += $T['headLh'] + $T['headGap'];
        foreach ($T['items'] as $lines) {
            $page->text('•', $left + $T['pad'] + 4.0 * $k, self::baseline($ty, $T['lh'], $T['size'], FontBook::SANS), FontBook::SANS, $T['size'], $termsFg, ['part' => 'terms.bullet']);
            foreach ($lines as $line) {
                $page->text($line, $left + $T['pad'] + $T['indent'], self::baseline($ty, $T['lh'], $T['size'], FontBook::SANS), FontBook::SANS, $T['size'], $termsFg, ['part' => 'terms.item']);
                $ty += $T['lh'];
            }
        }
        $colX = $right - $T['qrCol'];
        $page->line($colX, $y, $colX, $y + $L['termsH'], $termsBorder, 0.75, null, 'terms.rule');
        $qy = $y + 12 * $k;
        self::qr($page, $ticket->qrPng, $colX + ($T['qrCol'] - $T['qrBox']) / 2, $qy, $T['qrBox'], 4.5 * $k, 'terms.qr');
        $capY = $qy + $T['qrBox'] + 6 * $k;
        foreach ($T['capLines'] as $line) {
            $page->textCentred($line, $colX + $T['qrCol'] / 2, self::baseline($capY, $T['capLh'], $T['capSize'], FontBook::SANS), FontBook::SANS, $T['capSize'], $termsMuted, ['part' => 'terms.caption']);
            $capY += $T['capLh'];
        }
        $page->rect($left, $y, $width, $L['termsH'], ['stroke' => $termsBorder, 'strokeWidth' => 0.75, 'radius' => 7.5 * $k, 'part' => 'terms.outline']);
        $y += $L['termsH'];

        // Footer strip: "title | date" on one centred line.
        $y += $L['gap'] + $air;
        $page->rect($left, $y, $width, $L['stripH'], isset($t['pill_bg'])
            ? ['fill' => $hex($t['pill_bg'], $primary), 'radius' => 6.0 * $k, 'part' => 'footer']
            : ['gradient' => self::axis($left, $y, $width, $L['stripH'], $gradAngle, $gradFrom, $gradTo), 'radius' => 6.0 * $k, 'part' => 'footer']);
        $stripFgText = isset($t['pill_bg']) ? TicketThemes::readableOn($hex($t['pill_bg'], $primary)) : $onGrad;
        $bar = '  |  ';
        $footSize = 11.25 * $k;
        $footRoom = $width - 21 * $k;
        $title = $pass->eventTitle;
        while ($footSize > 8.0 * $k && FontBook::width($title.$bar.$date, FontBook::SANS_BOLD, $footSize) > $footRoom) {
            $footSize -= 0.5 * $k;
        }
        if (FontBook::width($title.$bar.$date, FontBook::SANS_BOLD, $footSize) > $footRoom) {
            $title = FontBook::fit($title, FontBook::SANS_BOLD, $footSize, max(40.0, $footRoom - FontBook::width($bar.$date, FontBook::SANS_BOLD, $footSize)));
        }
        $page->textCentred($date !== '' ? $title.$bar.$date : $title, $pageW / 2, self::capLine($y + $L['stripH'] / 2, $footSize, FontBook::SANS_BOLD), FontBook::SANS_BOLD, $footSize, $stripFgText, ['part' => 'footer']);
        $y += $L['stripH'];

        // "Ticketing Partner: Tickabo", then the small theme / event line.
        $y += $L['partnerGap'] + $air;
        $partnerFg = $over($left, $y, $width, $L['partnerH'] + $L['smallGap'] + $L['smallH'], $pageFg);
        $partnerSize = 10.5 * $k;
        $lead = 'Ticketing Partner: ';
        $px = $pageW / 2 - (FontBook::width($lead, FontBook::SANS, $partnerSize) + FontBook::width('Tickabo', FontBook::SANS_BOLD, $partnerSize)) / 2;
        $base = self::baseline($y, $L['partnerH'], $partnerSize, FontBook::SANS);
        $px += $page->text($lead, $px, $base, FontBook::SANS, $partnerSize, $partnerFg, ['part' => 'partner']);
        $page->text('Tickabo', $px, $base, FontBook::SANS_BOLD, $partnerSize, $partnerFg, ['part' => 'partner']);
        $y += $L['partnerH'] + $L['smallGap'] + $air;
        $smallSize = 8.25 * $k;
        $page->textCentred(FontBook::fit($small, FontBook::SANS, $smallSize, $width), $pageW / 2, self::baseline($y, $L['smallH'], $smallSize, FontBook::SANS), FontBook::SANS, $smallSize, $partnerFg,
            ['opacity' => 0.75, 'part' => 'small']);

        // A label in the top margin, outside the ticket's own layout (so a preview and the real page of the
        // same data are the same drawing): the preview marker, or why this ticket cannot be used.
        $label = $ticket->notice ?? ($pass->preview ? self::PREVIEW_LABEL : null);
        if ($label !== null && $label !== '') {
            $size = 7.5;
            $label = FontBook::fit($label, FontBook::SANS_BOLD, $size, $width - 24);
            $w = FontBook::width($label, FontBook::SANS_BOLD, $size) + 20;
            $h = 15.0;
            $ly = ($m - $h) / 2;
            $page->rect($pageW / 2 - $w / 2, $ly, $w, $h, ['fill' => '#FEF3C7', 'radius' => $h / 2, 'part' => 'label']);
            $page->textCentred($label, $pageW / 2, self::capLine($ly + $h / 2, $size, FontBook::SANS_BOLD), FontBook::SANS_BOLD, $size, '#78350F', ['part' => 'label']);
        }

        return $page;
    }

    /**
     * The header lines for a density: the title (wrapped; set smaller before it takes a third line), then
     * season / tagline / "with" + artists when the pass carries them, then the date pill. Each line has its
     * face, size, line height and the gap above it; `height` is the block's total.
     *
     * @return array{lines: list<array<string, mixed>>, height: float}
     */
    private static function headerBlock(EntryPass $pass, string $titleFace, float $titleSize, float $k, float $room): array
    {
        $lines = [];
        // One line if a slightly smaller title manages it, else two, else three at the smallest size; a
        // title too long even for that ends in an ellipsis.
        $size = $titleSize;
        $titleLines = [];
        foreach ([[1, 1.0], [1, 0.92], [1, 0.84], [2, 1.0], [2, 0.92], [2, 0.84], [2, 0.76], [3, 0.76], [3, 0.7]] as [$most, $step]) {
            $size = $titleSize * $step;
            $titleLines = FontBook::wrap($pass->eventTitle, $titleFace, $size, $room);
            if (count($titleLines) <= $most) {
                break;
            }
        }
        if (count($titleLines) > 3) {
            $titleLines = [$titleLines[0], $titleLines[1], FontBook::fit(implode(' ', array_slice($titleLines, 2)), $titleFace, $size, $room)];
        }
        foreach ($titleLines as $line) {
            $lines[] = ['kind' => 'title', 'text' => $line, 'face' => $titleFace, 'size' => $size, 'lh' => $size * 1.15, 'gap' => 0.0, 'spacing' => 0.0, 'opacity' => 1.0];
        }
        if ($pass->season !== null && $pass->season !== '') {
            $lines[] = ['kind' => 'season', 'text' => FontBook::fit(mb_strtoupper($pass->season), FontBook::SANS, 9.0 * $k, $room, 3.75 * $k), 'face' => FontBook::SANS,
                'size' => 9.0 * $k, 'lh' => 10.4 * $k, 'gap' => 4.5 * $k, 'spacing' => 3.75 * $k, 'opacity' => 1.0];
        }
        if ($pass->tagline !== null && $pass->tagline !== '') {
            $lines[] = ['kind' => 'tagline', 'text' => FontBook::fit($pass->tagline, FontBook::SERIF, 11.25 * $k, $room), 'face' => FontBook::SERIF,
                'size' => 11.25 * $k, 'lh' => 13.0 * $k, 'gap' => 4.5 * $k, 'spacing' => 0.0, 'opacity' => 1.0];
        }
        if ($pass->artists !== null && $pass->artists !== '') {
            $lines[] = ['kind' => 'with', 'text' => 'with', 'face' => FontBook::SANS, 'size' => 9.0 * $k, 'lh' => 10.4 * $k, 'gap' => 3.0 * $k, 'spacing' => 0.0, 'opacity' => 0.85];
            $lines[] = ['kind' => 'artists', 'text' => FontBook::fit($pass->artists, FontBook::SERIF_ITALIC, 11.25 * $k, $room), 'face' => FontBook::SERIF_ITALIC,
                'size' => 11.25 * $k, 'lh' => 13.0 * $k, 'gap' => 0.0, 'spacing' => 0.0, 'opacity' => 1.0];
        }
        if ($pass->datePill !== '') {
            $lines[] = ['kind' => 'pill', 'text' => $pass->datePill, 'face' => FontBook::SANS_BOLD, 'size' => 9.0 * $k, 'lh' => 18.6 * $k, 'gap' => 7.5 * $k, 'spacing' => 0.75 * $k, 'opacity' => 1.0];
        }
        $height = 0.0;
        foreach ($lines as $line) {
            $height += $line['gap'] + $line['lh'];
        }

        return ['lines' => $lines, 'height' => $height];
    }

    /**
     * The fixed density for a sheet with $available points of height between its margins: DENSITY on A4
     * (and on A3, which is A4 enlarged); a taller sheet (Legal) is set a little larger, in proportion to
     * the square root of the extra height, so its extra room is shared between type and air.
     */
    private static function density(float $available): float
    {
        $a4 = PdfDocument::A4_HEIGHT - 2 * self::MARGIN;

        return max(self::DENSITY, min(self::DENSITY * 1.1, self::DENSITY * sqrt($available / $a4)));
    }

    /**
     * The layout at the largest density in [$lo, $hi] that still fits $available, found by bisection; null
     * when even the smallest does not fit. With $byDensity false the density stays at $lo and the TERMS
     * scale is searched instead, between $termsMin and 1.
     *
     * @param  callable(float, float): array<string, mixed>  $measure
     * @return array<string, mixed>|null
     */
    private static function densest(callable $measure, float $lo, float $hi, float $terms, float $available, bool $byDensity, float $termsMin = 1.0): ?array
    {
        [$a, $b] = $byDensity ? [$lo, $hi] : [$termsMin, 1.0];
        $at = fn (float $v): array => $byDensity ? $measure($v, $terms) : $measure($lo, $v);
        $best = $at($a);
        if ($best['total'] > $available) {
            return null;
        }
        $top = $at($b);
        if ($top['total'] <= $available) {
            return $top;
        }
        for ($i = 0; $i < 14; $i++) {
            $midpoint = ($a + $b) / 2;
            $try = $at($midpoint);
            if ($try['total'] <= $available) {
                $best = $try;
                $a = $midpoint;
            } else {
                $b = $midpoint;
            }
        }

        return $best;
    }

    /**
     * The size a grid value is set at: the grid's own, or a step smaller when that makes it fit one line.
     *
     * @return array{0: float, 1: bool} the size, and whether the value fits on one line at it
     */
    private static function valueSize(string $text, string $face, float $base, float $width): array
    {
        $size = $base;
        foreach ([1.0, 0.92, 0.85] as $step) {
            $size = $base * $step;
            if (FontBook::width($text, $face, $size) <= $width) {
                return [$size, true];
            }
        }

        return [$size, false];
    }

    /** $text wrapped to at most $max lines; what does not fit is cut with an ellipsis, never dropped silently. @return list<string> */
    private static function lines(string $text, string $face, float $size, float $width, int $max): array
    {
        $lines = FontBook::wrap($text, $face, $size, $width);
        if (count($lines) > $max) {
            $lines = [...array_slice($lines, 0, $max - 1), FontBook::fit(implode(' ', array_slice($lines, $max - 1)), $face, $size, $width)];
        }

        return $lines;
    }

    /**
     * A QR on its white box (the box keeps a margin around the image's own quiet zone, so the code is never
     * covered or recoloured). A ticket that can no longer be used has no QR: the box says so instead.
     */
    private static function qr(TicketPage $page, ?string $png, float $x, float $y, float $box, float $pad, string $part): void
    {
        $page->rect($x, $y, $box, $box, ['fill' => '#FFFFFF', 'stroke' => '#E5E7EB', 'strokeWidth' => 0.75, 'part' => $part.'.box']);
        if ($png !== null) {
            $page->image($png, $x + $pad, $y + $pad, $box - 2 * $pad, $box - 2 * $pad, 'qr');

            return;
        }
        $size = max(4.0, $box / 9);
        $page->textCentred('NO QR', $x + $box / 2, self::capLine($y + $box / 2, $size, FontBook::SANS_BOLD), FontBook::SANS_BOLD, $size, '#6B7280', ['part' => $part.'.none']);
    }

    /** Decorative bars from the ticket code (the QR is what admits anyone): the same rule the preview always used. */
    private static function barcode(TicketPage $page, string $code, float $x, float $y, float $w, float $h): void
    {
        $unit = $w / 56;
        $chars = str_split($code !== '' ? $code : 'X');
        $cursor = 0;
        for ($i = 0; $i < 64; $i++) {
            $c = ord($chars[$i % count($chars)]);
            $bar = 1 + ($c % 3);
            if ($cursor + $bar > 56) {
                break;
            }
            $page->rect($x + $cursor * $unit, $y, $bar * $unit, $h, ['fill' => '#000000', 'part' => 'stub.barcode.bar']);
            $cursor += $bar + 1 + (($c >> 2) % 2);
        }
    }

    /**
     * The start and end of a CSS linear-gradient($angle deg, $from, $to) across a box: the gradient line
     * runs through the box's centre and is long enough to reach its corners.
     *
     * @return array{x1: float, y1: float, x2: float, y2: float, from: string, to: string}
     */
    private static function axis(float $x, float $y, float $w, float $h, float $angle, string $from, string $to): array
    {
        $a = deg2rad($angle);
        $dx = sin($a);
        $dy = -cos($a);
        $half = (abs($w * $dx) + abs($h * $dy)) / 2;
        $cx = $x + $w / 2;
        $cy = $y + $h / 2;

        return ['x1' => $cx - $dx * $half, 'y1' => $cy - $dy * $half, 'x2' => $cx + $dx * $half, 'y2' => $cy + $dy * $half, 'from' => $from, 'to' => $to];
    }

    /** Baseline of a line of $size text set in a line box that starts at $top and is $lh tall (as CSS places it). */
    private static function baseline(float $top, float $lh, float $size, string $face): float
    {
        $font = FontBook::font($face);
        $ascent = $font->ascent / $font->unitsPerEm * $size;
        $descent = -$font->descent / $font->unitsPerEm * $size;

        return $top + ($lh - $ascent - $descent) / 2 + $ascent;
    }

    /** Baseline that centres the capitals of $size text on $middle (labels inside pills and strips). */
    private static function capLine(float $middle, float $size, string $face): float
    {
        return $middle + self::cap($face) * $size / 2;
    }

    /** Cap height of a face as a fraction of the font size. */
    private static function cap(string $face): float
    {
        $font = FontBook::font($face);

        return $font->capHeight / $font->unitsPerEm;
    }

    /** Height / width of a PNG, or null when it cannot be read. */
    private static function aspect(string $png): ?float
    {
        $size = @getimagesizefromstring($png);

        return $size === false || $size[0] <= 0 || $size[1] <= 0 ? null : $size[1] / $size[0];
    }

    private static function mix(string $a, string $b): string
    {
        $ca = array_map(hexdec(...), str_split(ltrim($a, '#'), 2));
        $cb = array_map(hexdec(...), str_split(ltrim($b, '#'), 2));

        return sprintf('#%02X%02X%02X', (int) round(($ca[0] + $cb[0]) / 2), (int) round(($ca[1] + $cb[1]) / 2), (int) round(($ca[2] + $cb[2]) / 2));
    }

    /** WCAG relative luminance of #RRGGBB. */
    private static function luminance(string $hex): float
    {
        $c = array_map(fn ($h) => hexdec($h) / 255, str_split(ltrim($hex, '#'), 2));
        $c = array_map(fn ($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);

        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }
}
