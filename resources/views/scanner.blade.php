<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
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
{{-- OD-047 opening card, shortened in Brief K: a brief flash, letters in one by one, then STAFF. CSS alone
     removes it, so it can never cover the app (even if the script fails to load). --}}
<div id="splash" class="splash" aria-hidden="true">
    <div class="flashcard">
        <div class="flash-word"><span>T</span><span>I</span><span>C</span><span>K</span><span>A</span><span>B</span><span>O</span></div>
        <div class="flash-sub">STAFF</div>
        <div class="flash-progress" aria-hidden="true"><span></span></div>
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
@php $bn = app()->getLocale() === 'bn'; @endphp
<main id="loginShell">
    <header class="tk-scanner-head">@include('partials.brand', ['page' => 'Gate scanner', 'homeHref' => '/scanner'])
        {{-- Brief K: EN default like the rest of the site, বাংলা one tap away (the signed-in scanner
             screens stay Bangla for gate staff; the sign-in shell follows the site language). --}}
        @if($bn)
            <a href="/locale/en?next=/scanner" data-locale-switch="en" lang="en">English</a>
        @else
            <a href="/locale/bn?next=/scanner" data-locale-switch="bn" lang="bn">বাংলা</a>
        @endif
    </header>
    <div class="status" aria-live="polite">
        <span id="shellLight" class="light big" aria-hidden="true"></span>
        <div class="status-text">
            <div id="shellStatusTitle" class="status-title"></div>
            <div id="shellStatusDetail" class="status-detail"></div>
        </div>
    </div>
    {{-- Brief K: what the light colours mean, in words next to the light. --}}
    <p class="light-legend">
        <span><i class="light red" aria-hidden="true"></i>{{ $bn ? 'লাল: আপনার পদক্ষেপ দরকার' : 'Red: action needed' }}</span>
        <span><i class="light yellow" aria-hidden="true"></i>{{ $bn ? 'হলুদ: অপেক্ষা করুন' : 'Yellow: waiting' }}</span>
        <span><i class="light blue" aria-hidden="true"></i>{{ $bn ? 'নীল: সেটআপ চলছে' : 'Blue: setting up' }}</span>
        <span><i class="light green" aria-hidden="true"></i>{{ $bn ? 'সবুজ: প্রস্তুত' : 'Green: ready' }}</span>
    </p>
    <p id="shellStaffBox" class="step-note"></p>
    <form id="loginForm" class="stack" autocomplete="on">
        <label for="loginEmail">{{ __('public.sc_email') }} <input id="loginEmail" name="staff-email" class="input" type="email" placeholder="you@example.com" autocomplete="section-scanner username" required></label>
        <label for="loginPassword">{{ __('public.sc_password') }} <input id="loginPassword" name="staff-password" class="input" type="password" placeholder="{{ __('public.sc_password') }}" autocomplete="section-scanner current-password" required></label>
        <button class="btn primary" type="submit">{{ __('public.sc_sign_in') }}</button>
        <p class="muted small"><a href="/reset-password">{{ __('public.sc_forgot') }}</a></p>
    </form>
</main>
<div id="appRoot" hidden></div>
<noscript><p class="banner">{{ __('public.sc_noscript') }}</p></noscript>
</body>
</html>
