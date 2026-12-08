<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Payout requests</title>
    {{-- Task 13 (OD-029): payout-request list for Super Admin / Admin. Non-secret runtime config only. --}}
    {{-- All data comes from the authenticated API after sign-in; the page itself holds nothing. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <link rel="stylesheet" href="/history-assets/history.css">
    <link rel="stylesheet" href="/payout-assets/payout-requests.css">
    <script src="/payout-assets/payout-requests.js" defer></script>
    @include('partials.theme')
</head>
<body>
<header class="bar">
    @include('partials.brand', ['page' => 'Payout requests'])
    <div id="who" class="muted small"></div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>

<div id="banner" class="banner" hidden></div>

{{-- Admin nav (portal QA #14). Empty for visitors; the server fills it only for a signed-in Super Admin
     or Admin (nav.js asks for it with the bearer <redacted> after sign-in). Admin links only, never another role's. --}}
<div id="panelNav" class="panel-nav-slot" data-nav-source="server" {{ $navArea === 'admin' ? '' : 'hidden' }}>
    @includeWhen($navArea === 'admin', 'nav.admin')
</div>

<main>
    <section id="view-login">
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
        <form id="filters" class="filters" autocomplete="off">
            <label>Status
                <select id="fStatus">
                    <option value="">All</option>
                    <option value="pending" selected>Pending</option>
                    <option value="processing">Processing</option>
                    <option value="sent">Sent</option>
                </select>
            </label>
            <label>Organizer
                <select id="fOrganizer"><option value="">All organizers</option></select>
            </label>
            <div class="actions">
                <button class="btn primary" type="submit">Show</button>
            </div>
        </form>

        <h2>Payout requests</h2>
        <p id="pageInfo" class="muted small"></p>
        <p class="muted small">The money is sent by hand (bKash, Nagad or bank), outside Tickabo. This page only records the status: Pending → Processing → Sent. A status cannot be moved back, so mark a request Sent only after the money has left.</p>
        <div class="scroll">
            <table class="table" id="payoutTable">
                <thead><tr>
                    <th>Requested</th><th>Organizer</th><th>Event</th>
                    <th class="num">Amount</th><th>Method</th><th>Status</th><th>Actions</th>
                </tr></thead>
                <tbody id="payoutBody"></tbody>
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
