<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#F8FAFC">
    <meta name="robots" content="noindex">
    <title>Tickabo Gate Scanner</title>
    {{-- Non-secret runtime config. The snapshot key is the PUBLIC Ed25519 verification key (pinned). --}}
    <meta name="tickabo-version" content="{{ $version }}">
    <meta name="tickabo-api" content="{{ $apiBase }}">
    <meta name="tickabo-snapshot-key" content="{{ $snapshotPublicKey ?? '' }}">
    <meta name="tickabo-snapshot-max-hours" content="{{ $snapshotMaxHours }}">
    <link rel="manifest" href="/scanner/manifest.webmanifest">
    <link rel="icon" type="image/svg+xml" href="/scanner-assets/icon.svg">
    <link rel="apple-touch-icon" href="/scanner-assets/icon.svg">
    <link rel="stylesheet" href="/scanner-assets/app.css?v={{ $version }}">
    <script src="/scanner-assets/core.js?v={{ $version }}" defer></script>
    <script src="/scanner-assets/app.js?v={{ $version }}" defer></script>
    {{-- Brief E §2–§3: the site colours and the same logo as every other page. --}}
    @include('partials.theme', ['ui' => false])
</head>
<body>
{{-- OD-047: one-second opening card. The letters come in one by one, then STAFF. CSS alone removes it after a
     second, so it can never cover the app (even if the script fails to load). --}}
<div id="splash" class="splash" aria-hidden="true">
    <div class="flashcard">
        <div class="flash-word"><span>T</span><span>I</span><span>C</span><span>K</span><span>A</span><span>B</span><span>O</span><span>O</span></div>
        <div class="flash-sub">STAFF</div>
    </div>
</div>

{{-- OD-050 (Phase 3A staff auth): this page is a sign-in-only shell. An anonymous visitor sees the staff
     sign-in form and nothing else — no scan view, no tabs, no setup steps, no connect button, no gate-code
     form. The full app shell (scanner-app.blade.php) is fetched from GET /scanner/app with the bearer token
     after sign-in, or from the phone's cached copy when offline, and injected into #appRoot below. Signing out
     drops the cached shell and reloads this shell. --}}
<div id="banner" class="banner" hidden></div>

{{-- Phase 3A login gate (Brief A): this shell is ALL an anonymous visitor ever gets — the sign-in
     form plus the status light and words (OD-047). No scan view, camera button, manual QR input,
     tabs, setup steps, connect button or gate-code form is in this HTML. The scanner UI itself is
     GET /scanner/app, served only to a valid bearer token; the app fetches it after sign-in and
     injects it into #appRoot below (cached in IndexedDB for offline opens). --}}
<main id="loginShell">
    <header class="tk-scanner-head">@include('partials.brand', ['page' => 'Gate scanner', 'asLink' => false])</header>
    <div class="status" aria-live="polite">
        <span id="shellLight" class="light big" aria-hidden="true"></span>
        <div class="status-text">
            <div id="shellStatusTitle" class="status-title"></div>
            <div id="shellStatusDetail" class="status-detail"></div>
        </div>
    </div>
    <p id="shellStaffBox" class="step-note"></p>
    <form id="loginForm" class="stack" autocomplete="on">
        <input id="loginEmail" class="input" type="email" placeholder="ইমেইল" aria-label="ইমেইল" autocomplete="username" required>
        <input id="loginPassword" class="input" type="password" placeholder="পাসওয়ার্ড" aria-label="পাসওয়ার্ড" autocomplete="current-password" required>
        <button class="btn primary" type="submit">সাইন ইন</button>
        <p class="muted small"><a href="/reset-password">পাসওয়ার্ড ভুলে গেছো?</a></p>
    </form>
</main>
<div id="appRoot" hidden></div>
<noscript><p class="banner">স্ক্যানারের জন্য JavaScript চালু থাকতে হবে।</p></noscript>
</body>
</html>
