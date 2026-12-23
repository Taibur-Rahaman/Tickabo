<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Payment gateways</title>
    {{-- Task 27 (OD-034). Non-secret runtime config only. Every value comes from the Super Admin API after sign-in;
         the API returns booleans about credentials, never a password or a full merchant id. --}}
    {{-- Brief N item 7: this page was never migrated to the admin console — it kept the old
         history.css shell + role-nav strip, so its sidebar differed from every other admin
         page. It now renders inside the same console as the dashboard (panel.admin-sidebar
         with Payment gateways active + panel.admin-topbar), like the home page editor. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <link rel="stylesheet" href="/panel-assets/console.css?v={{ \App\Support\AssetVersion::for('panel-assets/console.css') }}">
    <link rel="stylesheet" href="/admin-assets/payment-gateways.css?v={{ \App\Support\AssetVersion::for('admin-assets/payment-gateways.css') }}">
    <link rel="stylesheet" href="/panel-assets/nav.css?v={{ \App\Support\AssetVersion::for('panel-assets/nav.css') }}">
    <script src="/panel-assets/nav.js?v={{ \App\Support\AssetVersion::for('panel-assets/nav.js') }}" defer></script>
    <script src="/admin-assets/payment-gateways.js?v={{ \App\Support\AssetVersion::for('admin-assets/payment-gateways.js') }}" defer></script>
    @include('partials.theme')
</head>
{{-- Brief O: signed-in admin gets the full-width console from first paint (no public header,
     no narrow centred column); the page script toggles the same class on mount/sign-out. --}}
<body{!! ($signedIn ?? false) && ($navArea ?? null) === 'admin' ? ' class="console-on"' : '' !!}>
<header class="bar">
    @include('partials.brand', ['page' => 'Payment gateways', 'homeHref' => '/admin'])
    <div id="who" class="muted small"></div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>

{{-- Phase 3.6 (OD-037): admin nav. Empty for visitors; the server fills it only for a signed-in Super Admin or
     Admin (nav.js asks for it with the bearer token after sign-in). Admin links only, never another role's. --}}
<div id="panelNav" data-panel-part class="panel-nav-slot" data-nav-source="server" {{ $navArea === 'admin' ? '' : 'hidden' }}>@if($signedIn)
    @includeWhen($navArea === 'admin', 'nav.admin')
@endif
</div>

<div id="banner" class="banner" hidden></div>

<main class="shell-main">
    <section id="view-login" hidden>
        <h2>Super Admin sign-in</h2>
        <p class="muted">Only a Super Admin can see or change payment gateways.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>

    <section id="view-panel" data-panel-part hidden>@if($signedIn)
    {{-- The console sidebar is the admin's own nav: it renders only for an admin ($navArea).
         Anyone else signed in gets the gateway markup plain — never the admin sidebar. --}}
    @if(($navArea ?? null) === 'admin')
    <div class="console">
        @include('panel.admin-sidebar', ['active' => 'payment-gateways'])

        <div class="console-main">
            @include('panel.admin-topbar')

            <div class="pages">
    @endif
    <section id="view-list" hidden>
        <h2>Gateways</h2>
        <p class="muted small">Sandbox first. A gateway can go live only after a passing sandbox test and with its live
            credentials re-entered. Events choose their own gateways from the enabled ones.</p>
        <div class="scroll">
            <table class="table gw-table">
                <thead><tr><th>Gateway</th><th>State</th><th>Enabled</th><th>Mode</th><th>Password</th><th>Sandbox test</th><th></th></tr></thead>
                <tbody id="listBody"></tbody>
            </table>
        </div>
    </section>

    <section id="view-edit" hidden>
        <h2 id="editTitle">Gateway</h2>
        <p id="editNote" class="muted small"></p>
        <p id="editTestNote" class="muted small"></p>
        <form id="editForm" class="grid" autocomplete="off">
            <fieldset>
                <legend>Sandbox credentials <span id="sandboxHost" class="muted small"></span></legend>
                <label><span class="cred-label"><span id="lblSandboxId">Merchant ID</span> <span id="sandboxIdState" class="muted small"></span></span>
                    <input id="sandboxMerchant" class="input" type="text" autocomplete="off" spellcheck="false" placeholder="unchanged"></label>
                <label><span class="cred-label"><span id="lblSandboxPw">Password</span> <span id="sandboxPwState" class="pw muted small"></span></span>
                    <input id="sandboxPassword" class="input" type="password" autocomplete="new-password" placeholder="re-enter to change"></label>
            </fieldset>
            <fieldset>
                <legend>Live credentials <span id="liveHost" class="muted small"></span></legend>
                <label><span class="cred-label"><span id="lblLiveId">Merchant ID</span> <span id="liveIdState" class="muted small"></span></span>
                    <input id="liveMerchant" class="input" type="text" autocomplete="off" spellcheck="false" placeholder="unchanged"></label>
                <label><span class="cred-label"><span id="lblLivePw">Password</span> <span id="livePwState" class="pw muted small"></span></span>
                    <input id="livePassword" class="input" type="password" autocomplete="new-password" placeholder="required to go live"></label>
            </fieldset>
            <fieldset>
                <legend>Settings</legend>
                <label>Mode
                    <select id="mode"><option value="sandbox">Sandbox</option><option value="live">Live</option></select></label>
                <label class="check"><input id="enabled" type="checkbox"> Enabled (global switch)</label>
                <label>Charge % (reporting only) <input id="chargePercent" class="input" type="number" min="0" max="100" step="0.01"></label>
                <label>Timeout (seconds) <input id="timeoutSeconds" class="input" type="number" min="1" max="60"></label>
                <label>Customer phone fallback <input id="phoneFallback" class="input" type="text" inputmode="tel"></label>
                <label class="check"><input id="customerPaysCharge" type="checkbox"> Customer pays the gateway charge</label>
            </fieldset>
            <div class="actions">
                <button class="btn primary" type="submit">Save</button>
                <button id="testBtn" class="btn" type="button">Test connection (sandbox)</button>
                <button id="testLiveBtn" class="btn" type="button" aria-describedby="liveTestNote">Test connection (live)</button>
                <button id="backBtn" class="btn" type="button">Back</button>
            </div>
            <p id="testResult" class="muted small"></p>
            <p id="liveTestResult" class="muted small"></p>
            <p id="liveTestNote" class="muted small">What "Test connection (live)" checks: a read-only
                transaction-status lookup against the live host, using the saved live merchant ID and an invoice
                number that can never exist. It confirms the live host is reachable and accepts the live merchant
                ID. It does not check the live password — the lookup sends no password — never charges anything,
                and never changes the mode. Save the live merchant ID and password first: the button stays
                disabled until both are stored.</p>
        </form>
    </section>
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
