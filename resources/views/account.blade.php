<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · My account</title>
    {{-- Phase 5 / Brief C: the account as an e-commerce profile. Non-secret runtime config only: the API base.
         PATCH-13: an anonymous visitor gets the sign-in shell only (no profile, order or ticket data, no panel markup);
         a request carrying the customer's bearer token gets the three read-only views below, and session.js mounts
         them into the shell. Ticket codes and states only — never a QR credential.
         DECISION-9 recorded defaults (blanket approval 2026-12-06, not an owner answer, correctable later): no edit
         form (name, phone and password are not editable here) and no guest-order claim entry point.
         MISMATCH-013 fix (PM decision 2026-12-08, owner order "finish all, PM decides"): the profile now
         HINTS that verifying the email unlocks guest orders bought with it — a hint, not an entry point;
         the claim itself still happens automatically on verification (OD-038). --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <link rel="stylesheet" href="/account-assets/account-ticket.css?v={{ is_file(public_path('account-assets/account-ticket.css')) ? filemtime(public_path('account-assets/account-ticket.css')) : 0 }}">
    <link rel="stylesheet" href="/account-assets/account.css?v={{ is_file(public_path('account-assets/account.css')) ? filemtime(public_path('account-assets/account.css')) : 0 }}">
    <link rel="stylesheet" href="/panel-assets/nav.css?v={{ is_file(public_path('panel-assets/nav.css')) ? filemtime(public_path('panel-assets/nav.css')) : 0 }}">
    <script src="/panel-assets/nav.js?v={{ is_file(public_path('panel-assets/nav.js')) ? filemtime(public_path('panel-assets/nav.js')) : 0 }}" defer></script>
    <script src="/account-assets/account.js?v={{ is_file(public_path('account-assets/account.js')) ? filemtime(public_path('account-assets/account.js')) : 0 }}" defer></script>
    @include('partials.theme')
</head>
<body class="page-account">
<header class="bar">
    @include('partials.brand', ['page' => 'My account'])
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>
{{-- Owner rule (2026-11-30): Home inside a dashboard takes the user back to the main website.
     /account had no nav at all (MISMATCH-032); it now carries the customer nav, in the page
     (hidden until sign-in) like the account-ticket page, because its links are public pages. --}}
<div id="panelNav" data-panel-part class="panel-nav-slot panel-nav-slot--account" data-nav-source="page" hidden>@if($signedIn)
    @include('nav.customer')
@endif
</div>
<div id="banner" class="banner" hidden></div>
<main>
    <section id="view-login">
        <h2>Sign in to see your orders</h2>
        <p class="muted">Your orders and tickets live on the account that bought them. Sign in with that account.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        {{-- Portal QA #14: the sign-in shell had no way back for a forgotten password and no way in
             for a new customer. /organizers carries the only working sign-up form (it creates a
             Customer account); there is no dedicated customer sign-up page yet. --}}
        <p class="muted small"><a href="/reset-password">Forgot your password?</a> · <a href="/organizers">Create an account</a></p>
    </section>
    <section id="view-account" data-panel-part hidden>@if($account !== null)
        @php
            $profile = $account['profile'];
            $orders = $account['orders'];
            $tickets = $account['tickets'];
        @endphp
        <div class="acct">
            {{-- The side menu. account.js shows one section at a time from the URL hash (#profile, #tickets,
                 #orders; #tickets/OR-… shows one order's tickets), so the home page menu can link straight to each. --}}
            <aside class="acct-side">
                <div class="acct-who">
                    <span class="avatar" aria-hidden="true">{{ $profile['initial'] }}</span>
                    <span class="who-text"><strong>{{ $profile['name'] }}</strong><span class="muted small">{{ $profile['email'] }}</span></span>
                </div>
                <nav class="acct-menu" aria-label="Your account">
                    <a href="#profile" data-tab-link="profile">Profile</a>
                    <a href="#tickets" data-tab-link="tickets">My tickets @if($account['upcoming'] > 0)<span class="count" title="Upcoming tickets you can still use">{{ $account['upcoming'] }}</span>@endif</a>
                    <a href="#orders" data-tab-link="orders">Order history</a>
                </nav>
            </aside>
            <div class="acct-body">
                {{-- Profile: read-only. The same fields GET /api/auth/me returns, plus the phone from the newest checkout
                     (OD-043: an account has no phone of its own) and the two totals. --}}
                <section id="profile" class="acct-tab" data-tab="profile" aria-labelledby="profileTitle">
                    <h2 id="profileTitle">Profile</h2>
                    <dl class="facts">
                        <div><dt>Name</dt><dd>{{ $profile['name'] }}</dd></div>
                        <div><dt>Email</dt><dd>{{ $profile['email'] }}
                            @if($profile['verified'])
                                <span class="tag tag--ok" data-email-verified="yes">Verified</span>
                            @else
                                <span class="tag tag--warn" data-email-verified="no">Not verified</span>
                            @endif
                        </dd></div>
                        <div><dt>Phone</dt><dd>@if($profile['phone'] !== null){{ $profile['phone'] }} <span class="muted small">(from your latest checkout)</span>@else<span class="muted">None yet. A phone number is asked for at checkout.</span>@endif</dd></div>
                        <div><dt>Member since</dt><dd>{{ $profile['member_since'] ?? '—' }}</dd></div>
                    </dl>
                    {{-- MISMATCH-013: tell an unverified buyer that verification unlocks the guest orders
                         bought with this email address (OD-038 claims them automatically on verification). --}}
                    @if(!$profile['verified'])
                        <p class="muted small" data-guest-orders-hint>Verify your email to see orders you bought as a guest with this email address.</p>
                        <p class="order-actions"><button id="verifyEmailBtn" class="btn" type="button">Send verification email</button></p>
                    @endif
                    <div class="stats">
                        <div class="stat"><b data-stat="orders">{{ $profile['orders_count'] }}</b><span>Orders (all time)</span></div>
                        <div class="stat"><b data-stat="tickets">{{ $profile['tickets_count'] }}</b><span>Tickets (all time)</span></div>
                        {{-- Brief K: paid orders, not gateway payments — free/complimentary orders have
                             no payment row, so "Payments succeeded 0" beside paid orders read as a bug.
                             The My tickets badge counts only upcoming usable tickets. --}}
                        <div class="stat"><b data-stat="paid-orders">{{ $profile['paid_orders_count'] ?? 0 }}</b><span>Paid orders</span></div>
                        <div class="stat"><b data-stat="payments-failed">{{ $profile['payments_failed'] }}</b><span>Payments failed</span></div>
                    </div>
                </section>

                {{-- Order History: newest first; each order names its own event (orders.event_id, MISMATCH-036). --}}
                <section id="orders" class="acct-tab" data-tab="orders" aria-labelledby="ordersTitle">
                    <h2 id="ordersTitle">Order history</h2>
                    <div id="orderList">
                        @forelse($orders as $order)
                            <article class="card order" data-order="{{ $order['public_code'] }}" data-status="{{ $order['status'] }}">
                                <div class="order-head">
                                    <strong>{{ $order['public_code'] }}</strong>
                                    <span class="tag tag--{{ $order['status'] }}">{{ $order['status_label'] }}</span>
                                </div>
                                <p class="order-event">{{ $order['event_title'] ?? '—' }}</p>
                                <dl class="facts facts--compact">
                                    <div><dt>Date</dt><dd><time datetime="{{ $order['created_at'] }}">{{ $order['date'] }}</time></dd></div>
                                    <div><dt>Tickets</dt><dd>{{ $order['tickets'] }} ticket(s)</dd></div>
                                    <div><dt>Payment</dt><dd>{{ $order['payment_method'] ?? '—' }}</dd></div>
                                    <div><dt>Total</dt><dd>{{ $order['total'] }}</dd></div>
                                </dl>
                                @if(!empty($order['pdf_url']) || $order['issued'] > 0)
                                <p class="order-actions">
                                    @if(!empty($order['pdf_url']))<a href="{{ $order['pdf_url'] }}">Download tickets (PDF)</a>@endif
                                    @if($order['issued'] > 0)<a href="#tickets/{{ $order['public_code'] }}" data-view-tickets>View tickets</a>@endif
                                </p>
                                @endif
                            </article>
                        @empty
                            <p class="muted">No orders yet.</p>
                        @endforelse
                    </div>
                </section>

                {{-- My Tickets: upcoming first (soonest first), then past (most recent first). Each links to its own
                     ticket page, which shows the QR only while the ticket is usable (Task 24). --}}
                <section id="tickets" class="acct-tab" data-tab="tickets" aria-labelledby="ticketsTitle">
                    <h2 id="ticketsTitle">My tickets</h2>
                    <p class="filter-bar" data-order-filter hidden>Showing the tickets of order <strong data-order-filter-code></strong> · <a href="#tickets">Show all tickets</a></p>
                    @foreach(['upcoming' => 'Upcoming', 'past' => 'Past'] as $group => $heading)
                        <div class="ticket-group" data-ticket-group="{{ $group }}">
                            <h3>{{ $heading }}</h3>
                            @php $lastOrder = null; @endphp
                            @forelse($tickets[$group] as $ticket)
                                @if($ticket['order_code'] !== $lastOrder)
                                    @php $lastOrder = $ticket['order_code']; @endphp
                                    <h4 class="ticket-order-head" data-order-head="{{ $ticket['order_code'] }}">{{ $ticket['event']['title'] }} · Order {{ $ticket['order_code'] }}</h4>
                                @endif
                                <article class="card ticket" data-order="{{ $ticket['order_code'] }}" data-status="{{ $ticket['status'] }}">
                                    <div class="ticket-top">
                                        @if($ticket['event']['day'])
                                        <div class="ticket-date" aria-hidden="true"><b>{{ $ticket['event']['day'] }}</b><span>{{ $ticket['event']['month'] }}</span></div>
                                        @endif
                                        @if(!empty($ticket['event']['code']))
                                        <img class="ticket-thumb" src="/artwork/{{ $ticket['event']['code'] }}/header" alt="" loading="lazy">
                                        @endif
                                        <div class="order-head">
                                            <span class="tag">{{ $ticket['ticket_type'] }}</span>
                                            <span class="tag tag--{{ $ticket['status'] }}">{{ $ticket['status_label'] }}</span>
                                        </div>
                                    </div>
                                    <p class="order-event">{{ $ticket['event']['title'] }}</p>
                                    <dl class="facts facts--compact">
                                        <div><dt>When</dt><dd>@if($ticket['event']['date'])<time datetime="{{ $ticket['event']['starts_at'] }}">{{ $ticket['event']['date'] }}</time>@else—@endif</dd></div>
                                        <div><dt>Venue</dt><dd>{{ $ticket['event']['venue'] ?: '—' }}</dd></div>
                                        @if($ticket['gate'] !== null)<div><dt>Gate</dt><dd>{{ $ticket['gate'] }}</dd></div>@endif
                                        <div><dt>Order</dt><dd>{{ $ticket['order_code'] }} <button class="copy-btn" type="button" data-copy="{{ $ticket['order_code'] }}" aria-label="Copy order code">Copy</button></dd></div>
                                        <div><dt>Ticket</dt><dd>{{ $ticket['code'] }} <button class="copy-btn" type="button" data-copy="{{ $ticket['code'] }}" aria-label="Copy ticket code">Copy</button></dd></div>
                                    </dl>
                                    <p class="order-actions"><a href="/account/tickets/{{ $ticket['code'] }}">{{ $ticket['usable'] ? 'Show QR ticket' : 'View ticket' }}</a>@if(!empty($ticket['pdf_url'])) <a href="{{ $ticket['pdf_url'] }}" download>Download PDF</a>@endif</p>
                                </article>
                            @empty
                                <p class="muted" data-group-empty>{{ $group === 'upcoming' ? 'No upcoming tickets.' : 'No past tickets.' }}</p>
                            @endforelse
                            <p class="muted" data-filter-empty hidden>{{ $group === 'upcoming' ? 'No upcoming tickets in this order.' : 'No past tickets in this order.' }}</p>
                        </div>
                    @endforeach
                </section>
            </div>
        </div>
    @endif</section>
</main>
</body>
</html>
