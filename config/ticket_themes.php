<?php

/*
 * OD-031 (Task 15): built-in ticket themes, as data. A theme is a name, a layout and two colours.
 * Layouts are the only thing the renderer knows about (resources/views/tickets/themed.blade.php):
 *   minimal  thin accent rule above a white ticket
 *   band     coloured header band with the event title
 *   stub     coloured left stub with the ticket type, like a torn ticket
 *   frame    coloured border around a white ticket
 * The ticket body, the QR (black on white, 4-module quiet zone) and every ticket detail are always on
 * white with fixed dark text, so any colour pair stays legible. Text on coloured areas is picked
 * automatically (black or white, whichever contrasts more).
 * Adding a theme = adding an entry here. Keys: lowercase letters, digits, dashes.
 */
return [
    'default' => 'minimal',

    'themes' => [
        'minimal' => ['name' => 'Minimal', 'layout' => 'minimal', 'primary' => '#111827', 'accent' => '#2563EB'],
        'concert' => ['name' => 'Concert', 'layout' => 'band', 'primary' => '#1E1B4B', 'accent' => '#F59E0B'],
        'conference' => ['name' => 'Conference', 'layout' => 'band', 'primary' => '#0F766E', 'accent' => '#0EA5E9'],
        'wedding' => ['name' => 'Wedding', 'layout' => 'frame', 'primary' => '#9D174D', 'accent' => '#B45309'],
        'sports' => ['name' => 'Sports', 'layout' => 'stub', 'primary' => '#14532D', 'accent' => '#EAB308'],
        'festival' => ['name' => 'Festival', 'layout' => 'stub', 'primary' => '#BE185D', 'accent' => '#F97316'],
    ],

    'layouts' => ['minimal', 'band', 'stub', 'frame'],

    // Banner/logo upload for the custom look (BannerStore).
    'banner' => [
        'max_kb' => 2048,                  // upload size
        'min_px' => 64,                    // shortest side
        'max_px' => 4000,                  // longest side, checked from the header before decoding
        'max_pixels' => 16_000_000,        // decompression-bomb guard
        'store_max_width' => 1200,         // re-encoded copy is at most this wide
        'disk' => env('TICKET_BANNER_DISK', 'local'), // private disk; images are embedded, never linked
    ],
];
