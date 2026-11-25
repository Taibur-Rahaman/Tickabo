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
        // OD-028 (Task 12): POST /api/orders is limited per signed-in user AND per client IP; both must pass.
        // Per user stops one account hammering checkout. Per IP stops one machine cycling many accounts, and is
        // set well above the per-user limit because Bangladeshi mobile carriers put many real buyers behind
        // one carrier-grade NAT address. Lower it only if attacks come from single IPs.
        'rate_limit_per_user_per_minute' => (int) env('RATE_LIMIT_ORDERS_PER_USER_PER_MINUTE', env('RATE_LIMIT_ORDERS_PER_MINUTE', 10)),
        'rate_limit_per_ip_per_minute' => (int) env('RATE_LIMIT_ORDERS_PER_IP_PER_MINUTE', 60),
    ],

    // OD-030 (Task 14): one-step gate staff onboarding with organizer-issued Gate Codes.
    'gate_codes' => [
        // Attempts to join with a code: per signed-in user and per client IP. A code has ~50 bits of entropy,
        // so these limits make guessing hopeless; they mostly stop scripted probing.
        'join_per_user_per_minute' => (int) env('RATE_LIMIT_GATE_CODE_JOIN_PER_USER_PER_MINUTE', 5),
        'join_per_ip_per_minute' => (int) env('RATE_LIMIT_GATE_CODE_JOIN_PER_IP_PER_MINUTE', 30),
    ],

    // OD-028 (Task 12): GET /api/events is cached for this many seconds (0 = off) in the app's normal cache
    // store (CACHE_STORE). Any event write invalidates it at once. It never affects ordering: OrderService
    // always reads and locks the ticket_type rows itself.
    'events' => [
        'list_cache_ttl_seconds' => (int) env('TICKABO_EVENT_LIST_CACHE_TTL', 60),
    ],

    'payments' => [
        // Which driver NEW payments use (OD-026). v1: 'simulated' only (owner decision A1, no real money).
        // Unknown names fail loudly; there is no silent fallback. How to add a gateway: docs/PAYMENT_GATEWAYS.md.
        'driver' => env('PAYMENT_DRIVER', 'simulated'),

        // One block per driver. 'class' implements App\Modules\Orders\Payments\PaymentDriver; the whole block is
        // passed to Class::fromConfig(). Secrets come from .env only.
        'drivers' => [
            'simulated' => [
                'class' => \App\Modules\Orders\Payments\SimulatedPaymentGateway::class,
                // HMAC secret used to sign simulated provider callbacks. Empty = callbacks rejected.
                'secret' => env('SIMULATED_PAYMENT_SECRET'),
            ],
            // Example for later (do not enable without a real driver class):
            // 'eps' => ['class' => \App\Modules\Orders\Payments\Drivers\EpsGateway::class,
            //           'merchant_id' => env('EPS_MERCHANT_ID'), 'secret' => env('EPS_SECRET'), 'base_url' => env('EPS_BASE_URL')],
        ],

        // DEPRECATED (kept one release, OD-026): old location of the simulated secret. Read only as a fallback.
        'simulated' => [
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

    'tickets' => [
        // HMAC key for QR credentials (OD-014/A6). Generate per environment: `openssl rand -hex 32`. Never commit a real value.
        'qr_secret' => env('TICKET_QR_SECRET'),
    ],

    'auth' => [
        // Front-end page that will accept ?token=&email= (built later). Defaults to APP_URL + /reset-password.
        'password_reset_url' => env('PASSWORD_RESET_URL'),
    ],

    'scanner' => [
        'recent_scans_page_size' => (int) env('SCANNER_RECENT_SCANS_PAGE_SIZE', 50),
    ],

    'rate_limits' => [
        'login_per_minute' => (int) env('RATE_LIMIT_LOGIN_PER_MINUTE', 5),
        'scan_per_minute' => (int) env('RATE_LIMIT_SCAN_PER_MINUTE', 120),
        'sync_per_minute' => (int) env('RATE_LIMIT_SYNC_PER_MINUTE', 30),
        'payment_callback_per_minute' => (int) env('RATE_LIMIT_PAYMENT_CALLBACK_PER_MINUTE', 60),
        'orders_per_minute' => (int) env('RATE_LIMIT_ORDERS_PER_MINUTE', 10), // superseded by orders.rate_limit_per_user_per_minute (Task 12); kept so old .env files still work
        'register_per_minute' => (int) env('RATE_LIMIT_REGISTER_PER_MINUTE', 5),
        'password_reset_per_minute' => (int) env('RATE_LIMIT_PASSWORD_RESET_PER_MINUTE', 3),
        'password_change_per_minute' => (int) env('RATE_LIMIT_PASSWORD_CHANGE_PER_MINUTE', 5),
        'admin_per_minute' => (int) env('RATE_LIMIT_ADMIN_PER_MINUTE', 60),
        // Public event pages (list, detail, ticket types), per IP. Same 60/min as the previous inline throttle:60,1.
        'public_read_per_minute' => (int) env('RATE_LIMIT_PUBLIC_READ_PER_MINUTE', 60),
        'ticket_rotate_per_minute' => (int) env('RATE_LIMIT_TICKET_ROTATE_PER_MINUTE', 5),
    ],

    /*
    | Default permissions per role. Admin intentionally has NONE by default: an Admin only gets the
    | permissions explicitly listed on their role assignment. Super Admin is handled in AccessControl.
    */
    'role_permissions' => [
        // Admin permission keys that can be granted explicitly (Task 2):
        //   admin.users.view, admin.roles.manage, devices.view, devices.register, devices.manage,
        //   admin.activity.view (Task 8: platform-wide activity history)
        'admin' => [],
        // devices.view / devices.register apply only inside the organizer's own scope (OD-013, PM decision 2026-11-23).
        // devices.manage (approve/revoke) is never an organizer default.
        // orders.view / orders.refund (Task 4) and staff.manage (Task 5) apply only to the organizer's own events.
        // validation.override is never an organizer default: Super Admin or an explicit Admin grant only.
        // activity.view (Task 8, OD-027): read-only history of the organizer's own resources.
        'organizer' => ['events.view', 'events.create', 'events.update', 'ticket_types.manage', 'devices.view', 'devices.register', 'orders.view', 'orders.refund', 'staff.manage', 'activity.view'],
        'staff' => ['tickets.validate'],
        'customer' => ['orders.create', 'orders.view_own'],
    ],
];
