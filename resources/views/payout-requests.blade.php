<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Payout requests</title>
    {{-- Task 13 (OD-029): payout-request list for Super Admin / Admin. Non-secret runtime config only. --}}
    {{-- All data comes from the authenticated API after sign-in; the page itself holds nothing. --}}
    {{-- Brief F point 14: $console renders the list inside the admin console (same 20-item grouped
         sidebar + top bar as the dashboard) at /admin/payout-requests. Without it the page at
         /payout-requests keeps its old shell (no sidebar at all there). --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    @if($console ?? false)
    <link rel="stylesheet" href="/panel-assets/console.css?v={{ \App\Support\AssetVersion::for('panel-assets/console.css') }}">
    @else
    <link rel="stylesheet" href="/history-assets/history.css?v={{ \App\Support\AssetVersion::for('history-assets/history.css') }}">
    <link rel="stylesheet" href="/panel-assets/nav.css?v={{ \App\Support\AssetVersion::for('panel-assets/nav.css') }}">
    <script src="/panel-assets/nav.js?v={{ \App\Support\AssetVersion::for('panel-assets/nav.js') }}" defer></script>
    @endif
    <link rel="stylesheet" href="/payout-assets/payout-requests.css?v={{ \App\Support\AssetVersion::for('payout-assets/payout-requests.css') }}">
    <script src="/payout-assets/payout-requests.js?v={{ \App\Support\AssetVersion::for('payout-assets/payout-requests.js') }}" defer></script>
    @include('partials.theme')
</head>
<body{!! ($console ?? false) ? ' class="console-on"' : '' !!}>
{{-- Brief G item 16 (§J): on the /admin console pages the public header is gone and the admin shell
     is full-width from the first paint — the same shell as /admin. The class is server-rendered
     (not left to the page script) because the live defect was exactly that the script-driven
     switch never took effect: the whole console sat squeezed in the 480px login shell. --}}
@if(!($console ?? false))
<header class="bar">
    @include('partials.brand', ['page' => 'Payout requests', 'homeHref' => ($navArea ?? null) === 'admin' ? '/admin' : '/'])
    <div id="who" class="muted small"></div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>
@endif

<div id="banner" class="banner" hidden></div>

@if(!($console ?? false))
{{-- Admin nav (portal QA #14). Empty for visitors; the server fills it only for a signed-in Super Admin
     or Admin (nav.js asks for it with the bearer <redacted> after sign-in). Admin links only, never another role's. --}}
<div id="panelNav" class="panel-nav-slot" data-nav-source="server" {{ $navArea === 'admin' ? '' : 'hidden' }}>
    @includeWhen($navArea === 'admin', 'nav.admin')
</div>
@endif

<main class="{{ ($console ?? false) ? 'shell-main' : '' }}">
    <section id="view-login" hidden>
        <h2>Sign-in</h2>
        <p class="muted">Sign in with your admin account to see payout requests and record their status.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>

    <section id="view-queue" data-panel-part hidden>@if($signedIn)
        {{-- The console sidebar is the admin's own nav: it renders only for an admin ($navArea).
             Anyone else signed in gets the list markup plain, as the old shell did — never the
             admin sidebar. --}}
        @if(($console ?? false) && ($navArea ?? null) === 'admin')
    <div class="console">
        @include('panel.admin-sidebar', ['active' => 'payout-requests'])

        <div class="console-main">
            @include('panel.admin-topbar')

            <div class="pages">
        @endif
        <form id="filters" class="filters" autocomplete="off">
            <label>Status
                <select id="fStatus">
                    <option value="">All</option>
                    <option value="">All</option>
                    <option value="pending" selected>Pending</option>
                    <option value="processing">Processing</option>
                    <option value="partial">Partially disbursed</option>
                    <option value="sent">Sent</option>
                    <option value="rejected">Rejected</option>
                </select>
            </label>
            <label>Organizer
                <select id="fOrganizer"><option value="">All organizers</option></select>
            </label>
            <label>Search organizer
                <input id="fSearch" class="input" type="search" placeholder="Organizer name">
            </label>
            <div class="actions">
                <button class="btn primary" type="submit">Show</button>
            </div>
        </form>

        <h2>Payout requests</h2>
        <p id="pageInfo" class="muted small"></p>
        <p class="muted small">The money is sent by hand (bKash, Nagad or bank), outside Tickabo — no gateway payout. Record each partial or full disbursement here, or reject the remainder with a note. Balances match the organizer revenue page and the admin balance page.</p>
        <div class="scroll">
            <table class="table" id="payoutTable">
                <thead><tr>
                    <th>Requested</th><th>Organizer</th><th>Event</th>
                    <th class="num">Requested</th><th class="num">Disbursed</th><th class="num">Remaining</th><th>Method</th><th>Status</th><th>Actions</th>
                </tr></thead>
                <tbody id="payoutBody"></tbody>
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
