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
    <link rel="stylesheet" href="/history-assets/history.css?v={{ is_file(public_path('history-assets/history.css')) ? filemtime(public_path('history-assets/history.css')) : 0 }}">
    <link rel="stylesheet" href="/applicant-assets/organizer-application-queue.css?v={{ is_file(public_path('applicant-assets/organizer-application-queue.css')) ? filemtime(public_path('applicant-assets/organizer-application-queue.css')) : 0 }}">
    <script src="/applicant-assets/organizer-application-queue.js?v={{ is_file(public_path('applicant-assets/organizer-application-queue.js')) ? filemtime(public_path('applicant-assets/organizer-application-queue.js')) : 0 }}" defer></script>
    @include('partials.theme')
</head>
<body>
<header class="bar">
    @include('partials.brand', ['page' => 'Organizer applications'])
    <div id="who" class="muted small"></div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>

<div id="banner" class="banner" hidden></div>

<main>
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
    @endif
    </section>
</main>
</body>
</html>
