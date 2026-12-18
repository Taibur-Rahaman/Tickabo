<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Event approval</title>
    {{-- Organizer event-approval page (Phase 3.1, OD-037). Non-secret runtime config only. --}}
    {{-- All data comes from the authenticated API after sign-in; the page itself holds nothing. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <meta name="tickabo-event" content="{{ $eventId }}">
    <link rel="stylesheet" href="/history-assets/history.css?v={{ is_file(public_path('history-assets/history.css')) ? filemtime(public_path('history-assets/history.css')) : 0 }}">
    <link rel="stylesheet" href="/approval-assets/event-approvals.css?v={{ is_file(public_path('approval-assets/event-approvals.css')) ? filemtime(public_path('approval-assets/event-approvals.css')) : 0 }}">
    <script src="/approval-assets/event-approval.js?v={{ is_file(public_path('approval-assets/event-approval.js')) ? filemtime(public_path('approval-assets/event-approval.js')) : 0 }}" defer></script>
    @include('partials.theme')
</head>
<body>
<header class="bar">
    @include('partials.brand', ['page' => 'Event approval'])
    <div id="who" class="muted small"></div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>

<div id="banner" class="banner" hidden></div>

<main>
    <section id="view-login">
        <h2>Sign-in</h2>
        <p class="muted">Sign in with your organizer account to request approval for this event and see its status.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>

    <section id="view-status" data-panel-part hidden>@if($signedIn)
        <h2>Event approval</h2>
        <p class="muted small">Every new event needs platform approval before it can be published. Request approval below; the platform owner contacts you manually about the fee, then approves.</p>
        <div id="statusCard" class="card"></div>
        <form id="requestForm" class="stack" hidden>
            <p class="muted">No open request for this event yet.</p>
            <button class="btn primary" type="submit">Request approval</button>
        </form>
    @endif
    </section>
</main>
</body>
</html>
