<?php

/*
 * Design Track Phase 1, Step 1 — design tokens (tokens.md / tokens.css).
 *
 * The platform-wide tokens: brand + semantic colours, typography, spacing,
 * radii, shadows, glass, the text-colour contrast model and the A4 ticket
 * geometry (FINAL A4 SPEC, owner 2026-11-28 ~09:10 +06, authoritative).
 * Tagline: "Discover. Book. Experience."
 *
 * Deliberately NOT duplicated here:
 *  - the 5 theme palettes (primary / accent / page_bg) — the merged picker
 *    catalogue in config/ticket_themes.php is the single source of truth
 *    (tokens.md §2–§3); DesignTokens::theme() reads it.
 *  - the designer asset specs (300 DPI) — already in
 *    config/ticket_themes.php `asset_specs` (tokens.md §9);
 *    DesignTokens::assetSpecs() reads them.
 *  - per-class gradients — set by TicketThemes::gradientForClass() (OD-042);
 *    this spec fixes the rule (same family, distinct per class), not the hexes.
 *
 * The CSS copy lives in public/css/design-tokens.css (:root custom
 * properties, same values). DesignTokensTest asserts the two agree.
 */

return [

    'tagline' => 'Discover. Book. Experience.',

    // Brand colours (tokens.md §1). The accent replaces the old green accent.
    'brand' => [
        'primary' => '#101828',     // primary text, headings, black CTA
        'accent' => '#6941C6',      // brand accent
        'accent_soft' => '#F4F3FF', // accent-tinted surface (chips, selected states)
        'background' => '#F8FAFC',  // app background
        'surface' => '#FFFFFF',     // cards, panels, ticket surface (web view)
        'border' => '#E4E7EC',      // hairline borders
        'text_muted' => '#667085',  // secondary text
    ],

    // Semantic colours (tokens.md §1). Unchanged — never re-tinted purple.
    'semantic' => [
        'success' => '#067647', // success / QR verified
        'error' => '#B42318',   // error / QR rejected
        'warning' => '#B54708', // warning
    ],

    // Typography (tokens.md §4). Inter is the English font, Hind Siliguri the
    // Bengali font (also the embedded PDF font). Sizes in px.
    'typography' => [
        'sans' => "'Inter', system-ui, sans-serif",
        'bengali' => "'Hind Siliguri', 'Inter', sans-serif",
        'sizes' => [
            'title' => 20,   // "<TIER> - ENTRY PASS - N of M", 700 / tight
            'heading' => 16, // section heading, 700
            'body' => 14,    // detail values, 600
            'label' => 13,   // detail labels, 500, muted
            'tc' => 11,      // T&C bullets, 400, line-height 1.5
            'footer' => 10,  // footer / partner line, 500
        ],
    ],

    // Spacing, radii, shadows (tokens.md §5). Spacing in px.
    'spacing' => [4, 8, 12, 16, 24, 32, 48],
    'radii' => [
        'sm' => 6,
        'md' => 10,
        'lg' => 16,
    ],
    'shadows' => [
        'card' => '0 1px 3px rgba(16, 24, 40, .08)',
        'elevated' => '0 8px 24px rgba(16, 24, 40, .12)',
    ],
    'focus_ring' => '0 0 0 3px #F4F3FF',

    // Glassmorphism (tokens.md §7): the frosted-glass layer over the single
    // background, VERY low opacity so the background shows through. Default
    // 0.12; the Studio slider runs 0–0.30. The PDF renderer simulates this
    // with translucent fills (no backdrop-filter in PdfDocument).
    'glass' => [
        'opacity' => 0.12,
        'min' => 0.0,
        'max' => 0.30,
    ],

    // Text-colour resolution model (tokens.md §8). Header text resolves on the
    // class-gradient midpoint; body text on the page surface — never on the
    // banner average. The guard flips the colour when it would match the
    // background; a resolved colour must hold WCAG 4.5:1 at every sampled
    // position of the text zone, never just at the midpoint.
    'contrast' => [
        'minimum' => 4.5,            // WCAG minimum ratio
        'gradient_samples' => 11,    // samples along a class gradient (t = 0..1)
        'scrim_alpha_step' => 0.05,  // smallest alpha step searched
        'scrim_alpha_max' => 0.90,   // cap — above this, narrow the art or pick the other colour
        'stub_strip_overlay' => 0.10, // stub ADMIT ONE strip sits on 10% white
    ],

    // A4 ticket geometry (tokens.md §6, FINAL A4 SPEC). Page 210x297 mm,
    // 10 mm margins each side, ~190 mm usable content width. NO narrow ticket
    // container in the middle of a wide page; NO height shrink — lay out at
    // full width and fit height by compacting the inner layout instead.
    'a4' => [
        'width_mm' => 210,
        'height_mm' => 297,
        'margin_mm' => 10,          // 28.35 pt
        'content_width_mm' => 190,  // ~538.6 pt, ~718 px @ 96 dpi
        'header_slot_ratio' => 2.5, // header artwork 1400x560
        'footer_slot_ratio' => 14,  // footer artwork 1400x100
    ],
];
