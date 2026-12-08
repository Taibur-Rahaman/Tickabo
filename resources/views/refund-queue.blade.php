<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Refund requests</title>
    {{-- Refund-request queue (panels audit §5 finding 2, §10 #2). Non-secret runtime config only. --}}
    {{-- All data comes from the authenticated API after sign-in; the page itself holds nothing. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <link rel="stylesheet" href="/history-assets/history.css">
    <link rel="stylesheet" href="/refund-assets/refund-queue.css">
    <link rel="stylesheet" href="/panel-assets/nav.css">
    <script src="/panel-assets/nav.js" defer></script>
    <script src="/refund-assets/refund-queue.js" defer></script>
    @include('partials.theme')
</head>
<body>
<header class="bar">
    @include('partials.brand', ['page' => 'Refund requests'])
    <div id="who" class="muted small"></div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>

{{-- Phase 3.6 (OD-037): this page serves two roles, so its nav is role-aware. Empty for visitors; the server
     fills it with the signed-in user's OWN area only: admin links for an admin, organizer links for an
     organizer, never both ($navArea is one value). nav.js asks for it with the bearer token after sign-in. --}}
<div id="panelNav" data-panel-part class="panel-nav-slot" data-nav-source="server" {{ in_array($navArea, ['admin', 'organizer'], true) ? '' : 'hidden' }}>@if($signedIn)
    @includeWhen($navArea === 'admin', 'nav.admin')
    @includeWhen($navArea === 'organizer', 'nav.organizer')
@endif
</div>

<div id="banner" class="banner" hidden></div>

<main>
    <section id="view-login">
        <h2>Sign-in</h2>
        <p class="muted">Sign in with your organizer or admin account to see and decide refund requests.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>

    <section id="view-queue" data-panel-part hidden>@if($signedIn)
        <form id="filters" class="filters" autocomplete="off">
            <label>Status
                <select id="fStatus">
                    <option value="">All</option>
                    <option value="pending" selected>Pending</option>
                    <option value="approved">Approved</option>
                    <option value="rejected">Rejected</option>
                </select>
            </label>
            <label>Event
                <select id="fEvent"><option value="">All events</option></select>
            </label>
            <div class="actions">
                <button class="btn primary" type="submit">Show</button>
            </div>
        </form>

        <h2>Refund requests</h2>
        <p id="pageInfo" class="muted small"></p>
        <p class="muted small">Approving refunds the whole order (tickets cancelled, money returned by hand — see the refund runbook). Rejecting leaves the order paid. A request can be decided only once.</p>
        <div class="scroll">
            <table class="table" id="queueTable">
                <thead><tr>
                    <th>Requested</th><th>Order</th><th>Event</th><th>Customer</th><th>Mobile</th>
                    <th class="num">Amount</th><th>bKash TrxID</th><th>Reason</th><th>Status</th><th>Actions</th>
                </tr></thead>
                <tbody id="queueBody"></tbody>
            </table>
        </div>
        <div class="pager">
            <button id="prevBtn" class="btn" type="button">Newer</button>
            <button id="nextBtn" class="btn" type="button">Older</button>
        </div>
    @endif
    </section>
</main>
</body>
</html>
