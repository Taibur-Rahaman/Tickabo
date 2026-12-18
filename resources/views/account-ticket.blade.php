<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Your ticket</title>
    {{-- Task 24. Non-secret runtime config only: the public ticket code (from the URL) and the API base.
         No ticket data is in this shell; after sign-in the themed ticket HTML comes from the
         holder-only GET /api/tickets/{code}/view and is shown in the sandboxed iframe below. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <meta name="tickabo-code" content="{{ $code }}">
    <link rel="stylesheet" href="/account-assets/account-ticket.css?v={{ is_file(public_path('account-assets/account-ticket.css')) ? filemtime(public_path('account-assets/account-ticket.css')) : 0 }}">
    <link rel="stylesheet" href="/panel-assets/nav.css?v={{ is_file(public_path('panel-assets/nav.css')) ? filemtime(public_path('panel-assets/nav.css')) : 0 }}">
    <script src="/panel-assets/nav.js?v={{ is_file(public_path('panel-assets/nav.js')) ? filemtime(public_path('panel-assets/nav.js')) : 0 }}" defer></script>
    <script src="/account-assets/account-ticket.js?v={{ is_file(public_path('account-assets/account-ticket.js')) ? filemtime(public_path('account-assets/account-ticket.js')) : 0 }}" defer></script>
    @include('partials.theme')
</head>
<body>
<header class="bar">
    @include('partials.brand', ['page' => 'Your ticket'])
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>
{{-- Phase 3.6 (OD-037): customer nav. It is in the page (hidden until sign-in) because, on this URL, a signed-in
     request gets the ticket itself, not this shell, and because its links are public pages. Customer links only. --}}
<div id="panelNav" data-panel-part class="panel-nav-slot panel-nav-slot--narrow" data-nav-source="page" hidden>@if($signedIn)
    @include('nav.customer')
@endif
</div>
<div id="banner" class="banner" hidden></div>
<main>
    <p class="muted small"><a href="/locale/en?next=/account">English</a> · <a href="/locale/bn?next=/account">বাংলা</a></p>
    <section id="view-login">
        <h2>{{ app()->getLocale() === 'bn' ? 'টিকিট দেখতে সাইন ইন করুন' : 'Sign in to see your ticket' }}</h2>
        <p class="muted">This ticket belongs to its holder's account. Sign in with the account that bought it.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>
    <section id="view-ticket" data-panel-part hidden>@if($signedIn)
        <p class="order-actions"><a href="/account#tickets">← My tickets</a>@if(!empty($pdfUrl)) <a id="ticketPdfBtn" class="btn primary" href="{{ $pdfUrl }}" download>Download PDF</a>@endif</p>
        <iframe id="ticketFrame" sandbox="" title="Your ticket" style="width:100%;min-height:680px;border:0;"></iframe>
    @endif
    </section>
</main>
</body>
</html>
