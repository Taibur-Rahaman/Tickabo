<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Become an organizer</title>
    {{-- Phase 3.2 (OD-037): organizer applicant status + ID-proof upload. Non-secret runtime config only. --}}
    {{-- All data comes from the authenticated API after sign-in; the page itself holds nothing. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <link rel="stylesheet" href="/history-assets/history.css">
    <link rel="stylesheet" href="/applicant-assets/organizer-application.css">
    <script src="/applicant-assets/organizer-application.js" defer></script>
    @include('partials.theme')
</head>
<body>
<header class="bar">
    @include('partials.brand', ['page' => 'Become an organizer'])
    <div id="who" class="muted small"></div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>

<div id="banner" class="banner" hidden></div>

<main>
    <section id="view-login">
        <h2>Sign-in</h2>
        <p class="muted">Sign in with your Tickabo account to apply to be an organizer.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>

    <section id="view-application" data-panel-part hidden>@if($signedIn)
        <h2>Your organizer application</h2>
        <p id="noApplication" class="muted" hidden>You have not applied yet. Send your ID proof below and the Tickabo team will check it.</p>

        <div id="statusBox" class="card stack" hidden>
            <dl class="kv">
                <div><dt>Document</dt><dd id="statusType"></dd></div>
                <div><dt>Status</dt><dd><span id="statusPill"></span></dd></div>
                <div><dt>Submitted</dt><dd id="statusSubmitted"></dd></div>
                <div id="statusReasonRow" hidden><dt>Review note</dt><dd id="statusReason"></dd></div>
            </dl>
            <p id="statusNote" class="muted small"></p>
        </div>

        <form id="uploadForm" class="card stack" autocomplete="off" hidden>
            <h2>Apply to be an organizer</h2>
            <p class="muted small">Send one document that proves who you are. The Tickabo team checks it by hand and contacts you. Your file is only ever shown to the team reviewing applications.</p>
            <label>Document type
                <select id="docType" class="input">
                    <option value="nid">National ID (NID)</option>
                    <option value="trade_licence">Trade licence</option>
                    <option value="other">Other document</option>
                </select>
            </label>
            <label>Document file (image or PDF, up to 10 MB)
                <input id="docFile" class="input" type="file" accept=".jpg,.jpeg,.png,.webp,.pdf" required>
            </label>
            <div class="actions">
                <button class="btn primary" type="submit">Send application</button>
            </div>
        </form>
    @endif
    </section>
</main>
</body>
</html>
