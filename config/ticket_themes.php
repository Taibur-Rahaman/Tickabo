<?php

/*
 * OD-031 (Task 15) + OD-042 (Fix 2, revised 2026-11-28 — owner clarification):
 * the 5 built-in ticket themes are 5 DISTINCT full layouts, 1:1 with the 5 design images the owner sent
 * ("ei type e just info gula bosbee" — the ticket uses the exact layout, only the info is placed in it).
 * They are NOT gradient swaps of one layout. What differs per theme:
 *   layout  stub   — perforated stub header: art + title on the left, QR + ticket no. + barcode + a
 *                      vertical ADMIT ONE strip on the right (4 of the 5 designs)
 *           banner — full-width header banner, no stub, no ADMIT ONE (Purple Full-Page only)
 *   page    dark | light — the page background (dark: purple / maroon / red-black; light: white)
 *   grid    light | dark — the detail-grid cards (light: white cards, dark text; dark: theme-coloured cards)
 *   terms   dark | light — the Terms & Conditions panel
 *   title   serif-italic | sans-bold — the event title style (White & Red is bold sans, the rest italic serif)
 *   pill    outline | solid — the "{CLASS} - ENTRY PASS" pill
 *   strip   ADMIT ONE strip gradient (stub themes only) + its text colour
 * The per-class gradients (OD-042) still ride on top: each class (General / VIP / VVIP / Premium /
 * Early Bird) gets its own gradient inside the theme's palette — same family, different blend + angle.
 * Brief I: one renderer reads the resolved theme (TicketThemes::forEvent($event, $class)) — the ticket
 * template App\Modules\Tickets\Render\TicketPageComposer, which the Studio preview, the on-screen ticket
 * and the PDF entry pass all draw through.
 * Design sources (~/workspace/user/media_library/image/):
 *   purple-stub  image-355eb1d5.png  Purple Stub (dark purple, stub, ADMIT ONE, light grid)
 *   purple-full  image-cd48a35d.png  Purple Full-Page (white page, banner header, dark grid)
 *   maroon-gold  image-a0ca96b5.png  Maroon & Gold (dark maroon, stub, gold, dark grid)
 *   red-black    image.jpg            Red & Black (black/red, stub, gold strip, dark grid)
 *   white-red    image-14d386d9.jpg   White & Red (white page, stub, red strip, light grid)
 * Events saved with a pre-revision key (minimal / concert / conference / wedding / sports / festival)
 * resolve to the default — a removed key never breaks a ticket.
 * Adding a theme = adding an entry here. Keys: lowercase letters, digits, dashes.
 */
