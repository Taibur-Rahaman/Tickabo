<?php

/*
| Tickabo domain configuration. Every value that differs per environment comes from .env.
| No domains, URLs or secrets are hard-coded here or anywhere else in the application.
*/

return [

    'currency' => 'BDT',

    // Phase 3.1 (OD-037): fallback for the event-opening fee in taka when no platform_settings
    // row exists (env EVENT_OPENING_FEE_BDT, default 0 — approval still required, no fee charged).
    // The fee amount itself is TBD by the admin and is set through the admin API, not here.
    'event_opening_fee_bdt' => (int) env('EVENT_OPENING_FEE_BDT', 0),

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
        // OD-033 (Task 18): how long an Idempotency-Key on POST /api/orders is remembered, per customer. A repeat
        // within this window returns the original order. 24 h covers any client retry (a phone that lost signal and
        // retries the next morning) and is far longer than the 15-min hold. Minimum 1.
        'idempotency_key_ttl_hours' => (int) env('TICKABO_ORDER_IDEMPOTENCY_TTL_HOURS', 24),
        // Task 28 (OD-035): POST /api/guest/orders, per client IP. Guests are also limited per buyer email + IP at
        // rate_limit_per_user_per_minute. Lower than the signed-in IP ceiling because a guest order reserves stock
        // without any sign-up; still roomy for many real buyers behind one carrier NAT address. Raise it for a big
        // on-sale, lower it under attack.
        'guest_rate_limit_per_ip_per_minute' => (int) env('RATE_LIMIT_GUEST_ORDERS_PER_IP_PER_MINUTE', 30),
    ],

    // OD-030 (Task 14): one-step gate staff onboarding with organizer-issued Gate Codes.
    'gate_codes' => [
        // Attempts to join with a code: per signed-in user and per client IP. A code has ~50 bits of entropy,
        // so these limits make guessing hopeless; they mostly stop scripted probing.
        'join_per_user_per_minute' => (int) env('RATE_LIMIT_GATE_CODE_JOIN_PER_USER_PER_MINUTE', 5),
        'join_per_ip_per_minute' => (int) env('RATE_LIMIT_GATE_CODE_JOIN_PER_IP_PER_MINUTE', 30),
    ],

    // Brief M: staff auto-freeze grace — days after their last event ends before the staff
    // account freezes itself (per-assignment auto_freeze_days overrides; admin/organizer set it).
    'staff_auto_freeze_days' => (int) env('TICKABO_STAFF_AUTO_FREEZE_DAYS', 1),

    // OD-047: staff connect requests from the scanner app ("connect me as staff"). Asking grants nothing; an organizer
    // (own event) or an admin answers with an event + gate, and the phone that asked finishes its own setup.
    'staff_connect' => [
        // A waiting request nobody answered stops being offered after this many hours (the person can simply ask again).
        'pending_ttl_hours' => (int) env('TICKABO_STAFF_CONNECT_PENDING_TTL_HOURS', 24),
        // Asking, finishing and withdrawing: per signed-in user and per client IP (a whole gate crew can share one Wi-Fi address).
        'request_per_user_per_minute' => (int) env('RATE_LIMIT_STAFF_CONNECT_PER_USER_PER_MINUTE', 6),
        'request_per_ip_per_minute' => (int) env('RATE_LIMIT_STAFF_CONNECT_PER_IP_PER_MINUTE', 60),
        // The phone asks "has someone answered yet?" every few seconds while it waits: per signed-in user.
        'poll_per_user_per_minute' => (int) env('RATE_LIMIT_STAFF_CONNECT_POLL_PER_USER_PER_MINUTE', 40),
    ],

    // OD-028 (Task 12): GET /api/events is cached for this many seconds (0 = off) in the app's normal cache
    // store (CACHE_STORE). Any event write invalidates it at once. It never affects ordering: OrderService
    // always reads and locks the ticket_type rows itself.
    'events' => [
        'list_cache_ttl_seconds' => (int) env('TICKABO_EVENT_LIST_CACHE_TTL', 60),
    ],

    // Task 22 (OD-033): public marketplace. /?preview=demo renders built-in sample events (each labelled "Sample")
    // for the owner's design review; it never reads or writes the database. Set false once the design is approved.
    'marketplace' => [
        'demo_preview' => (bool) env('TICKABO_MARKETPLACE_DEMO_PREVIEW', true),
        // "Add to Google Calendar" opens this page with action=TEMPLATE and the event (incl. purchase link) pre-filled.
        // Fixed here on purpose (not .env), like payments.drivers.paystation.allowed_hosts: it is Google's public endpoint.
        'google_calendar_url' => 'https://calendar.google.com/calendar/render',
    ],

    // Phase 3.5 (OD-041): the shared admin sign-in shell. Where a successful admin sign-in goes when
    // ?next= names nothing usable. Fixed here on purpose (not .env), like marketplace.google_calendar_url:
    // it is a path on this site, not a secret and not per-environment.
    'admin' => [
        'login_default_destination' => '/admin/payment-gateways',
    ],

    /*
    | Phase 3.6 (OD-037): in-panel navigation. One list per role area. Links exist ONLY inside a role's own area:
    | organizer pages link to organizer pages, admin pages to admin pages, never across roles. The scanner (staff)
    | has no navigation at all, so it has no entry here.
    |
    | A link is rendered only when a GET page route for its path is registered, so an entry for a page that is not
    | merged yet stays invisible until its task lands (no dead links, no edit needed here when it does).
    | /refund-requests is one shared page for both roles; it shows each signed-in user only their own area's links.
    | Paths are site-relative. PanelNavigation drops any path that belongs to another role's area.
    */
    'navigation' => [
        'organizer' => [
            'label' => 'Organizer',
            'links' => [
                ['label' => 'Dashboard', 'path' => '/organizer'],
                // Owner rule (2026-11-30): Home inside a dashboard takes the user back to the
                // main website (ticket buying). '/' is the public site, not another role's area.
                ['label' => 'Home', 'path' => '/'],
                ['label' => 'History', 'path' => '/organizer/history'],
                ['label' => 'Refund requests', 'path' => '/refund-requests'],
            ],
        ],
        'admin' => [
            'label' => 'Admin',
            'links' => [
                ['label' => 'Dashboard', 'path' => '/admin'],
                // Owner rule (2026-11-30): Home inside a dashboard takes the user back to the
                // main website (ticket buying). '/' is the public site, not another role's area.
                ['label' => 'Home', 'path' => '/'],
                ['label' => 'Payment gateways', 'path' => '/admin/payment-gateways'],
                ['label' => 'Event approvals', 'path' => '/admin/event-approvals'],
                ['label' => 'Organizer applications', 'path' => '/admin/organizer-applications'],
                ['label' => 'Home page', 'path' => '/admin/homepage'], // OD-046: the home page editor
                // Brief F point 14: the queues live inside /admin now (full console shell); the old
                // top-level pages stay for organizers (/refund-requests) and bookmarks, and move an
                // admin to these URLs after sign-in.
                ['label' => 'Refund requests', 'path' => '/admin/refund-requests'],
                ['label' => 'Payout requests', 'path' => '/admin/payout-requests'],
            ],
        ],
        'customer' => [
            'label' => 'Account',
            'links' => [
                ['label' => 'My account', 'path' => '/account'],
                ['label' => 'Home', 'path' => '/'],
            ],
        ],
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
            // Task 9: PayStation Hosted Checkout (docs/PAYMENT_GATEWAYS.md). Registered only when its merchant id is
            // set, so a server without PayStation credentials answers 404 on /api/payments/paystation/callback and
            // PAYMENT_DRIVER=paystation fails loudly (UnknownPaymentDriver). Selecting it is the PM's go-live step.
            // Task 20 (OD-033): FAKE PayStation for demos. Same flow and request/response shapes as the real
            // driver, but every call goes to the in-app fake provider (/api/fake-paystation/*) on APP_URL's own host.
            // Demo data only; never a go-live driver. Registered only when selected or explicitly enabled; refuses
            // to boot in production unless FAKE_PAYMENTS_ENABLED=true.
            'fake' => (env('PAYMENT_DRIVER') === 'fake' || filter_var(env('FAKE_PAYMENTS_ENABLED', false), FILTER_VALIDATE_BOOLEAN)) ? [
                'class' => \App\Modules\Orders\Payments\Drivers\FakePayStationGateway::class,
                'merchant_id' => env('FAKE_PAYMENT_MERCHANT_ID', 'demo-merchant'),   // obviously fake placeholders
                'password' => env('FAKE_PAYMENT_PASSWORD', 'demo-password'),
                'base_url' => env('FAKE_PAYMENT_BASE_URL'),                          // default: APP_URL/api/fake-paystation
                'timeout_seconds' => (int) env('FAKE_PAYMENT_TIMEOUT_SECONDS', 10),
                'enabled_in_production' => filter_var(env('FAKE_PAYMENTS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
                // OD-029 split shown on the demo checkout for reporting only (nothing deducts or pays out).
                'charge_percent' => env('FAKE_PAYMENT_CHARGE_PERCENT', 2.5),
            ] : null,
            'paystation' => env('PAYSTATION_MERCHANT_ID') ? [
                'class' => \App\Modules\Orders\Payments\Drivers\PayStationGateway::class,
                'merchant_id' => env('PAYSTATION_MERCHANT_ID'),
                'password' => env('PAYSTATION_PASSWORD'),
                // Sandbox by default. Must be https on one of allowed_hosts; anything else makes the driver invalid.
                'base_url' => env('PAYSTATION_BASE_URL', 'https://sandbox.paystation.com.bd'),
                // Fixed here on purpose (not .env): the only hosts that get our credentials or our customers.
                'allowed_hosts' => ['sandbox.paystation.com.bd', 'api.paystation.com.bd'],
                'production_host' => 'api.paystation.com.bd', // needs APP_URL on https
                                // OD-045: pay_with_charge: true = the CUSTOMER pays PayStation's charge (PayStation adds it on top).
                                'customer_pays_charge' => (bool) env('PAYSTATION_CUSTOMER_PAYS_CHARGE', true),
                'timeout_seconds' => (int) env('PAYSTATION_TIMEOUT_SECONDS', 15),
                                // OD-029, for reporting only; nothing charges or deducts from these yet. OD-045: the verified
                // customer-bears bKash rate (1.84%) is the display/reference value; never settlement math.
                                'charge_percent' => env('PAYSTATION_CHARGE_PERCENT'), // verified 2026-11-28, merchant dashboard
            ] : null,
            // Task 27 (OD-034): SSLCommerz slot. NOT registered: there is no driver class yet. Credential schema as
            // verified from developer.sslcommerz.com/doc/v4 (2026-11-26): store_id + store_passwd, a separate store
            // per mode (sandbox store != live store). Uncomment only together with a reviewed driver and a sandbox run.
            // 'sslcommerz' => env('SSLCOMMERZ_STORE_ID') ? [
            //     'class' => \App\Modules\Orders\Payments\Drivers\SslCommerzGateway::class, // does not exist yet
            //     'merchant_id' => env('SSLCOMMERZ_STORE_ID'),        // store_id
            //     'password' => env('SSLCOMMERZ_STORE_PASSWORD'),     // store_passwd
            //     'base_url' => env('SSLCOMMERZ_BASE_URL', 'https://sandbox.sslcommerz.com'),
            // ] : null,
            // EPS, bKash, Nagad, Bangla QR: no block on purpose (not_configured, see docs/PAYMENT_GATEWAYS.md).
        ],

        // Task 27 (OD-034): the gateway catalog. Every gateway the admin panel knows about, in display order. Fixed
        // here (not .env, never from the panel): names, hosts and which credentials exist. Secrets are NOT here; they
        // come from the encrypted payment_gateway_settings row (Super Admin panel) or, as a fallback, .env.
        //  - 'driver' => true: a driver class exists; the gateway is registered once an effective merchant id exists.
        //  - 'driver' => false: a slot only (not_configured). It is never registered, offered or testable.
        //  - sandbox/live base URLs are chosen by the panel's mode; production_host needs APP_URL on https and a
        //    recorded sandbox test before any driver boots against it.
        'gateways' => [
            'paystation' => [
                'display_name' => 'PayStation',
                'driver' => true,
                'class' => \App\Modules\Orders\Payments\Drivers\PayStationGateway::class,
                'credential_labels' => ['merchant_id' => 'Merchant ID', 'password' => 'Password'],
                'credentials_per_mode' => true,
                'sandbox_base_url' => 'https://sandbox.paystation.com.bd',
                'live_base_url' => 'https://api.paystation.com.bd',
                'allowed_hosts' => ['sandbox.paystation.com.bd', 'api.paystation.com.bd'],
                'production_host' => 'api.paystation.com.bd',
                // Transaction Status (sandbox, synthetic invoice). Proves reachability + merchant id only; it sends no
                // password and can never start or charge a payment. See docs/PAYMENT_GATEWAYS.md.
                'test_connection' => 'paystation_transaction_status',
                'currencies' => ['BDT'],
            ],
            'sslcommerz' => [
                'display_name' => 'SSLCommerz',
                'driver' => false,
                'credential_labels' => ['merchant_id' => 'Store ID (store_id)', 'password' => 'Store password (store_passwd)'],
                'credentials_per_mode' => true,
                'sandbox_base_url' => 'https://sandbox.sslcommerz.com',
                'live_base_url' => 'https://securepay.sslcommerz.com',
                'allowed_hosts' => ['sandbox.sslcommerz.com', 'securepay.sslcommerz.com'],
                'production_host' => 'securepay.sslcommerz.com',
                'test_connection' => null,
                'currencies' => ['BDT'],
                'missing' => 'No driver class yet: the session-API request fields and the verify_sign hash rule are not fully '
                    .'documented on the public v4 page. Needs a reviewed driver, a sandbox store and a sandbox run.',
            ],
            'eps' => [
                'display_name' => 'EPS',
                'driver' => false,
                'credential_labels' => [],
                'credentials_per_mode' => null,
                'test_connection' => null,
                'missing' => 'No public API reference on eps.com.bd (credential fields, hosts, status call, refunds, callback '
                    .'signing all unverified). To be confirmed from EPS merchant docs.',
            ],
            'bkash' => [
                'display_name' => 'bKash',
                'driver' => false,
                'credential_labels' => [],
                'credentials_per_mode' => null,
                'test_connection' => null,
                'missing' => 'developer.bka.sh could not be read for this task; only third-party SDKs were seen. Credential '
                    .'fields, hosts and refund API to be confirmed from bKash merchant docs.',
            ],
            'nagad' => [
                'display_name' => 'Nagad',
                'driver' => false,
                'credential_labels' => [],
                'credentials_per_mode' => null,
                'test_connection' => null,
                'missing' => 'No public merchant API documentation; Nagad issues docs and sandbox access on request.',
            ],
            'bangla_qr' => [
                'display_name' => 'Bangla QR',
                'driver' => false,
                'credential_labels' => [],
                'credentials_per_mode' => null,
                'test_connection' => null,
                'missing' => 'Bangla QR is Bangladesh Bank\'s national QR standard, acquired through banks/PSPs (e.g. EPS, '
                    .'PayStation, SSLCommerz). No public merchant API to integrate directly.',
            ],
        ],

        // OD-029 (owner decision): 10% of gross order value, deducted first; then the gateway charge; remainder to the
        // organizer. Recorded as config for the settlement work; nothing in this release computes payouts from it.
        'platform_fee_percent' => (float) env('PLATFORM_FEE_PERCENT', 10),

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
        // Task 10 (OD-004 / A2): the authenticated account ticket page, <account_url>/<TK-code>. Brief J: the ticket
        // email no longer links to it (the tickets are attached PDFs); kept for deployments that set it.
        // Empty = APP_URL + /account/tickets.
        'account_url' => env('TICKET_ACCOUNT_URL'),
        // Operator resends (tickabo:resend-ticket-email) allowed per order per hour, so it cannot spam an address.
        'email_resend_per_hour' => (int) env('TICKET_EMAIL_RESEND_PER_HOUR', 3),
        // Task 28 (OD-035): the guest lookup page, <guest_lookup_url>?code=<OR-code>. Brief J: the ticket email no
        // longer links to it (the tickets are attached PDFs); kept for deployments that set it.
        // Empty = APP_URL + /tickets/lookup.
        'guest_lookup_url' => env('TICKET_GUEST_LOOKUP_URL'),
        // How long a guest ticket's signed PDF link works. A new link is issued on every successful lookup.
        'guest_pdf_link_ttl_hours' => (int) env('TICKET_GUEST_PDF_LINK_TTL_HOURS', 24),
        // Brief J: how long a signed per-ticket PDF / order ZIP link (post-purchase page, admin Custom Ticket)
        // works. A fresh link is handed out every time the page asks for the order's tickets.
        'file_link_ttl_minutes' => (int) env('TICKET_FILE_LINK_TTL_MINUTES', 60),
        // Brief J: how long after the order was created the buyer's browser may use its checkout token to
        // reach the post-purchase download page. After that, the attached PDFs in the email remain.
        'checkout_token_ttl_hours' => (int) env('TICKET_CHECKOUT_TOKEN_TTL_HOURS', 72),
        // Brief J: the ticket email attaches one PDF per ticket up to this many tickets; a bigger order gets
        // one ZIP holding every ticket's PDF instead (mail servers refuse very many attachments).
        'email_pdf_attachment_cap' => (int) env('TICKET_EMAIL_PDF_ATTACHMENT_CAP', 10),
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
        // Brief N item 1: admin WRITES keep this ceiling; admin READS get their own far higher
        // one below. One shared 60/min bucket for every admin call was tripped by normal use:
        // the dashboard fans out ~18 reads on load, polls 6 more every 30 s per open tab, and
        // every section click reloads several lists — so opening /admin and then
        // /admin/organizer-applications inside a minute answered "Too many requests".
        'admin_per_minute' => (int) env('RATE_LIMIT_ADMIN_PER_MINUTE', 60),
        'admin_read_per_minute' => (int) env('RATE_LIMIT_ADMIN_READ_PER_MINUTE', 600),
        // Brief N item 1: the organizer connect-request inbox/list is polled every 30 s per
        // open tab. It used to be an inline throttle:60,1, whose counter Laravel keys by the
        // user alone — shared with EVERY other inline throttle (portal switch, PDF downloads,
        // scanner assignments…), so unrelated calls ate the organizer dashboard's budget.
        // Named limiters below each keep their own counter; numbers are unchanged except
        // where polling made the old ceiling a false trip.
        'organizer_connect_read_per_minute' => (int) env('RATE_LIMIT_ORGANIZER_CONNECT_READ_PER_MINUTE', 300),
        'scanner_assignments_per_minute' => (int) env('RATE_LIMIT_SCANNER_ASSIGNMENTS_PER_MINUTE', 300),
        'portal_switch_per_minute' => (int) env('RATE_LIMIT_PORTAL_SWITCH_PER_MINUTE', 30),
        'email_verification_per_minute' => (int) env('RATE_LIMIT_EMAIL_VERIFICATION_PER_MINUTE', 6),
        'ticket_pdf_per_minute' => (int) env('RATE_LIMIT_TICKET_PDF_PER_MINUTE', 30),
        'ticket_file_per_minute' => (int) env('RATE_LIMIT_TICKET_FILE_PER_MINUTE', 60),
        'ticket_zip_per_minute' => (int) env('RATE_LIMIT_TICKET_ZIP_PER_MINUTE', 20),
        'checkout_tickets_per_minute' => (int) env('RATE_LIMIT_CHECKOUT_TICKETS_PER_MINUTE', 60),
        'verification_link_per_minute' => (int) env('RATE_LIMIT_VERIFICATION_LINK_PER_MINUTE', 30),
        'scanner_app_per_minute' => (int) env('RATE_LIMIT_SCANNER_APP_PER_MINUTE', 300),
        'history_csv_per_minute' => (int) env('RATE_LIMIT_HISTORY_CSV_PER_MINUTE', 30),
        // Task 27: each gateway test-connection call reaches the provider, so it gets its own tighter limit.
        'gateway_test_per_minute' => (int) env('RATE_LIMIT_GATEWAY_TEST_PER_MINUTE', 5),
        // Public event pages (list, detail, ticket types), per IP. Same 60/min as the previous inline throttle:60,1.
        'public_read_per_minute' => (int) env('RATE_LIMIT_PUBLIC_READ_PER_MINUTE', 60),
        'ticket_rotate_per_minute' => (int) env('RATE_LIMIT_TICKET_ROTATE_PER_MINUTE', 5),
        // Task 26: public refund-request endpoint, per IP.
        'refund_request_per_minute' => (int) env('RATE_LIMIT_REFUND_REQUEST_PER_MINUTE', 10),
        // Task 13: POST /api/organizer/payout-requests, per signed-in user.
        'payout_request_per_minute' => (int) env('RATE_LIMIT_PAYOUT_REQUEST_PER_MINUTE', 10),
        // Task 28: guest ticket lookup (order code + email), per order code + IP. Three times this per IP alone.
        'guest_lookup_per_minute' => (int) env('RATE_LIMIT_GUEST_LOOKUP_PER_MINUTE', 5),
        // OD-046: the home page newsletter form, per IP; home page images, per IP (one page load asks for several).
        'newsletter_per_minute' => (int) env('RATE_LIMIT_NEWSLETTER_PER_MINUTE', 10),
        'artwork_per_minute' => (int) env('RATE_LIMIT_ARTWORK_PER_MINUTE', 300),
        // Brief N item 5: debounced draft-lead capture while typing, per checkout session (x3 per IP).
        'checkout_drafts_per_minute' => (int) env('RATE_LIMIT_CHECKOUT_DRAFTS_PER_MINUTE', 30),
    ],

    /*
    | Default permissions per role. Admin intentionally has NONE by default: an Admin only gets the
    | permissions explicitly listed on their role assignment. Super Admin is handled in AccessControl.
    */
    'role_permissions' => [
        // Admin permission keys that can be granted explicitly (Task 2):
        //   admin.users.view, admin.roles.manage, devices.view, devices.register, devices.manage,
        //   admin.activity.view (Task 8: platform-wide activity history)
        //   payouts.manage (Task 13: list payout requests and move them pending -> processing -> sent)
        //   events.theme (OD-042: admin override of an event's ticket theme)
        //   homepage.manage (OD-046: the home page editor at /admin/homepage — texts, images, social links, featured events)
        'admin' => [],
        // devices.view / devices.register apply only inside the organizer's own scope (OD-013, PM decision 2026-11-23).
        // devices.manage (approve/revoke) is never an organizer default.
        // orders.view / orders.refund (Task 4) and staff.manage (Task 5) apply only to the organizer's own events.
        // validation.override is never an organizer default: Super Admin or an explicit Admin grant only.
        // activity.view (Task 8, OD-027): read-only history of the organizer's own resources.
        // payouts.request (Task 13, OD-029): ask for a payout and read the organizer's own requests. Never grantable to an Admin.
        'organizer' => ['events.view', 'events.create', 'events.update', 'ticket_types.manage', 'devices.view', 'devices.register', 'orders.view', 'orders.refund', 'staff.manage', 'activity.view', 'payouts.request'],
        'staff' => ['tickets.validate'],
        'customer' => ['orders.create', 'orders.view_own'],
    ],
];
