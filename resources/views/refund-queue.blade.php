<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Refund requests</title>
    {{-- Refund-request queue (panels audit §5 finding 2, §10 #2). Non-secret runtime config only. --}}
    {{-- All data comes from the authenticated API after sign-in; the page itself holds nothing. --}}
    {{-- Brief F point 14: $console renders the queue inside the admin console (same 20-item grouped
         sidebar + top bar as the dashboard) at /admin/refund-requests. Without it the shared
         organizer/admin page at /refund-requests keeps its old shell. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    @if($console ?? false)
    <link rel="stylesheet" href="/panel-assets/console.css?v={{ is_file(public_path('panel-assets/console.css')) ? filemtime(public_path('panel-assets/console.css')) : 0 }}">
    @else
    <link rel="stylesheet" href="/history-assets/history.css?v={{ is_file(public_path('history-assets/history.css')) ? filemtime(public_path('history-assets/history.css')) : 0 }}">
    <link rel="stylesheet" href="/panel-assets/nav.css?v={{ is_file(public_path('panel-assets/nav.css')) ? filemtime(public_path('panel-assets/nav.css')) : 0 }}">
    <script src="/panel-assets/nav.js?v={{ is_file(public_path('panel-assets/nav.js')) ? filemtime(public_path('panel-assets/nav.js')) : 0 }}" defer></script>
    @endif
    <link rel="stylesheet" href="/refund-assets/refund-queue.css?v={{ is_file(public_path('refund-assets/refund-queue.css')) ? filemtime(public_path('refund-assets/refund-queue.css')) : 0 }}">
    <script src="/refund-assets/refund-queue.js?v={{ is_file(public_path('refund-assets/refund-queue.js')) ? filemtime(public_path('refund-assets/refund-queue.js')) : 0 }}" defer></script>
    @include('partials.theme')
</head>
<body{!! ($console ?? false) ? ' class="console-on"' : '' !!}>
{{-- Brief G item 16 (§J): on the /admin console pages the public header is gone and the admin shell
     is full-width from the first paint — the same shell as /admin. The class is server-rendered
     (not left to the page script) because the live defect was exactly that the script-driven
     switch never took effect: the whole console sat squeezed in the 480px login shell. --}}
@if(!($console ?? false))
<header class="bar">
    @include('partials.brand', ['page' => 'Refund requests'])
    <div id="who" class="muted small"></div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>
@endif

@if(!($console ?? false))
{{-- Phase 3.6 (OD-037): this page serves two roles, so its nav is role-aware. Empty for visitors; the server
     fills it with the signed-in user's OWN area only: admin links for an admin, organizer links for an
     organizer, never both ($navArea is one value). nav.js asks for it with the bearer <redacted> after sign-in. --}}
<div id="panelNav" data-panel-part class="panel-nav-slot" data-nav-source="server" {{ in_array($navArea, ['admin', 'organizer'], true) ? '' : 'hidden' }}>@if($signedIn)
    @includeWhen($navArea === 'admin', 'nav.admin')
    @includeWhen($navArea === 'organizer', 'nav.organizer')
@endif
</div>
@endif

<div id="banner" class="banner" hidden></div>

<main class="{{ ($console ?? false) ? 'shell-main' : '' }}">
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
        {{-- The console sidebar is the admin's own nav: it renders only for an admin ($navArea).
             Anyone else signed in (a customer, an organizer on the admin URL) gets the queue
             markup plain, as the old shell did — never the admin sidebar. --}}
        @if(($console ?? false) && ($navArea ?? null) === 'admin')
    <div class="console">
        @include('panel.admin-sidebar', ['active' => 'refund-requests'])

        <div class="console-main">
            @include('panel.admin-topbar')

            <div class="pages">
        @endif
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
        @if(($console ?? false) && ($navArea ?? null) === 'admin')
            </div>
        </div>
    </div>
        @endif
    @endif
    </section>
</main>
</body>
</html>
