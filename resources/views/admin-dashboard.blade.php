<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Admin dashboard</title>
    {{-- Admin dashboard (Phase 4 slice 1: KPI cards + event-approvals queue section on the
         existing Phase 3.4 shell). Non-secret runtime config only. All data comes from the
         authenticated API after sign-in; the page itself holds nothing. No orders/revenue
         figure is shown: there is no admin orders endpoint (D-A16), so that card is left
         out rather than faked. Sign-in still does not persist across reloads — the token
         lives in page JS memory only until the PATCH-13 login-shell + token handoff lands.
         The two approval queues call their real queue APIs (Phase 3.1 / 3.2, both merged);
         only the validation override has no list API yet, so it has no card on this page. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <link rel="stylesheet" href="/history-assets/history.css">
    <link rel="stylesheet" href="/admin-assets/admin-dashboard.css">
    <link rel="stylesheet" href="/panel-assets/nav.css">
    <script src="/panel-assets/nav.js" defer></script>
    <script src="/admin-assets/admin-dashboard.js?v={{ $assetVersion }}" defer></script>
</head>
<body>
<header class="bar">
    {{-- Owner rule (2026-11-30): Home takes the user back to the main website (ticket
         buying). The brand is the Home link, and the header carries an explicit Home link too. --}}
    <a class="brand" href="/">Tickabo · Admin dashboard</a>
    <div>
        <a href="/">Home</a>
        <span id="who" class="muted small"></span>
        <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
    </div>
</header>

{{-- Phase 4 (shared nav): the shared admin nav. Empty for visitors; the server fills it only for a signed-in
     Super Admin or Admin (nav.js asks for it with the bearer token after sign-in). Admin links only, never
     another role's. Home in the nav goes back to the main website (ticket buying). --}}
<div id="panelNav" class="panel-nav-slot" data-nav-source="server" {{ $navArea === 'admin' ? '' : 'hidden' }}>
    @includeWhen($navArea === 'admin', 'nav.admin')
</div>

<div id="banner" class="banner" hidden></div>

<main>
    <section id="view-login">
        <h2>Admin sign-in</h2>
        <p class="muted">Sign in with your Super Admin or admin account. Other accounts cannot see this dashboard.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>

    <section id="view-dashboard" data-panel-part hidden>@if($signedIn)
        <h2>Admin dashboard</h2>
        <p class="muted small">Live counts and queues from the platform. Sections you are not granted stay hidden.</p>

        <section id="section-kpis" class="panel" hidden>
            <h3>At a glance</h3>
            <p class="muted small">Real counts from the live platform — a card hides when your account may not see that number. No orders or revenue figure is shown yet: there is no admin orders endpoint, so that card is left out rather than faked.</p>
            <div class="soon-grid">
                <div id="kpiEventsCard" class="soon-card" hidden><b>Events</b><span class="kpi-num" id="kpiEvents">—</span><span class="muted small">Not cancelled</span></div>
                <div id="kpiOrganizersCard" class="soon-card" hidden><b>Organizers</b><span class="kpi-num" id="kpiOrganizers">—</span><span class="muted small">Accounts holding the organizer role</span></div>
                <div id="kpiApprovalsCard" class="soon-card" hidden><b>Event approvals pending</b><span class="kpi-num" id="kpiApprovals">—</span><span class="muted small"><a href="/admin/event-approvals">Open the queue</a></span></div>
                <div id="kpiApplicantsCard" class="soon-card" hidden><b>Organizer applicants pending</b><span class="kpi-num" id="kpiApplicants">—</span><span class="muted small"><a href="/admin/organizer-applications">Open the queue</a></span></div>
                <div id="kpiSkel" class="skel-card" aria-hidden="true" hidden><div class="skel skel-line skel-w60"></div><div class="skel skel-line skel-w80"></div></div>
            </div>
        </section>

        <section id="section-queues" class="panel">
            <h3>Approval queues</h3>
            <p class="muted small">Pending event approvals and organizer applicants, counted live from their queues.</p>
            <div class="soon-grid">
                <div id="queueApprovalsLive" class="queue-card" hidden><b>Event approvals</b><p class="muted small"><span id="approvalsCount"></span> · <a href="/admin/event-approvals">Open the queue</a></p></div>
                <div id="queueApplicantsLive" class="queue-card" hidden><b>Organizer applicants</b><p class="muted small"><span id="applicantsCount"></span> · <a href="/admin/organizer-applications">Open the queue</a></p></div>
                {{-- Skeleton loading placeholders (audit #1): grey pulsing blocks matching the
                     queue-card shape. loadQueues shows one per queue while its first fetch
                     resolves and hides it on every exit path (live or no grant),
                     so no stale card is shown as a loading state. --}}
                <div id="queueApprovalsSkel" class="skel-card" aria-hidden="true" hidden><div class="skel skel-line skel-w60"></div><div class="skel skel-line skel-w80"></div></div>
                <div id="queueApplicantsSkel" class="skel-card" aria-hidden="true" hidden><div class="skel skel-line skel-w60"></div><div class="skel skel-line skel-w80"></div></div>
            </div>
        </section>

        {{-- Phase 4 slice 1 (OD-037): the pending event-approval requests themselves, decided
             here on the dashboard — record the manual fee payment, then approve, or reject.
             Same API calls as the full queue page (/admin/event-approvals); that page stays
             the full list with its status filter. --}}
        <section id="section-approvals" class="panel" hidden>
            <h3>Event approvals</h3>
            <p class="muted small">Pending requests to open an event, with the admin-set fee. Record the manual payment first when the fee is above zero, then approve — the organizer can then publish. <a href="/admin/event-approvals">Open the full queue</a></p>
            <p id="approvalsInfo" class="muted small"></p>
            <div class="scroll">
                <table class="table" id="approvalsTable">
                    <thead><tr><th>When</th><th>Event</th><th>Organizer</th><th>Fee (৳)</th><th>Paid</th><th>Payment note</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody id="approvalsBody">
                        <tr class="skel-row" aria-hidden="true"><td colspan="8"><div class="skel skel-line"></div></td></tr>
                        <tr class="skel-row" aria-hidden="true"><td colspan="8"><div class="skel skel-line"></div></td></tr>
                        <tr class="skel-row" aria-hidden="true"><td colspan="8"><div class="skel skel-line"></div></td></tr>
                    </tbody>
                </table>
            </div>
            <div class="pager">
                <button id="approvalsPrevBtn" class="btn" type="button">Newer</button>
                <button id="approvalsNextBtn" class="btn" type="button">Older</button>
            </div>
        </section>

        {{-- OD-046: the public home page is edited on its own admin page (texts, pictures, social links, featured
             events). A link only: that page checks the home page grant itself and says so when it is missing. --}}
        <section id="section-site" class="panel">
            <h3>Public site</h3>
            <div class="soon-grid">
                <div class="queue-card"><b>Home page</b><p class="muted small">Texts, pictures, social links and featured events · <a href="/admin/homepage">Open the editor</a></p></div>
            </div>
        </section>

        {{-- Portal QA #14: the event-opening fee (GET/PUT /api/admin/platform-settings, Super Admin only)
             had an API but no UI anywhere. Super Admin only: anyone else gets 403 and the section stays hidden. --}}
        <section id="section-settings" class="panel" hidden>
            <h3>Platform settings</h3>
            <form id="feeForm" class="filters" autocomplete="off">
                <label>Event-opening fee (৳)
                    <input id="feeInput" class="input" type="number" min="0" max="100000000" step="1" aria-label="Event-opening fee in taka">
                </label>
                <div class="actions"><button class="btn primary" type="submit">Save fee</button></div>
            </form>
            <p id="feeInfo" class="muted small"></p>
        </section>

        <section id="section-users" class="panel" hidden>
            <h3>Users &amp; roles</h3>
            <form id="userSearch" class="filters" autocomplete="off">
                <label>Search
                    <input id="qUser" class="input" type="text" placeholder="Name or email" aria-label="Search users">
                </label>
                <div class="actions"><button class="btn primary" type="submit">Search</button></div>
            </form>
            <p id="usersInfo" class="muted small"></p>
            <div class="scroll">
                <table class="table" id="usersTable">
                    <thead><tr><th>Name</th><th>Email</th><th>Status</th><th>Roles</th><th>Joined</th><th>Change role</th></tr></thead>
                    <tbody id="usersBody">
                        {{-- Skeleton rows (audit #1): shown until the first fetch resolves; the
                             loader unhides this section before fetching and clears the body
                             when real rows arrive. --}}
                        <tr class="skel-row" aria-hidden="true"><td colspan="6"><div class="skel skel-line"></div></td></tr>
                        <tr class="skel-row" aria-hidden="true"><td colspan="6"><div class="skel skel-line"></div></td></tr>
                        <tr class="skel-row" aria-hidden="true"><td colspan="6"><div class="skel skel-line"></div></td></tr>
                    </tbody>
                </table>
            </div>
            <div class="pager">
                <button id="usersPrevBtn" class="btn" type="button">Newer</button>
                <button id="usersNextBtn" class="btn" type="button">Older</button>
            </div>
        </section>

        <section id="section-devices" class="panel" hidden>
            <h3>Devices</h3>
            <form id="deviceFilters" class="filters" autocomplete="off">
                <label>Status
                    <select id="fDeviceStatus">
                        <option value="">Everything</option>
                        <option value="pending" selected>Pending</option>
                        <option value="approved">Approved</option>
                        <option value="revoked">Revoked</option>
                    </select>
                </label>
                <div class="actions"><button class="btn primary" type="submit">Show</button></div>
            </form>
            <p id="devicesInfo" class="muted small"></p>
            <div class="scroll">
                <table class="table" id="devicesTable">
                    <thead><tr><th>Name</th><th>Organizer</th><th>Status</th><th>Public key</th><th>Approved</th><th>Last seen</th><th>Actions</th></tr></thead>
                    <tbody id="devicesBody">
                        {{-- Skeleton rows (audit #1): shown until the first fetch resolves; see usersBody. --}}
                        <tr class="skel-row" aria-hidden="true"><td colspan="7"><div class="skel skel-line"></div></td></tr>
                        <tr class="skel-row" aria-hidden="true"><td colspan="7"><div class="skel skel-line"></div></td></tr>
                        <tr class="skel-row" aria-hidden="true"><td colspan="7"><div class="skel skel-line"></div></td></tr>
                    </tbody>
                </table>
            </div>
            <div class="pager">
                <button id="devicesPrevBtn" class="btn" type="button">Newer</button>
                <button id="devicesNextBtn" class="btn" type="button">Older</button>
            </div>
        </section>

        <section id="section-activity" class="panel" hidden>
            <h3>Activity log</h3>
            <p id="activityInfo" class="muted small"></p>
            <div class="scroll">
                <table class="table" id="activityTable">
                    <thead><tr><th>When</th><th>Action</th><th>Result</th><th>Actor</th><th>Resource</th></tr></thead>
                    <tbody id="activityBody">
                        {{-- Skeleton rows (audit #1): shown until the first fetch resolves; see usersBody. --}}
                        <tr class="skel-row" aria-hidden="true"><td colspan="5"><div class="skel skel-line"></div></td></tr>
                        <tr class="skel-row" aria-hidden="true"><td colspan="5"><div class="skel skel-line"></div></td></tr>
                        <tr class="skel-row" aria-hidden="true"><td colspan="5"><div class="skel skel-line"></div></td></tr>
                    </tbody>
                </table>
            </div>
            <div class="pager">
                <button id="activityPrevBtn" class="btn" type="button">Newer</button>
                <button id="activityNextBtn" class="btn" type="button">Older</button>
            </div>
        </section>

        {{-- OD-047: "connect me as staff" requests from the scanner app, platform-wide. Stays hidden without the
             platform-wide staff.manage grant (the list answers 403). Organizers answer requests for their own events. --}}
        <section id="section-connect" class="panel" hidden>
            <h3>Staff connect requests</h3>
            <p class="muted small">People who signed in to the scanner app and tapped the connect button. Approve one with an event code and one of that event's gates: the phone that asked then sets itself up. To cancel someone who is already connected, revoke their assignment below.</p>
            <p id="connectInfo" class="muted small"></p>
            <div class="scroll">
                <table class="table" id="connectTable">
                    <thead><tr><th>Person</th><th>Phone</th><th>Code</th><th>Asked for</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody id="connectBody">
                        {{-- Skeleton rows (audit #1): shown until the first fetch resolves; see usersBody. --}}
                        <tr class="skel-row" aria-hidden="true"><td colspan="6"><div class="skel skel-line"></div></td></tr>
                        <tr class="skel-row" aria-hidden="true"><td colspan="6"><div class="skel skel-line"></div></td></tr>
                        <tr class="skel-row" aria-hidden="true"><td colspan="6"><div class="skel skel-line"></div></td></tr>
                    </tbody>
                </table>
            </div>
            <div class="pager">
                <button id="connectPrevBtn" class="btn" type="button">Newer</button>
                <button id="connectNextBtn" class="btn" type="button">Older</button>
            </div>
        </section>

        <section id="section-staff" class="panel" hidden>
            <h3>Staff assignments</h3>
            <p id="staffInfo" class="muted small"></p>
            <div class="scroll">
                <table class="table" id="staffTable">
                    <thead><tr><th>Staff</th><th>Event</th><th>Gate</th><th>Device</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody id="staffBody">
                        {{-- Skeleton rows (audit #1): shown until the first fetch resolves; see usersBody. --}}
                        <tr class="skel-row" aria-hidden="true"><td colspan="6"><div class="skel skel-line"></div></td></tr>
                        <tr class="skel-row" aria-hidden="true"><td colspan="6"><div class="skel skel-line"></div></td></tr>
                        <tr class="skel-row" aria-hidden="true"><td colspan="6"><div class="skel skel-line"></div></td></tr>
                    </tbody>
                </table>
            </div>
            <div class="pager">
                <button id="staffPrevBtn" class="btn" type="button">Newer</button>
                <button id="staffNextBtn" class="btn" type="button">Older</button>
            </div>
        </section>

    @endif
    </section>
</main>
</body>
</html>
