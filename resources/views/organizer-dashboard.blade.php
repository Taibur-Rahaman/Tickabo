<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Organizer dashboard</title>
    {{-- OD-040 (sample). Non-secret runtime config only. Every event on this page comes from the authenticated
         organizer API after sign-in; the shell itself holds no data and no links to any other panel. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    <link rel="stylesheet" href="/organizer-assets/organizer-dashboard.css?v={{ $version }}">
    <script src="/organizer-assets/organizer-dashboard.js?v={{ $version }}" defer></script>
</head>
<body>
<header class="top">
    <div class="top-brand">
        <span class="wordmark">Tickabo</span>
        <span class="tag">Organizer</span>
    </div>
    <div class="top-user">
        <span id="who" class="muted small"></span>
        <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
    </div>
</header>

<div id="banner" class="banner" role="status" hidden></div>

<main>
    <section id="view-login" class="auth">
        <h1>Organizer dashboard</h1>
        <p class="lead muted">Sign in with your organizer account to see your events.</p>
        <form id="loginForm" class="card stack" autocomplete="on">
            <label class="field"><span>Email</span>
                <input id="loginEmail" class="input" type="email" autocomplete="username" required></label>
            <label class="field"><span>Password</span>
                <input id="loginPassword" class="input" type="password" autocomplete="current-password" required></label>
            <button id="loginBtn" class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small">Organizer accounts are approved by the Tickabo team before they can be used here.</p>
    </section>

    <section id="view-forbidden" class="auth" hidden>
        <p class="status-code">403</p>
        <h1>Organizer accounts only</h1>
        <p class="lead muted">This account is not an organizer account, so there is nothing to show here.</p>
        <button id="forbiddenBackBtn" class="btn" type="button">Sign in with a different account</button>
    </section>

    <section id="view-dashboard" class="dash" hidden>
        <div class="dash-main">
            <div class="page-head">
                <h1>Your events</h1>
                <div id="orgTags" class="tags"></div>
                <p id="eventsMeta" class="muted"></p>
            </div>

            <p id="eventsState" class="state muted" hidden></p>
            <ul id="eventsList" class="events"></ul>

            <section id="requestEventCard" class="soon-card" aria-disabled="true">
                <div class="soon-head">
                    <h2>Request a new event</h2>
                    <span class="tag tag-soon">Coming soon</span>
                </div>
                <p>Every new event needs platform approval and an event fee. The platform sets the fee and approves
                    each event manually. The request flow is coming next.</p>
                <button class="btn" type="button" disabled>Request approval</button>
            </section>
        </div>

        <nav class="dash-nav" aria-label="Dashboard sections">
            <ul class="nav-list">
                <li class="nav-item is-current" aria-current="page"><span>Events</span></li>
            </ul>
            <p class="nav-label muted small">Coming soon</p>
            <ul id="plannedNav" class="nav-list">
                <li class="nav-item is-soon" aria-disabled="true"><span>Ticket types</span><span class="tag tag-soon">Soon</span></li>
                <li class="nav-item is-soon" aria-disabled="true"><span>Gates</span><span class="tag tag-soon">Soon</span></li>
                <li class="nav-item is-soon" aria-disabled="true"><span>Gate codes</span><span class="tag tag-soon">Soon</span></li>
                <li class="nav-item is-soon" aria-disabled="true"><span>Staff</span><span class="tag tag-soon">Soon</span></li>
                <li class="nav-item is-soon" aria-disabled="true"><span>Orders</span><span class="tag tag-soon">Soon</span></li>
                <li class="nav-item is-soon" aria-disabled="true"><span>Scans</span><span class="tag tag-soon">Soon</span></li>
                <li class="nav-item is-soon" aria-disabled="true"><span>Ticket themes</span><span class="tag tag-soon">Soon</span></li>
                <li class="nav-item is-soon" aria-disabled="true"><span>Per-event gateways</span><span class="tag tag-soon">Soon</span></li>
            </ul>
            <p class="muted small">More sections arrive after this sample is approved.</p>
        </nav>
    </section>
</main>
</body>
</html>
