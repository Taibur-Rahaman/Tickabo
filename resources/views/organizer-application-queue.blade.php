<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Organizer applications</title>
    {{-- Phase 3.2 (OD-037): organizer-application review queue. Non-secret runtime config only. --}}
    {{-- All data comes from the authenticated API after sign-in; the page itself holds nothing. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <link rel="stylesheet" href="/panel-assets/console.css?v={{ \App\Support\AssetVersion::for('panel-assets/console.css') }}">
    <link rel="stylesheet" href="/history-assets/history.css?v={{ \App\Support\AssetVersion::for('history-assets/history.css') }}">
    <link rel="stylesheet" href="/panel-assets/nav.css?v={{ \App\Support\AssetVersion::for('panel-assets/nav.css') }}">
    <script src="/panel-assets/nav.js?v={{ \App\Support\AssetVersion::for('panel-assets/nav.js') }}" defer></script>
    <link rel="stylesheet" href="/applicant-assets/organizer-application-queue.css?v={{ \App\Support\AssetVersion::for('applicant-assets/organizer-application-queue.css') }}">
    <script src="/applicant-assets/organizer-application-queue.js?v={{ \App\Support\AssetVersion::for('applicant-assets/organizer-application-queue.js') }}" defer></script>
    @include('partials.theme')
</head>
{{-- Brief O: signed-in admin gets the full-width console from first paint (no public header,
     no narrow centred column); the page script toggles the same class on mount/sign-out. --}}
<body{!! ($signedIn ?? false) && ($navArea ?? null) === 'admin' ? ' class="console-on"' : '' !!}>
<header class="bar">
    @include('partials.brand', ['page' => 'Organizer applications', 'homeHref' => '/admin'])
    <div id="who" class="muted small"></div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>

<div id="panelNav" data-panel-part class="panel-nav-slot" data-nav-source="server" {{ ($navArea ?? null) === 'admin' ? '' : 'hidden' }}>@if($signedIn)
    @includeWhen(($navArea ?? null) === 'admin', 'nav.admin')
@endif
</div>

<div id="banner" class="banner" hidden></div>

<main class="shell-main">
    {{-- Brief F point 10f: hidden until the session script says otherwise, so a signed-in admin
         never sees the sign-in card flash first and then the queue. --}}
    <section id="view-login" hidden>
        <h2>Sign-in</h2>
        <p class="muted">Sign in with your admin account to review organizer applications.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>

    <section id="view-queue" data-panel-part hidden>@if($signedIn)
    @if(($navArea ?? null) === 'admin')
    <div class="console">
        @include('panel.admin-sidebar', ['active' => 'organizer-applications'])
        <div class="console-main">
            @include('panel.admin-topbar')
            <div class="pages">
    @endif
        <form id="filters" class="filters" autocomplete="off">
            <label>Status
                <select id="fStatus">
                    <option value="pending" selected>Pending</option>
                    <option value="">All</option>
                    <option value="approved">Approved</option>
                    <option value="rejected">Rejected</option>
                </select>
            </label>
            <div class="actions">
                <button class="btn primary" type="submit">Show</button>
            </div>
        </form>

        <h2>Organizer applications</h2>
        <p id="pageInfo" class="muted small"></p>
        <p class="muted small">Approving creates an organizer account for the applicant and grants the organizer role. Rejecting needs a reason and creates nothing. An application can be decided only once. Approval needs an attached ID proof — an application with no ID proof cannot be approved. Approving needs the roles grant as well as the review grant — an admin who only reviews is refused at approve time.</p>
        <div class="scroll">
            <table class="table" id="queueTable">
                <thead><tr>
                    <th>Submitted</th><th>Applicant</th><th>UID</th><th>Document type</th><th>Status</th><th>Review note</th><th>Actions</th>
                </tr></thead>
                <tbody id="queueBody"></tbody>
            </table>
        </div>
        <div class="pager">
            <button id="prevBtn" class="btn" type="button">Newer</button>
            <button id="nextBtn" class="btn" type="button">Older</button>
        </div>
    @if(($navArea ?? null) === 'admin')
            </div>
        </div>
    </div>
    @endif
    @endif
    </section>
</main>
</body>
</html>
