<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Admin dashboard</title>
    {{-- Admin dashboard sample (Phase 3.4). Non-secret runtime config only. --}}
    {{-- All data comes from the authenticated API after sign-in; the page itself holds nothing. --}}
    {{-- Fix 3 (OD-043): what exists stays real. The two approval queues call their real queue APIs --}}
    {{-- (Phase 3.1 / 3.2) and show a Coming Soon card ONLY when the API answers 404 (flow not merged --}}
    {{-- yet); activity log + staff revocation are real sections on existing APIs. Only the validation --}}
    {{-- override has no list API yet, so only it stays Coming Soon. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    <link rel="stylesheet" href="/history-assets/history.css">
    <link rel="stylesheet" href="/admin-assets/admin-dashboard.css">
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

    <section id="view-dashboard" hidden>
        <h2>Admin dashboard</h2>
        <p class="muted small">Sample — the owner approves this page before the remaining sections are built. Sections you are not granted stay hidden.</p>

        <section id="section-queues" class="panel">
            <h3>Approval queues</h3>
            <p class="muted small">Pending event approvals and organizer applicants, counted live from their queues. A queue shows Coming Soon only while its flow is not merged yet.</p>
            <div class="soon-grid">
                <div id="queueApprovalsLive" class="queue-card" hidden><b>Event approvals</b><p class="muted small"><span id="approvalsCount"></span> · <a href="/admin/event-approvals">Open the queue</a></p></div>
                <div id="queueApprovalsSoon" class="soon-card"><b>Event approvals</b><span class="tag">Coming soon</span><p class="muted small">Requests to open an event, with the admin-set fee — Phase 3.1, not merged yet.</p></div>
                <div id="queueApplicantsLive" class="queue-card" hidden><b>Organizer applicants</b><p class="muted small"><span id="applicantsCount"></span> · <a href="/admin/organizer-applications">Open the queue</a></p></div>
                <div id="queueApplicantsSoon" class="soon-card"><b>Organizer applicants</b><span class="tag">Coming soon</span><p class="muted small">Organizer signups with ID proof — Phase 3.2, not merged yet.</p></div>
                {{-- Skeleton loading placeholders (audit #1): grey pulsing blocks matching the
                     queue-card shape. loadQueues shows one per queue while its first fetch
                     resolves and hides it on every exit path (live, Coming Soon, or no grant),
                     so the Coming Soon card is never shown as a loading state. --}}
                <div id="queueApprovalsSkel" class="skel-card" aria-hidden="true" hidden><div class="skel skel-line skel-w60"></div><div class="skel skel-line skel-w80"></div></div>
                <div id="queueApplicantsSkel" class="skel-card" aria-hidden="true" hidden><div class="skel skel-line skel-w60"></div><div class="skel skel-line skel-w80"></div></div>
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

        <section id="section-still-soon" class="panel">
            <h3>Still coming</h3>
            <div class="soon-grid">
                <div class="soon-card"><b>Validation override</b><span class="tag">Coming soon</span><p class="muted small">Decide a validation event by hand when a scan is disputed. No list of validation events exists yet — the override itself works by validation-event ID — so this stays Coming Soon until that list is built.</p></div>
            </div>
        </section>
    </section>
</main>
</body>
</html>
