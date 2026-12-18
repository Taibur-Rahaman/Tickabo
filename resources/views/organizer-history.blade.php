<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Organizer history</title>
    {{-- Task 17, Brief F point 7: the History page lives inside the organizer console now — the same
         sidebar, top bar and shell as the organizer dashboard — instead of the old short nav.
         Non-secret runtime config only. All data comes from the authenticated API after sign-in. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <meta name="tickabo-csv" content="{{ $csvUrl }}">
    <link rel="stylesheet" href="/panel-assets/console.css?v={{ is_file(public_path('panel-assets/console.css')) ? filemtime(public_path('panel-assets/console.css')) : 0 }}">
    <link rel="stylesheet" href="/organizer-assets/dashboard.css?v={{ is_file(public_path('organizer-assets/dashboard.css')) ? filemtime(public_path('organizer-assets/dashboard.css')) : 0 }}">
    <script src="/history-assets/history.js?v={{ is_file(public_path('history-assets/history.js')) ? filemtime(public_path('history-assets/history.js')) : 0 }}" defer></script>
    @include('partials.theme')
</head>
<body>
<header class="bar">
    @include('partials.brand', ['page' => 'History'])
    <div>
        <a href="/">Home</a>
        <span id="who" class="muted small"></span>
        <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
    </div>
</header>

<div id="banner" class="banner" role="status" aria-live="polite" hidden></div>

<main class="shell-main">
    <section id="view-login">
        <h2>Organizer sign-in</h2>
        <p class="muted">Sign in with your organizer account to see what happened on your events.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>

    <section id="view-history" data-panel-part hidden>@if($signedIn)
    {{-- The console sidebar is the organizer's own nav: it renders only for an organizer ($navArea).
         Anyone else signed in gets the history markup plain, as the old shell did — never the
         organizer sidebar. --}}
    @if(($navArea ?? null) === 'organizer')
    <div class="console">
        @include('panel.organizer-sidebar', ['active' => 'history'])

        <div class="console-main">
            @include('panel.organizer-topbar')

            <div class="pages">
    @endif
        <form id="filters" class="filters" autocomplete="off">
            <label>Event
                <select id="fEvent"><option value="">All events</option></select>
            </label>
            <label>Type of action
                <select id="fGroup">
                    <option value="">All</option>
                    <option value="approvals">Approvals</option>
                    <option value="tickets">Ticket changes</option>
                    <option value="money">Money</option>
                    <option value="staff">Staff &amp; devices</option>
                    <option value="scans">Scans</option>
                </select>
            </label>
            <label>From <input id="fFrom" type="date"></label>
            <label>To <input id="fTo" type="date"></label>
            <div class="actions">
                <button class="btn primary" type="submit">Show</button>
                <button id="csvBtn" class="btn" type="button">Download CSV</button>
            </div>
        </form>

        <h2>Scans per event</h2>
        <p class="muted small">Lifetime totals from the gate scanners (not filtered by date). Scans themselves are not listed below.</p>
        <div class="scroll">
            <table class="table" id="summaryTable">
                <thead><tr><th>Event</th><th>Status</th><th class="num">Tickets sold</th><th class="num">Validated</th><th class="num">Still unused</th><th class="num">Total scans</th></tr></thead>
                <tbody id="summaryBody"></tbody>
            </table>
        </div>

        <h2>History</h2>
        <p id="pageInfo" class="muted small"></p>
        <div class="scroll">
            <table class="table" id="historyTable">
                <thead><tr>
                    @foreach ($columns as $key => $label)
                        <th data-col="{{ $key }}">{{ $label }}</th>
                    @endforeach
                </tr></thead>
                <tbody id="historyBody"></tbody>
            </table>
        </div>
        <div class="pager">
            <button id="prevBtn" class="btn" type="button">Newer</button>
            <button id="nextBtn" class="btn" type="button">Older</button>
        </div>
        <p class="muted small">History entries come from the append-only audit log. Nobody can edit or delete them.</p>
    @if(($navArea ?? null) === 'organizer')
            </div>
        </div>
    </div>
    @endif
    @endif
    </section>
</main>
</body>
</html>
