<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Event approvals</title>
    {{-- Event-approval queue (Phase 3.1, OD-037). Non-secret runtime config only. --}}
    {{-- All data comes from the authenticated API after sign-in; the page itself holds nothing. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <link rel="stylesheet" href="/history-assets/history.css?v={{ is_file(public_path('history-assets/history.css')) ? filemtime(public_path('history-assets/history.css')) : 0 }}">
    <link rel="stylesheet" href="/approval-assets/event-approvals.css?v={{ is_file(public_path('approval-assets/event-approvals.css')) ? filemtime(public_path('approval-assets/event-approvals.css')) : 0 }}">
    <script src="/approval-assets/event-approvals.js?v={{ is_file(public_path('approval-assets/event-approvals.js')) ? filemtime(public_path('approval-assets/event-approvals.js')) : 0 }}" defer></script>
    @include('partials.theme')
</head>
<body>
<header class="bar">
    @include('partials.brand', ['page' => 'Event approvals'])
    <div id="who" class="muted small"></div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>

<div id="banner" class="banner" hidden></div>

<main>
    {{-- Brief G item 33 (§N13): hidden until the session script says otherwise, so a signed-in admin
         never sees the sign-in card first and then the queue. --}}
    <section id="view-login" hidden>
        <h2>Sign-in</h2>
        <p class="muted">Sign in with your admin account to see and decide event-approval requests.</p>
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
            <div class="actions">
                <button class="btn primary" type="submit">Show</button>
            </div>
        </form>

        <h2>Event-approval requests</h2>
        <p id="pageInfo" class="muted small"></p>
        <p class="muted small">The fee is paid manually (sorted by talking); record the payment first (bKash TrxID or &ldquo;cash/manual&rdquo;), then approve. A request with a fee above zero cannot be approved until the payment is recorded. A request can be decided only once.</p>
        <div class="scroll">
            <table class="table" id="queueTable">
                <thead><tr>
                    <th>Requested</th><th>UID</th><th>Event</th><th>Organizer</th><th class="num">Fee (BDT)</th><th>Fee paid</th><th>Payment note</th><th>Status</th><th>Review reason</th><th>Actions</th>
                </tr></thead>
                <tbody id="queueBody">
                    {{-- Skeleton loading placeholders (audit #1): grey pulsing blocks matching
                         the queue-row shape, shown until the first fetch resolves. The queue
                         view is unhidden before loadQueue runs, and loadQueue clears this body
                         (body.textContent = '') when real rows arrive. --}}
                    <tr class="skel-row" aria-hidden="true"><td colspan="10"><div class="skel skel-line"></div></td></tr>
                    <tr class="skel-row" aria-hidden="true"><td colspan="10"><div class="skel skel-line"></div></td></tr>
                    <tr class="skel-row" aria-hidden="true"><td colspan="10"><div class="skel skel-line"></div></td></tr>
                </tbody>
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
