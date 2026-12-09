{{--
  OD-031 (Task 15) + OD-042 (Fix 2, revised 2026-11-28): one ticket in its event's theme.
  The 5 built-in themes are 5 DISTINCT full layouts (owner clarification: "ei type e just info gula
  bosbee" — the exact design, only the info is placed in it), 1:1 with the 5 design images:
    purple-stub  stub header (perforated stub + QR + barcode + ADMIT ONE strip), dark page, light grid
    purple-full  banner header (no stub), light page, dark grid
    maroon-gold  stub header, dark page, dark grid, gold accents
    red-black    stub header, dark page, dark grid, gold ADMIT ONE strip
    white-red    stub header, light page, light grid
  Self-contained (inline styles, tables, embedded images) so the account view and the ticket email
  (Task 10) render the same thing. FULL-WIDTH RULE (FINAL A4 TICKET SPEC + layered-sample v7
  warning): the ticket is laid out at FULL WIDTH (~190 mm usable, 10 mm margins) and NEVER
  height-shrunk to fit the sheet (no transform/zoom/scale anywhere); height is fitted by
  compacting header/terms/padding instead. Compact steps (v7 audit 2026-11-28 ~09:22 +06,
  verified in the sample): compact-1 tightens the header + Terms padding and title; compact-2
  tightens the info cells, Terms, QR and footer — the stub wraps to two columns — and width
  NEVER narrows (the ticket stays pinned at width:100%). The stepped compaction in the PDF is
  the Phase 4 renderer's job; this view pins the width and compacts the padding (step 1).
  The real-PDF single-page check belongs to the real build (Phase 4 renderer + acceptance
  tests), not to this preview. Rules: the QR sits on its own white box with a 4-module quiet zone
  and is never covered or recoloured. The T&Cs are the fixed 10 bullets from the designs, identical in
  every theme. Slots the HTML view cannot fill yet (no such data on the ticket): Gate and gate-open time
  — the PDF entry pass (Fix 1, Phase 4) places those from the gate/order data it has; see OD-042.
--}}
@php
    $t = $theme;
    $layout = $t['layout']; // stub | banner
    $g = $t['class_gradient'] ?? null;
    $grad = $g ? $g['css'] : $t['primary'];
    $onGrad = $g ? $g['on_gradient'] : $t['on_primary'];
    $pageBg = $t['page_bg']; $pageFg = $t['text_color_resolved'] ?? $t['page_fg'];
    $darkPage = $t['page'] === 'dark';
    $gridDark = $t['grid'] === 'dark';
    $termsDark = $t['terms'] === 'dark';
    // Detail-grid cards: light = white card + dark text; dark = theme-coloured card + light text.
    // Phase 6 (Custom Theme builder): a custom theme may carry its own box / border / pill colours; the
    // text on each box is always the readable colour for that box (contrast guard). Built-in themes
    // carry none of these keys, so they render exactly as before.
    $gridBg = $t['grid_bg'] ?? ($gridDark ? $t['primary'] : '#FFFFFF');
    // Layered Ticket demo: a custom theme's hand-picked info-box text (card_ink, contrast-guarded in
    // resolve()) wins; otherwise the readable colour for the box, as before.
    $gridFg = $t['card_ink'] ?? (isset($t['grid_bg']) ? \App\Modules\Tickets\Themes\TicketThemes::readableOn($t['grid_bg']) : ($gridDark ? $t['on_primary'] : '#111827'));
    $gridMuted = isset($t['grid_bg']) ? $gridFg : ($gridDark ? $t['on_primary'] : '#4B5563');
    $gridBorder = $t['border'] ?? ($gridDark ? $t['accent'] : '#E5E7EB');
    // Terms panel: dark = theme-coloured panel; light = white panel.
    $termsBg = $t['terms_bg'] ?? ($termsDark ? $t['primary'] : '#FFFFFF');
    // Layered Ticket demo: a custom theme's hand-picked terms text (terms_ink, contrast-guarded in
    // resolve()) wins; otherwise the readable colour for the box, as before.
    $termsFg = $t['terms_ink'] ?? (isset($t['terms_bg']) ? \App\Modules\Tickets\Themes\TicketThemes::readableOn($t['terms_bg']) : ($termsDark ? $t['on_primary'] : '#111827'));
    $termsMuted = isset($t['terms_bg']) ? $termsFg : ($termsDark ? $t['on_primary'] : '#4B5563');
    $termsBorder = $t['border'] ?? ($termsDark ? $t['accent'] : '#E5E7EB');
    $titleStyle = $t['title'] === 'sans-bold'
        ? "font-family:Arial,Helvetica,sans-serif;font-weight:900;"
        : "font-family:Georgia,'Times New Roman',serif;font-style:italic;font-weight:bold;";
    $pillStyle = $t['pill'] === 'solid'
        ? (isset($t['pill_bg']) ? "background:{$t['pill_bg']};color:" . \App\Modules\Tickets\Themes\TicketThemes::readableOn($t['pill_bg']) . ';' : "background:{$t['primary']};color:{$t['on_primary']};")
        : "background:transparent;color:" . ($darkPage ? $t['accent'] : $t['primary']) . ";border:2px solid " . ($darkPage ? $t['accent'] : $t['primary']) . ";";
    // The class pill label: the Studio preview may carry a preview-only label (class_label) that
    // replaces the category name on the pill — a real ticket never has one.
    $classLabel = strtoupper($ticket['class_label'] ?? $t['class'] ?? $ticket['ticket_type']);
    $holderLine = $ticket['holder'] . (!empty($ticket['phone']) ? ' · ' . $ticket['phone'] : '');
    // FINAL A4 TICKET SPEC (owner 2026-11-28 ~09:10 +06, authoritative): layer 1 is the full-page
    // background image — it covers the ENTIRE page, never a narrow container in the middle, never
    // covered by a solid panel. The ticket table spans the usable width (~190 mm on A4: 210 mm
    // minus 10 mm margins each side ≈ 720 px). Layer 2 is the glass veil: a translucent white
    // fill at the chosen opacity (never backdrop-filter — the PDF renderer cannot do it). When a
    // background is set the header cell and the stub cell go transparent — the header artwork
    // (layer 3) sits on the background, it does not hide it behind a purple panel. Without a
    // background the solid theme look is unchanged (fallback).
    $hasBg = !empty($background);
    $glassOpacity = max(0, min(100, (int) ($t['glass_opacity'] ?? 12)));
    $glass = number_format($glassOpacity / 100, 2);
    $bgFit = $t['background_fit'] ?? 'cover';
    $bgPos = $t['background_position'] ?? 'center';
    $headerPos = $t['header_position'] ?? 'center';
    // Layered Ticket demo Image fitting: Crop = cover, Fit = contain, Stretch fills the page exactly
    // (background-size 100% 100%) and the header image with object-fit fill.
    $bodyBg = $hasBg ? 'url("' . $background . '") ' . $bgPos . ' / ' . ($bgFit === 'contain' ? 'contain' : ($bgFit === 'stretch' ? '100% 100%' : 'cover')) . ' no-repeat' : $pageBg;
    $headerFit = $bgFit === 'stretch' ? 'fill' : 'cover';
    // Layered Ticket demo: a custom theme's hand-picked header-box background (head_bg) wins when
    // there is no full-page background; with a background the header stays transparent (layer 3).
    $headerBg = $hasBg ? 'transparent' : ($t['head_bg'] ?? $grad);
    // Header-text tone (demo: Text tone Auto / light / dark): an explicit light/dark tone uses the
    // banner-aware header text colour; Auto keeps the gradient-derived colour as before.
    $headerFg = in_array($t['display_options']['header_text_tone'] ?? 'auto', ['light', 'dark'], true) ? ($t['text_color_on_header'] ?? $onGrad) : $onGrad;
    $stubBg = $hasBg ? 'transparent' : $t['page_bg'];
    // The glass veil is a stored design value, so it always renders on the ticket table (layer 2
    // over the page, with or without a background image) — a saved glass level survives in the
    // preview exactly as stored, not only when a background happens to be set.
    $glassStyle = "background:rgba(255,255,255,{$glass});";
    // Phase 6 contrast guard: over a background, page text follows the measured background (never
    // black on a dark background or white on a light one).
    if ($hasBg && !empty($onBackground)) { $pageFg = $onBackground; }
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ $ticket['event_title'] }} · {{ $ticket['code'] }}</title>
{{-- True paper size (OD-042, owner rule 2026-11-28): the ticket page canvas IS an A4 / Legal /
     A3 page with correct proportions, not an arbitrary size — the picker selector sizes it. --}}
