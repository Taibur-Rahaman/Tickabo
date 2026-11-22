<?php

/*
| Tickabo domain configuration. Every value that differs per environment comes from .env.
| No domains, URLs or secrets are hard-coded here or anywhere else in the application.
*/

return [

    'currency' => 'BDT',

    'orders' => [
        // How long reserved inventory is held while the customer pays.
        'reservation_ttl_minutes' => (int) env('TICKABO_RESERVATION_TTL_MINUTES', 15),
        'max_items_per_order' => (int) env('TICKABO_MAX_ITEMS_PER_ORDER', 10),
    ],

    'payments' => [
        // v1: 'simulated' is the only driver (owner decision #1). A real gateway plugs in behind PaymentGateway.
        'driver' => env('PAYMENT_DRIVER', 'simulated'),
        'simulated' => [
            // HMAC secret used to sign simulated provider callbacks. Must be set in .env; empty = callbacks rejected.
            'secret' => env('SIMULATED_PAYMENT_SECRET'),
        ],
    ],

    'offline' => [
        // Owner decision #4: snapshots are valid for at most 24 hours. Values above 24 are clamped.
        'snapshot_ttl_hours' => min(24, max(1, (int) env('OFFLINE_SNAPSHOT_TTL_HOURS', 24))),
        // Ed25519 keypair (base64) used to sign offline snapshots. Generate with: php artisan tickabo:snapshot-key
        'snapshot_signing_secret_key' => env('OFFLINE_SNAPSHOT_SIGNING_SECRET_KEY'),
        'max_events_per_batch' => (int) env('OFFLINE_MAX_EVENTS_PER_BATCH', 500),
    ],

    'scanner' => [
        'recent_scans_page_size' => (int) env('SCANNER_RECENT_SCANS_PAGE_SIZE', 50),
    ],

    'rate_limits' => [
        'login_per_minute' => (int) env('RATE_LIMIT_LOGIN_PER_MINUTE', 5),
        'scan_per_minute' => (int) env('RATE_LIMIT_SCAN_PER_MINUTE', 120),
        'sync_per_minute' => (int) env('RATE_LIMIT_SYNC_PER_MINUTE', 30),
        'payment_callback_per_minute' => (int) env('RATE_LIMIT_PAYMENT_CALLBACK_PER_MINUTE', 60),
        'orders_per_minute' => (int) env('RATE_LIMIT_ORDERS_PER_MINUTE', 10),
    ],

    /*
    | Default permissions per role. Admin intentionally has NONE by default: an Admin only gets the
    | permissions explicitly listed on their role assignment. Super Admin is handled in AccessControl.
    */
    'role_permissions' => [
        'admin' => [],
        'organizer' => ['events.view', 'events.create', 'events.update', 'ticket_types.manage'],
        'staff' => ['tickets.validate'],
        'customer' => ['orders.create', 'orders.view_own'],
    ],
];