return [
    'default' => 'purple-full',

    'themes' => [
        'purple-stub' => [
            'name' => 'Purple Stub', 'layout' => 'stub', 'page' => 'dark', 'page_bg' => '#1E0A38',
            'grid' => 'light', 'terms' => 'dark',
            'primary' => '#7C3AED', 'accent' => '#A855F7',
            'strip_from' => '#2563EB', 'strip_to' => '#9333EA', 'strip_fg' => '#FFFFFF',
            'title' => 'serif-italic', 'pill' => 'outline',
        ],
        'purple-full' => [
            'name' => 'Purple Full-Page', 'layout' => 'banner', 'page' => 'light', 'page_bg' => '#FFFFFF',
            'grid' => 'dark', 'terms' => 'dark',
            'primary' => '#4C1D95', 'accent' => '#A855F7',
            'strip_from' => '#4C1D95', 'strip_to' => '#7C3AED', 'strip_fg' => '#FFFFFF',
            'title' => 'serif-italic', 'pill' => 'solid',
        ],
        'maroon-gold' => [
            'name' => 'Maroon & Gold', 'layout' => 'stub', 'page' => 'dark', 'page_bg' => '#120608',
            'grid' => 'dark', 'terms' => 'dark',
            'primary' => '#6B0F1A', 'accent' => '#D4AF37',
            'strip_from' => '#6B0F1A', 'strip_to' => '#8B1A2B', 'strip_fg' => '#E8C766',
            'title' => 'serif-italic', 'pill' => 'outline',
        ],
        'red-black' => [
            'name' => 'Red & Black', 'layout' => 'stub', 'page' => 'dark', 'page_bg' => '#0A0A0A',
            'grid' => 'dark', 'terms' => 'dark',
            'primary' => '#B91C1C', 'accent' => '#FACC15',
            'strip_from' => '#FACC15', 'strip_to' => '#EAB308', 'strip_fg' => '#111827',
            'title' => 'serif-italic', 'pill' => 'outline',
        ],
        'white-red' => [
            'name' => 'White & Red', 'layout' => 'stub', 'page' => 'light', 'page_bg' => '#FDFDFD',
            'grid' => 'light', 'terms' => 'light',
            'primary' => '#DC2626', 'accent' => '#111827',
            'strip_from' => '#DC2626', 'strip_to' => '#B91C1C', 'strip_fg' => '#FFFFFF',
            'title' => 'sans-bold', 'pill' => 'solid',
        ],
    ],

    'layouts' => ['stub', 'banner'],

    // Header-background presets (owner-supplied 2026-11-28, text-free artwork, artwork at the top with
    // empty space below for text). The preset header backgrounds for the purple themes: picking one
    // copies it through BannerStore into the event's banner slot, exactly like an upload. Files ship
    // in public/ticket-assets/header-backgrounds/ (the owner's durable assets, copied byte-identical).
    'header_background_presets' => [
        ['key' => 'header-background-purple', 'name' => 'Purple moon', 'file' => 'ticket-assets/header-backgrounds/header-background-purple.png', 'for_themes' => ['purple-stub', 'purple-full']],
        ['key' => 'header-background-sunset', 'name' => 'Sunset moon', 'file' => 'ticket-assets/header-backgrounds/header-background-sunset.png', 'for_themes' => ['purple-stub', 'purple-full']],
    ],

    // Phase 6 (Ticket Studio): the picker shows each theme as its design image, 1:1 with the five owner
    // designs (downscaled copies of design-sources/01..05; the "SAMPLE" ribbon is the owner's own marking).
    // Picker thumbnails only — never drawn on a ticket.
    'theme_previews' => [
        'purple-stub' => 'ticket-assets/theme-previews/purple-stub.jpg',
        'purple-full' => 'ticket-assets/theme-previews/purple-full.jpg',
        'maroon-gold' => 'ticket-assets/theme-previews/maroon-gold.jpg',
        'red-black' => 'ticket-assets/theme-previews/red-black.jpg',
        'white-red' => 'ticket-assets/theme-previews/white-red.jpg',
    ],

    // Phase 6 (Ticket Studio, panel 1): full-page background presets. The owner's two text-free artworks
    // (already shipped for the header slot) are full-page portrait art at the A4 aspect, so they double as
    // page backgrounds. Picking one copies it through BannerStore::storeBackground exactly like an upload
    // (same validation + GD re-encode), on the ADMIN route only — background changes stay Admin + Moderator.
    // "White" in the Studio is simply no background (the theme's own page colour).
    'background_presets' => [
        ['key' => 'purple-night', 'name' => 'Purple Night', 'file' => 'ticket-assets/header-backgrounds/header-background-purple.png'],
        ['key' => 'sunset', 'name' => 'Sunset', 'file' => 'ticket-assets/header-backgrounds/header-background-sunset.png'],
    ],

    // Full-page background (FINAL A4 TICKET SPEC, owner 2026-11-28 ~09:10 +06, authoritative): layer 1
    // of the ticket page. The background artwork covers the ENTIRE page (A4 210x297 mm, ~190 mm
    // usable width, 10 mm margins each side) — never a narrow container in the middle of a wide
    // page, never a solid panel covering it. Uploaded by Admin + Moderator ONLY (server-side, see
    // AdminTicketThemeController::uploadBackground); the organizer never gets this endpoint.
    // Backgrounds are stored like header banners (BannerStore::storeBackground, same GD re-encode,
    // private disk, embedded never linked) but at print width: store_max_width 2480 keeps the A4
    // 300-DPI width. Presets: 'background_presets' above.
    'background' => [
        'max_kb' => 3072,                  // same as the header banner
        'min_px' => 64,                    // shortest side
        'max_px' => 5000,                  // longest side, checked from the header before decoding
        'max_pixels' => 25_000_000,        // decompression-bomb guard (A4 300 DPI is 2480x3508)
        'store_max_width' => 2480,         // re-encoded copy is at most this wide (A4 @ 300 DPI)
        'disk' => env('TICKET_BANNER_DISK', 'local'), // private disk; images are embedded, never linked
    ],

    // Designer asset specs (FINAL A4 TICKET SPEC, 300 DPI): the sizes designer artwork is produced
    // at. All background assets are free of text, QR codes, barcodes and info containers — the
    // ticket info is placed on top by the renderer, never baked into the artwork.
    'asset_specs' => [
        'background_a4' => ['width' => 2480, 'height' => 3508, 'label' => 'A4 background'],
        'background_a3' => ['width' => 3508, 'height' => 4961, 'label' => 'A3 background'],
        'background_legal' => ['width' => 2550, 'height' => 4200, 'label' => 'Legal background'],
        'header' => ['width' => 1400, 'height' => 560, 'label' => 'Header artwork'],
        'footer' => ['width' => 1400, 'height' => 100, 'label' => 'Footer artwork'],
        'poster' => ['width' => 1600, 'height' => 1000, 'label' => 'Marketplace poster'],
    ],

    // Banner/logo upload for the custom look (BannerStore).
    'banner' => [
        'max_kb' => 3072,                  // upload size (owner-supplied sunset preset is ~2.1 MB)
        'min_px' => 64,                    // shortest side
        'max_px' => 4000,                  // longest side, checked from the header before decoding
        'max_pixels' => 16_000_000,        // decompression-bomb guard
        'store_max_width' => 1200,         // re-encoded copy is at most this wide
        'disk' => env('TICKET_BANNER_DISK', 'local'), // private disk; images are embedded, never linked
    ],
];