<style>
@page { size: {{ $t['page_size'] ?? 'A4' }}; margin: 0 10mm; }
{{-- Whole-page rule (owner bug 2026-11-28): the print preview must show the WHOLE page —
     nothing cut off at the bottom, at any page size. No fixed heights, no clipping anywhere;
     rows never split across a page break, so a break — if one is needed — falls between
     sections, never through one. Side margins (owner follow-up 2026-11-28): the page is
     widened towards the sides — 10mm of side space on the sheet, top/bottom kept at 0 so
     the whole page still fits. The ticket table itself spans the usable width (max-width 720px ~ 190 mm). --}}
@media print {
  body { padding: 0 !important; }
  tr { page-break-inside: avoid; }
}
</style>
</head>
<body style="margin:0;padding:0;background:{{ $bodyBg }};background-color:{{ $pageBg }};font-family:Arial,Helvetica,sans-serif;color:{{ $pageFg }};">
<table role="presentation" data-theme="{{ $t['key'] }}" data-layout="{{ $layout }}" data-class="{{ $t['class'] ?? $ticket['ticket_type'] }}" cellpadding="0" cellspacing="0" width="100%" style="max-width:720px;margin:0 auto;border-collapse:separate;{{ $glassStyle }}">
    {{-- Header: stub (art + title left, perforated QR + ADMIT ONE strip right) or banner (full-width). --}}
    @if ($layout === 'stub')
    <tr>
        <td style="padding:0;border:1px solid {{ $t['accent'] }};border-radius:12px 0 0 12px;background:{{ $headerBg }};color:{{ $headerFg }};">
            @if ($banner)
            <img src="{{ $banner }}" alt="" width="480" style="display:block;width:100%;max-height:180px;object-fit:{{ $headerFit }};object-position:{{ $headerPos }};border:0;border-radius:12px 0 0 0;">
            @endif
            <div style="padding:14px 20px;">
                <div style="{{ $titleStyle }}font-size:30px;line-height:1.15;">{{ $ticket['event_title'] }}</div>
                <div style="font-size:13px;letter-spacing:2px;text-transform:uppercase;margin-top:8px;opacity:0.9;">{{ $ticket['starts_at'] }}</div>
            </div>
        </td>
        <td width="118" valign="top" style="width:118px;padding:0;border:1px solid {{ $t['accent'] }};border-left:3px dashed {{ $t['accent'] }};border-radius:0 12px 12px 0;background:{{ $stubBg }};color:{{ $pageFg }};">
            <table role="presentation" cellpadding="0" cellspacing="0" width="100%">
                <tr><td style="padding:10px 8px 0;text-align:center;">
                    @if ($qr)
                    <span style="display:inline-block;background:#FFFFFF;padding:4px;border:1px solid #E5E7EB;">{!! str_replace('width="240" height="240"', 'width="72" height="72"', $qr['markup']) !!}</span>
                    @endif
                </td></tr>
                <tr><td style="padding:8px 0 10px;background:{{ $t['strip_css'] }};color:{{ $t['strip_fg'] }};text-align:center;">
                    <div style="writing-mode:vertical-rl;font-size:16px;font-weight:bold;letter-spacing:4px;margin:0 auto;">ADMIT ONE</div>
                </td></tr>
            </table>
        </td>
    </tr>
    @else
    <tr><td style="padding:0;border:1px solid {{ $t['accent'] }};border-radius:12px;background:{{ $headerBg }};color:{{ $headerFg }};">
        @if ($banner)
        <img src="{{ $banner }}" alt="" width="640" style="display:block;width:100%;max-height:180px;object-fit:{{ $headerFit }};object-position:{{ $headerPos }};border:0;border-radius:12px 12px 0 0;">
        @endif
        <div style="padding:16px 20px;text-align:center;">
            <div style="{{ $titleStyle }}font-size:32px;line-height:1.15;">{{ $ticket['event_title'] }}</div>
            <div style="font-size:13px;letter-spacing:2px;text-transform:uppercase;margin-top:8px;opacity:0.9;">{{ $ticket['starts_at'] }}</div>
        </div>
    </td></tr>
    @endif
    {{-- Class pill: "{CLASS} - ENTRY PASS". --}}
    <tr><td colspan="2" style="padding:10px 0 2px;text-align:center;">
        <span style="display:inline-block;padding:8px 22px;border-radius:999px;font-size:14px;font-weight:bold;letter-spacing:1px;{{ $pillStyle }}">{{ $classLabel }} - ENTRY PASS</span>
    </td></tr>
    {{-- Detail grid: Ticket ID / Date & Venue / Order ID / Venue / Name + phone / Price. --}}
    <tr><td colspan="2" style="padding:10px 0 0;">
        <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border:1px solid {{ $gridBorder }};border-radius:10px;border-collapse:separate;overflow:hidden;background:{{ $gridBg }};color:{{ $gridFg }};">
            <tr>
                <td width="50%" style="padding:10px 14px;border-bottom:1px solid {{ $gridBorder }};border-right:1px solid {{ $gridBorder }};"><div style="font-size:11px;letter-spacing:1px;color:{{ $gridMuted }};">TICKET ID</div><div style="font-size:16px;font-weight:bold;font-family:'Courier New',monospace;">{{ $ticket['code'] }}</div></td>
                <td width="50%" style="padding:10px 14px;border-bottom:1px solid {{ $gridBorder }};"><div style="font-size:11px;letter-spacing:1px;color:{{ $gridMuted }};">DATE &amp; VENUE</div><div style="font-size:16px;font-weight:bold;">{{ $ticket['starts_at'] }}</div></td>
            </tr>
            <tr>
                <td style="padding:10px 14px;border-bottom:1px solid {{ $gridBorder }};border-right:1px solid {{ $gridBorder }};"><div style="font-size:11px;letter-spacing:1px;color:{{ $gridMuted }};">ORDER ID</div><div style="font-size:16px;font-weight:bold;font-family:'Courier New',monospace;">{{ $ticket['order_code'] }}</div></td>
                <td style="padding:10px 14px;border-bottom:1px solid {{ $gridBorder }};"><div style="font-size:11px;letter-spacing:1px;color:{{ $gridMuted }};">VENUE</div><div style="font-size:16px;font-weight:bold;">{{ $ticket['venue'] ?: '—' }}</div></td>
            </tr>
            <tr>
                <td style="padding:10px 14px;border-right:1px solid {{ $gridBorder }};"><div style="font-size:11px;letter-spacing:1px;color:{{ $gridMuted }};">NAME</div><div style="font-size:16px;font-weight:bold;">{{ $holderLine }}</div></td>
                <td style="padding:10px 14px;"><div style="font-size:11px;letter-spacing:1px;color:{{ $gridMuted }};">PRICE</div><div style="font-size:16px;font-weight:bold;">{{ $ticket['price'] }}</div></td>
            </tr>
        </table>
    </td></tr>
    @if ($ticket['notice'])
    <tr><td colspan="2" style="padding:10px 0 0;"><div style="padding:10px 12px;background:#FEF3C7;color:#78350F;border-radius:6px;font-weight:bold;">{{ $ticket['notice'] }}</div></td></tr>
    @endif
    <tr><td colspan="2" style="padding:10px 0 0;font-size:12px;color:{{ $pageFg }};">The entry pass is not transferable and not for sale. The organizers are not liable in any way for any unauthorized and unethical purchase/sale or transfer of the pass by a third party.</td></tr>
    {{-- Terms & Conditions + QR panel (the fixed 10 bullets from the designs). --}}
    <tr><td colspan="2" style="padding:10px 0 0;">
        <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border:1px solid {{ $termsBorder }};border-radius:10px;border-collapse:separate;overflow:hidden;background:{{ $termsBg }};color:{{ $termsFg }};">
            <tr>
                <td valign="top" style="padding:12px;">
                    <div style="font-size:16px;font-weight:bold;color:{{ $t['accent'] }};margin-bottom:8px;">Terms &amp; Conditions</div>
                    <ul style="margin:0;padding-left:18px;font-size:13px;line-height:1.55;color:{{ $termsFg }};">
                        {{-- Phase 6: the event's own terms when an admin has set them (admin-only edit), else the standard ten. --}}
                        @if (!empty($ticket['terms']))
                        @foreach ($ticket['terms'] as $term)
                        <li>{{ $term }}</li>
                        @endforeach
                        @else
                        <li>One ticket admits one person only.</li>
                        <li>Age limit: 16+. Valid ticket and photo ID required.</li>
                        <li>Tickets are non-transferable, non-refundable &amp; non-resalable.</li>
                        <li>Weapons, alcohol, drugs, tobacco/vapes, outside food &amp; drinks are prohibited.</li>
                        <li>Bags, power banks, chargers &amp; Bluetooth speakers are not allowed.</li>
                        <li>Security checks may be conducted at entry.</li>
                        <li>No refund unless the event is cancelled.</li>
                        <li>Management reserves the right to refuse entry or remove anyone causing disturbance or posing a security risk.</li>
                        <li>CCTV, photography and videography will be in operation at the venue.</li>
                        <li>Tickabo is responsible only for ticketing services. All event-related matters, including event management and decisions, are the responsibility of the Event Management Company.</li>
                        @endif
                    </ul>
                </td>
                @if ($qr)
                <td width="180" valign="top" style="width:180px;padding:16px;text-align:center;border-left:1px solid {{ $termsBorder }};">
                    <span style="display:inline-block;background:#FFFFFF;padding:6px;border:1px solid #E5E7EB;">{!! str_replace('width="240" height="240"', 'width="140" height="140"', $qr['markup']) !!}</span>
                    <div style="font-size:12px;color:{{ $termsMuted }};margin-top:8px;">Show this QR at the gate. Do not share it.</div>
                </td>
                @endif
            </tr>
        </table>
    </td></tr>
    {{-- Footer strip + Ticketing Partner line. --}}
    <tr><td colspan="2" style="padding:10px 0 0;">
        <div style="padding:10px 14px;border-radius:8px;background:{{ $grad }};color:{{ $onGrad }};text-align:center;font-size:15px;font-weight:bold;">{{ $ticket['event_title'] }} &nbsp;|&nbsp; {{ $ticket['starts_at'] }}</div>
        <div style="text-align:center;font-size:14px;margin-top:12px;color:{{ $pageFg }};">Ticketing Partner: <b>Tickabo</b></div>
        <div style="text-align:center;font-size:11px;margin-top:8px;color:{{ $pageFg }};opacity:0.75;">{{ $t['name'] }} theme · {{ $ticket['event_code'] }} · Valid once. Screenshots work, but whoever shows it first gets in.</div>
    </td></tr>
</table>
</body>
</html>
