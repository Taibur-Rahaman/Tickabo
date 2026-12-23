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
    <link rel="stylesheet" href="/history-assets/history.css?v={{ $assetVersion ?? '' }}">
    <link rel="stylesheet" href="/applicant-assets/organizer-application.css?v={{ $assetVersion ?? '' }}">
    <script src="/applicant-assets/organizer-application.js?v={{ $assetVersion ?? '' }}" defer></script>
    @include('partials.theme')
</head>
<body>
<header class="bar">
    @include('partials.brand', ['page' => 'Become an organizer', 'homeHref' => '/account'])
    <div id="who" class="muted small"></div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>

<div id="banner" class="banner" hidden></div>

<main>
    {{-- Brief F point 9: hidden until the session script says otherwise, so a signed-in applicant
         never sees the sign-in card flash first and then the application status. --}}
    <section id="view-login" hidden>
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
        <div class="apply-wrap">
            <h2>Your organizer application</h2>
            <p id="noApplication" class="muted" hidden>You have not applied yet. Send your ID proof below and the Tickabo team will check it.</p>

            <div class="apply-grid">
                <div class="apply-main">
                    <div id="statusBox" class="card stack" hidden>
                        <dl class="kv">
                            <div><dt>Document</dt><dd id="statusType"></dd></div>
                            <div><dt>Status</dt><dd><span id="statusPill"></span></dd></div>
                            <div><dt>Submitted</dt><dd id="statusSubmitted"></dd></div>
                            <div id="statusReasonRow" hidden><dt>Review note</dt><dd id="statusReason"></dd></div>
                        </dl>
                        <p id="statusNote" class="muted small"></p>
                        {{-- Brief H H-F2: approved applicants open the organizer panel from here, with
                             their existing sign-in — no fresh Organizer-side sign-in is needed. --}}
                        <div class="actions">
                            <button id="openOrganizerBtn" class="btn primary" type="button" hidden>Open organizer dashboard</button>
                        </div>
                    </div>

                    <form id="uploadForm" class="card stack apply-form" autocomplete="off" hidden>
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
                </div>

                <aside class="apply-side">
                    <div class="card">
                        <h3>How it works</h3>
                        <ol class="steps">
                            <li>Send your ID proof on this page.</li>
                            <li>The Tickabo team checks it by hand and contacts you.</li>
                            <li>An admin approves your application and grants the organizer role.</li>
                            <li>Open the organizer panel from this page — no new sign-in is needed once you are approved — and start listing events.</li>
                        </ol>
                    </div>
                    <div class="card">
                        <h3>Basic rules for organizers</h3>
                        <ul class="rules">
                            <li>Your ID proof is checked by hand — approval is never automatic, and signing up alone does not make you an organizer.</li>
                            <li>Send a document in your own name — your National ID, trade licence, or another document that proves who you are.</li>
                            <li>List only real events with true details. Misleading listings can be removed.</li>
                            <li>Ticket money comes to Tickabo first; you request a payout from the organizer panel.</li>
                            <li>If your application is not approved, you can send ID proof again.</li>
                        </ul>
                    </div>
                </aside>
            </div>
        </div>
    @endif
    </section>
</main>
</body>
</html>
