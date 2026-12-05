<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · My account</title>
    {{-- P1 (minimal). Non-secret runtime config only: the API base. No order or ticket data is in
         this shell for an anonymous visitor; a signed-in customer gets the list rendered below,
         and after an in-page sign-in the JS fetches GET /api/orders + GET /api/tickets and renders
         the same list. Ticket codes and states only — never a QR credential. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    <link rel="stylesheet" href="/account-assets/account-ticket.css">
    <link rel="stylesheet" href="/account-assets/account.css">
    <link rel="stylesheet" href="/panel-assets/nav.css">
    <script src="/panel-assets/nav.js" defer></script>
    <script src="/account-assets/account.js" defer></script>
</head>
<body>
<header class="bar">
    <div class="brand">Tickabo · My account</div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>
{{-- Owner rule (2026-11-30): Home inside a dashboard takes the user back to the main website.
     /account had no nav at all (MISMATCH-032); it now carries the customer nav, in the page
     (hidden until sign-in) like the account-ticket page, because its links are public pages. --}}
<div id="panelNav" class="panel-nav-slot panel-nav-slot--narrow" data-nav-source="page" hidden>
    @include('nav.customer')
</div>
<div id="banner" class="banner" hidden></div>
<main>
    <section id="view-login" @if($orders !== null) hidden @endif>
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
    <section id="view-account" @if($orders === null) hidden @endif>
        <h2>Your orders</h2>
        <div id="orderList">
            @if($orders !== null)
                @forelse($orders as $order)
                    @php $orderTickets = array_values(array_filter($tickets, fn ($t) => $t['order_code'] === $order['public_code'])); @endphp
                    <article class="card" data-order="{{ $order['public_code'] }}">
                        <div class="order-head">
                            <strong>{{ $order['public_code'] }}</strong>
                            <span class="tag">{{ $order['status'] }}</span>
                        </div>
                        <p class="muted">{{ $orderTickets ? $orderTickets[0]['event']['title'] : '—' }} · {{ count($orderTickets) }} ticket(s) · {{ number_format($order['total_minor'] / 100, 2) }} {{ $order['currency'] }}</p>
                        <p class="small muted">{{ $order['created_at'] }}</p>
                        @if(!empty($order['pdf_url']))
                        <p><a href="{{ $order['pdf_url'] }}">Download tickets (PDF)</a></p>
                        @endif
                        <ul>
                            @foreach($orderTickets as $ticket)
                                <li><a href="/account/tickets/{{ $ticket['code'] }}">{{ $ticket['code'] }}</a> — {{ $ticket['ticket_type'] }} — {{ $ticket['status'] }}</li>
                            @endforeach
                        </ul>
                    </article>
                @empty
                    <p class="muted">No orders yet.</p>
                @endforelse
            @endif
            @if($orders === null)
                {{-- Skeleton loading placeholders (audit #1): grey pulsing blocks matching the
                     order-card shape. Only rendered when the server did not already render real
                     orders; account.js shows this section on sign-in, and render() replaces
                     #orderList wholesale once the first fetch resolves. --}}
                <div class="skel-card" aria-hidden="true"><div class="skel skel-line skel-w40"></div><div class="skel skel-line skel-w80"></div><div class="skel skel-line skel-w60"></div></div>
                <div class="skel-card" aria-hidden="true"><div class="skel skel-line skel-w40"></div><div class="skel skel-line skel-w80"></div><div class="skel skel-line skel-w60"></div></div>
                <div class="skel-card" aria-hidden="true"><div class="skel skel-line skel-w40"></div><div class="skel skel-line skel-w80"></div><div class="skel skel-line skel-w60"></div></div>
            @endif
        </div>
    </section>
</main>
</body>
</html>
