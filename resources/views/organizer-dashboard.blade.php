<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Organizer</title>
    {{-- Phase 3.3. Non-secret runtime config only. Everything shown after sign-in comes from the authenticated
         /api/organizer/* endpoints. The two "signed-in" metas are only present on the response to a request that
         carried an organizer's bearer token (see OrganizerDashboardController). --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <meta name="tickabo-panel" content="{{ $panelUrl }}">
    {{-- PATCH-13: both URLs share one markup, so session.js always mounts from /organizer (an event page that is
         someone else's answers 403, which must not stop the dashboard itself from mounting). --}}
    <meta name="tickabo-mount" content="{{ $panelUrl }}">
    @if ($eventCode)
        <meta name="tickabo-event-code" content="{{ $eventCode }}">
    @endif
    @if ($signedIn)
        <meta name="tickabo-signed-in" content="1">
    @endif
    @if ($eventId)
        <meta name="tickabo-event-id" content="{{ $eventId }}">
    @endif
    <link rel="stylesheet" href="/organizer-assets/dashboard.css">
    <link rel="stylesheet" href="/panel-assets/nav.css">
    <script src="/panel-assets/nav.js" defer></script>
    <script src="/organizer-assets/dashboard.js?v={{ $assetVersion }}" defer></script>
</head>
<body>
{{-- The bar and the message strip stay on screen together, so a result is visible wherever the page is scrolled. --}}
<div class="top">
    <header class="bar">
        {{-- Owner rule (2026-11-30): Home takes the user back to the main website (ticket
             buying). The brand is the Home link, and the header carries an explicit Home link
             too; dashboard.js must not hijack either back into the panel. --}}
        <a class="brand" id="homeLink" href="/">Tickabo <span class="pill">Organizer</span></a>
        <div class="bar-right">
            <a id="homeNavLink" href="/">Home</a>
            <span id="who" class="muted small"></span>
            <button id="logoutBtn" class="btn ghost" type="button" hidden>Sign out</button>
        </div>
    </header>
    {{-- Phase 4 (shared nav): the shared organizer nav. Empty for visitors; the server fills it only for a
         signed-in organizer (nav.js asks for it with the bearer token after sign-in). Organizer links only,
         never another role's. Home in the nav goes back to the main website (ticket buying). --}}
    <div id="panelNav" class="panel-nav-slot" data-nav-source="server" {{ $navArea === 'organizer' ? '' : 'hidden' }}>
        @includeWhen($navArea === 'organizer', 'nav.organizer')
    </div>
    <div id="banner" class="banner" role="status" aria-live="polite" hidden></div>
</div>

<main>
    {{-- ---------------------------------------------------------------- sign-in --}}
    <section id="view-login" class="narrow">
        <h1>Run your events from one place.</h1>
        <p class="lead muted">Sign in with your organizer account.</p>
        <form id="loginForm" class="card stack" autocomplete="on">
            <label>Email <input id="loginEmail" class="input" type="email" autocomplete="username" required></label>
            <label>Password <input id="loginPassword" class="input" type="password" autocomplete="current-password" required></label>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small">You stay signed in on this browser until you sign out (or the sign-in expires).</p>
    </section>

    {{-- ---------------------------------------------------------------- dashboard --}}
    <section id="view-dashboard" data-panel-part hidden>@if($signedIn)
        <h1>Your events</h1>
        <p id="eventsInfo" class="lead muted"></p>

        {{-- Phase 4 first slice: KPI cards, real counts only, filled by dashboard.js from
             GET /api/organizer/stats. No demo numbers: every value starts as "—" and is
             replaced by a real count (0 where nothing exists yet); the check-in rate stays
             "—" while no ticket is sold. These are display-only, never buttons. --}}
        <div class="tiles" id="kpiTiles" aria-label="Overview">
            <div class="tile"><b id="kpiRevenue">—</b><span>Revenue (paid orders)</span></div>
            <div class="tile"><b id="kpiSold">—</b><span>Tickets sold</span></div>
            <div class="tile"><b id="kpiUpcoming">—</b><span>Upcoming events</span></div>
            <div class="tile"><b id="kpiCheckin">—</b><span>Check-in rate</span></div>
        </div>

        <div class="layout">
            <div>
                {{-- Skeleton loading placeholders (audit #1): grey pulsing blocks matching the
                     event-card shape, shown until the first fetch resolves. The dashboard view
                     is shown before loadEvents runs, and loadEvents clears this list
                     (list.textContent = '') when real events arrive. --}}
                <ul id="eventList" class="event-list" aria-label="Your events">
                    <li class="skel-event" aria-hidden="true"><div class="skel skel-line skel-w40"></div><div class="skel skel-line skel-w80"></div></li>
                    <li class="skel-event" aria-hidden="true"><div class="skel skel-line skel-w40"></div><div class="skel skel-line skel-w80"></div></li>
                    <li class="skel-event" aria-hidden="true"><div class="skel skel-line skel-w40"></div><div class="skel skel-line skel-w80"></div></li>
                </ul>
                <p id="eventsEmpty" class="empty" hidden>No events yet. Create your first draft with the form on this page.</p>
            </div>

            <aside class="stack">
                <form id="createForm" class="card stack" autocomplete="off">
                    <h2>Create an event</h2>
                    <p class="muted small">Saved as a draft. Nobody can see or buy it yet. An approval request is filed automatically when the draft is created.</p>
                    <label id="createOrgRow" hidden>Organizer <select id="createOrg" class="input"></select></label>
                    <label>Title <input id="createTitle" class="input" type="text" maxlength="200" required></label>
                    <label>Venue <input id="createVenue" class="input" type="text" maxlength="200"></label>
                    <label>Starts <input id="createStarts" class="input" type="datetime-local" required></label>
                    <label>Ends <input id="createEnds" class="input" type="datetime-local" required></label>
                    {{-- OD-046: where the event is listed on the public home page. The list is Event::CATEGORIES. --}}
                    <label>Category (optional)
                        <select id="createCategory" class="input">
                            <option value="">No category</option>
                            @foreach (\App\Modules\Events\Models\Event::CATEGORIES as $category)
                                <option value="{{ $category }}">{{ ucfirst($category) }}</option>
                            @endforeach
                        </select>
                    </label>
                    <p class="muted small">Times are in this device's time zone.</p>
                    <button class="btn primary" type="submit">Create draft</button>
                </form>

                <div class="card" id="approvalCard">
                    <h2>Approval, then publish</h2>
                    <p class="muted small">Creating an event files an approval request automatically. Once it is approved, publish the event from the event list below — it then appears on the public home page for ticket buyers.</p>
                </div>

                <div class="card" id="payoutCard">
                    <h2>Payouts</h2>
                    <p class="muted small">Ask for your ticket sales to be paid out, and see past payouts.</p>
                    <form id="payoutForm" class="stack" autocomplete="off">
                        <label>Amount (৳) <input id="payoutAmount" class="input" type="number" min="1" step="0.01" required></label>
                        <label>Method <input id="payoutMethod" class="input" type="text" maxlength="255" placeholder="bKash, Nagad or bank" required></label>
                        <label>Account details <input id="payoutDetails" class="input" type="text" maxlength="500" placeholder="Wallet or account number (optional)"></label>
                        <label>Event <select id="payoutEvent" class="input"></select></label>
                        <button class="btn primary" type="submit">Request a payout</button>
                    </form>
                    <p class="muted small">Requests are paid by hand — this records the request only.</p>
                    {{-- Skeleton loading placeholders (audit #1): grey pulsing blocks matching the
                         payout-row shape; loadPayouts clears this list when real rows arrive. --}}
                    <ul id="payoutList" class="payout-list" aria-label="Past payout requests">
                        <li class="skel-payout" aria-hidden="true"><div class="skel skel-line skel-w60"></div><div class="skel skel-line skel-w80"></div></li>
                        <li class="skel-payout" aria-hidden="true"><div class="skel skel-line skel-w60"></div><div class="skel skel-line skel-w80"></div></li>
                    </ul>
                    <p id="payoutsEmpty" class="empty" hidden>No payout requests yet.</p>
                </div>

                {{-- Phase 4 (D-O10): the Staff Connection Requests inbox — read-only. The same rows as the per-event
                     Staff tab and the admin list, across all of this organizer's events. A request shows up here
                     when the person opened one of your events' staff links, has worked one of your events before,
                     or shows you the code on their phone. Answering happens from the event's Staff tab, not here. --}}
                <div class="card" id="inboxCard">
                    <h2>Staff connection requests</h2>
                    <p class="muted small">People who signed in to the scanner app and tapped the connect button, for any of your events. A first-time request from the plain scanner, with no event and no code, is only visible to the platform admin.</p>
                    <form id="inboxFind" class="inline" autocomplete="off">
                        <label>Code on the person's phone <input id="inboxCode" class="input mono" type="text" maxlength="12" placeholder="SC-XXXXXX" spellcheck="false" autocapitalize="characters"></label>
                        <button class="btn" type="submit">Find request</button>
                        <button id="inboxRefresh" class="btn ghost" type="button">Refresh</button>
                    </form>
                    <div class="scroll">
                        <table class="table">
                            <thead><tr><th>Person</th><th>Event</th><th>Phone</th><th>Code</th><th>Asked</th><th>Status</th><th></th></tr></thead>
                            <tbody id="inboxBody">
                                <tr class="skel-row" aria-hidden="true"><td colspan="7"><div class="skel skel-line"></div></td></tr>
                            </tbody>
                        </table>
                    </div>
                    <p id="inboxInfo" class="muted small"></p>
                    <p class="muted small">To answer a request, open its event and use the Staff tab there. A request with no event yet is answered from any of your events' Staff tabs with the code on the person's phone.</p>
                </div>
            </aside>
        </div>
    @endif
    </section>

    {{-- ---------------------------------------------------------------- one event --}}
    <section id="view-event" data-panel-part hidden>@if($signedIn)
        <p><a id="backLink" class="back" href="{{ $panelUrl }}">All events</a></p>
        <h1 id="evTitle"></h1>
        <p class="tags">
            <span id="evCode" class="pill mono"></span>
            <span id="evStatus" class="pill"></span>
        </p>
        <p id="evMeta" class="lead muted"></p>
        {{-- MISMATCH-047: publishing lives here, wired to the existing publish / approval-request
             endpoints by dashboard.js (renderPublishCard). No button here is ever dead: every
             control shown is backed by an API that exists and is called. --}}
        <div class="card" id="publishCard">
            <h2>Publishing</h2>
            <p id="publishStatus" class="muted small"></p>
            <div id="publishActions" class="actions"></div>
        </div>
        {{-- OD-046: the event's home page category. Saved through the existing PATCH /api/organizer/events/{event}. --}}
        <form id="categoryForm" class="card inline" autocomplete="off">
            <label>Home page category
                <select id="evCategory" class="input">
                    <option value="">No category</option>
                    @foreach (\App\Modules\Events\Models\Event::CATEGORIES as $category)
                        <option value="{{ $category }}">{{ ucfirst($category) }}</option>
                    @endforeach
                </select>
            </label>
            <button class="btn" type="submit">Save category</button>
            <span class="muted small">Decides which category filter on the public home page shows this event. With no category it is listed under all events only.</span>
        </form>

        <nav id="tabs" class="tabs" aria-label="Event sections">
            <button type="button" class="tab" data-tab="types">Ticket types</button>
            <button type="button" class="tab" data-tab="gates">Gates</button>
            <button type="button" class="tab" data-tab="codes">Gate Codes</button>
            <button type="button" class="tab" data-tab="staff">Staff</button>
            <button type="button" class="tab" data-tab="orders">Orders &amp; tickets</button>
            <button type="button" class="tab" data-tab="scans">Scans</button>
            <button type="button" class="tab" data-tab="theme">Ticket theme</button>
            <button type="button" class="tab" data-tab="gateways">Payment gateways</button>
        </nav>

        {{-- ticket types --}}
        <div class="panel" id="panel-types" hidden>
            <h2>Ticket types</h2>
            <p id="typesTotals" class="muted small"></p>
            <div class="scroll">
                <table class="table">
                    <thead><tr><th>Name</th><th>Status</th><th class="num">Price</th><th class="num">Total</th><th class="num">Sold</th><th class="num">Held</th><th class="num">Left</th><th class="num">Max per order</th><th>On sale</th><th></th></tr></thead>
                    <tbody id="typesBody"></tbody>
                </table>
            </div>
            <form id="typeEditForm" class="card grid" autocomplete="off" hidden>
                <h3 id="typeEditTitle" class="span"></h3>
                <label>Price (৳) <input id="typeEditPrice" class="input" type="number" min="0" step="0.01" required></label>
                <label>Total quantity <input id="typeEditTotal" class="input" type="number" min="0" step="1" required></label>
                <label>Max per order <input id="typeEditMax" class="input" type="number" min="1" step="1" required></label>
                <label>Sale starts <input id="typeEditStarts" class="input" type="datetime-local"></label>
                <label>Sale ends <input id="typeEditEnds" class="input" type="datetime-local"></label>
                <p class="muted small span">Price and sale dates can only change before anything is sold or held. Quantity can go up any time.</p>
                <div class="actions span">
                    <button class="btn primary" type="submit">Save changes</button>
                    <button id="typeEditCancel" class="btn ghost" type="button">Cancel</button>
                </div>
            </form>
            <form id="typeForm" class="card grid" autocomplete="off">
                <h3 class="span">Add a ticket type</h3>
                <label>Name <input id="typeName" class="input" type="text" maxlength="100" required></label>
                <label>Price (৳, 0 for free) <input id="typePrice" class="input" type="number" min="0" step="0.01" required></label>
                <label>Quantity <input id="typeTotal" class="input" type="number" min="1" step="1" required></label>
                <label>Max per order <input id="typeMax" class="input" type="number" min="1" step="1" placeholder="Default"></label>
                <label>Sale starts <input id="typeStarts" class="input" type="datetime-local"></label>
                <label>Sale ends <input id="typeEnds" class="input" type="datetime-local"></label>
                <p class="muted small span">A ticket type needs sale dates before its event can go on sale.</p>
                <div class="actions span"><button class="btn primary" type="submit">Add ticket type</button></div>
            </form>
        </div>

        {{-- gates --}}
        <div class="panel" id="panel-gates" hidden>
            <h2>Gates</h2>
            <p class="muted small">Each entrance where tickets are scanned. A gate that has been used can be closed, not deleted.</p>
            <div class="scroll">
                <table class="table">
                    <thead><tr><th>Gate</th><th>Status</th><th></th></tr></thead>
                    <tbody id="gatesBody"></tbody>
                </table>
            </div>
            <form id="gateForm" class="card inline" autocomplete="off">
                <label>New gate <input id="gateName" class="input" type="text" maxlength="100" placeholder="e.g. North entrance" required></label>
                <button class="btn primary" type="submit">Add gate</button>
            </form>
        </div>

        {{-- gate codes --}}
        <div class="panel" id="panel-codes" hidden>
            <h2>Gate Codes</h2>
            <p class="muted small">One code per gate. Give it to the people scanning there: they sign in on the scanner and type it once. A new code for a gate replaces the old one for new joins.</p>
            <div id="codeReveal" class="card reveal" hidden>
                <p class="small">Gate Code for <strong id="codeRevealGate"></strong>. It is shown once, so copy it now.</p>
                <p id="codeRevealCode" class="code mono"></p>
                <p class="small muted">Scanner: <span id="codeRevealUrl" class="mono"></span></p>
                <div class="actions">
                    <button id="codeCopyBtn" class="btn" type="button">Copy code</button>
                    <button id="codeHideBtn" class="btn ghost" type="button">Done</button>
                </div>
            </div>
            <div class="scroll">
                <table class="table">
                    <thead><tr><th>Gate</th><th>Status</th><th>Expires</th><th class="num">Joined</th><th>Issued</th><th></th></tr></thead>
                    <tbody id="codesBody"></tbody>
                </table>
            </div>
            <form id="codeForm" class="card inline" autocomplete="off">
                <label>Gate <select id="codeGate" class="input" required></select></label>
                <label>Expires (optional) <input id="codeExpires" class="input" type="datetime-local"></label>
                <button class="btn primary" type="submit">Issue code</button>
            </form>
        </div>

        {{-- staff --}}
        <div class="panel" id="panel-staff" hidden>
            <h2>Staff</h2>
            <p class="muted small">People who can scan tickets at this event. Staff only scan; they cannot open this panel. The quick way to add someone is a Gate Code.</p>
            {{-- OD-047: people who tapped "connect as staff" in the scanner app. Approving one picks the gate; their phone then sets itself up. --}}
            <div id="connectBox" class="card">
                <h3>Connect requests</h3>
                <p class="muted small">People who signed in to the scanner app and tapped the connect button. Pick a gate and approve: their phone sets itself up for that gate, with nothing to type. A request shows up here when the person opened this event's staff link, has worked one of your events before, or shows you the code on their phone.</p>
                <p class="small">Staff link for this event: <span id="connectLink" class="mono"></span> <button id="connectLinkCopy" class="btn small" type="button">Copy link</button></p>
                <form id="connectFind" class="inline" autocomplete="off">
                    <label>Code on the person's phone <input id="connectCode" class="input mono" type="text" maxlength="12" placeholder="SC-XXXXXX" spellcheck="false" autocapitalize="characters"></label>
                    <button class="btn" type="submit">Find request</button>
                    <button id="connectRefresh" class="btn ghost" type="button">Refresh</button>
                </form>
                <div class="scroll">
                    <table class="table">
                        <thead><tr><th>Person</th><th>Phone</th><th>Code</th><th>Asked</th><th>Gate</th><th></th></tr></thead>
                        <tbody id="connectBody"></tbody>
                    </table>
                </div>
            </div>
            <p id="staffInfo" class="muted small"></p>
            <div class="scroll">
                <table class="table">
                    <thead><tr><th>Person</th><th>Gate</th><th>Device</th><th>Status</th><th>Shift</th><th></th></tr></thead>
                    <tbody id="staffBody"></tbody>
                </table>
            </div>
            <div class="pager"><button id="staffPrev" class="btn" type="button">Newer</button><button id="staffNext" class="btn" type="button">Older</button></div>
            <form id="staffForm" class="card grid" autocomplete="off">
                <h3 class="span">Add staff by hand</h3>
                <label>Person <select id="staffUser" class="input"></select></label>
                <label>Or their Tickabo account ID <input id="staffUserId" class="input mono" type="text" placeholder="xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx"></label>
                <label>Gate <select id="staffGate" class="input" required></select></label>
                <label>Device <select id="staffDevice" class="input" required></select></label>
                <label>Shift starts (optional) <input id="staffStarts" class="input" type="datetime-local"></label>
                <label>Shift ends (optional) <input id="staffEnds" class="input" type="datetime-local"></label>
                <p class="muted small span">The person needs a staff account and the device must be approved for your organizer.</p>
                <div class="actions span"><button class="btn primary" type="submit">Add staff</button></div>
            </form>
        </div>

        {{-- orders + tickets --}}
        <div class="panel" id="panel-orders" hidden>
            <h2>Orders</h2>
            <form id="ordersFilter" class="inline" autocomplete="off">
                <label>Status
                    <select id="ordersStatus" class="input">
                        <option value="">All</option>
                        <option value="paid">Paid</option>
                        <option value="pending_payment">Awaiting payment</option>
                        <option value="payment_review">In review</option>
                        <option value="payment_failed">Payment failed</option>
                        <option value="expired">Expired</option>
                        <option value="cancelled">Cancelled</option>
                        <option value="refunded">Refunded</option>
                    </select>
                </label>
            </form>
            <p id="ordersInfo" class="muted small"></p>
            <div class="scroll">
                <table class="table">
                    <thead><tr><th>Order</th><th>Status</th><th class="num">Total</th><th>Customer</th><th>Placed</th><th>Paid</th></tr></thead>
                    <tbody id="ordersBody">
                        {{-- Skeleton rows (audit #1): grey pulsing blocks matching the order-row
                             shape. The panel is unhidden before its loader runs, and rows() clears
                             this body when real rows arrive. --}}
                        <tr class="skel-row" aria-hidden="true"><td colspan="6"><div class="skel skel-line"></div></td></tr>
                        <tr class="skel-row" aria-hidden="true"><td colspan="6"><div class="skel skel-line"></div></td></tr>
                        <tr class="skel-row" aria-hidden="true"><td colspan="6"><div class="skel skel-line"></div></td></tr>
                    </tbody>
                </table>
            </div>
            <div class="pager"><button id="ordersPrev" class="btn" type="button">Newer</button><button id="ordersNext" class="btn" type="button">Older</button></div>

            <h2>Tickets</h2>
            <p id="ticketsInfo" class="muted small"></p>
            <div class="scroll">
                <table class="table">
                    <thead><tr><th>Ticket</th><th>Type</th><th>Holder</th><th>Status</th><th>Order</th><th>Issued</th><th>Used</th></tr></thead>
                    <tbody id="ticketsBody">
                        {{-- Skeleton rows (audit #1): grey pulsing blocks matching the ticket-row
                             shape; cleared by rows() when real rows arrive. --}}
                        <tr class="skel-row" aria-hidden="true"><td colspan="7"><div class="skel skel-line"></div></td></tr>
                        <tr class="skel-row" aria-hidden="true"><td colspan="7"><div class="skel skel-line"></div></td></tr>
                        <tr class="skel-row" aria-hidden="true"><td colspan="7"><div class="skel skel-line"></div></td></tr>
                    </tbody>
                </table>
            </div>
            <div class="pager"><button id="ticketsPrev" class="btn" type="button">Earlier</button><button id="ticketsNext" class="btn" type="button">Later</button></div>
        </div>

        {{-- scans + stats --}}
        <div class="panel" id="panel-scans" hidden>
            <h2>Scans</h2>
            <div id="statsTiles" class="tiles"></div>
            <div class="scroll">
                <table class="table">
                    <thead><tr><th>Gate</th><th>Status</th><th class="num">Let in</th></tr></thead>
                    <tbody id="statsGatesBody"></tbody>
                </table>
            </div>
            <form id="scansFilter" class="inline" autocomplete="off">
                <label>Result
                    <select id="scansResult" class="input">
                        <option value="">All</option>
                        <option value="valid">Let in</option>
                        <option value="already_used">Already used</option>
                        <option value="invalid">Not a valid ticket</option>
                        <option value="wrong_event">Wrong event</option>
                        <option value="ticket_not_active">Ticket not active</option>
                        <option value="review_required">Needs review</option>
                        <option value="event_ended">Event ended</option>
                    </select>
                </label>
                <label>Gate <select id="scansGate" class="input"><option value="">All gates</option></select></label>
            </form>
            <p id="scansInfo" class="muted small"></p>
            <div class="scroll">
                <table class="table">
                    <thead><tr><th>When</th><th>Ticket</th><th>Result</th><th>Gate</th><th>Scanned by</th><th>Device</th><th>Mode</th></tr></thead>
                    <tbody id="scansBody"></tbody>
                </table>
            </div>
            <div class="pager"><button id="scansPrev" class="btn" type="button">Newer</button><button id="scansNext" class="btn" type="button">Older</button></div>
        </div>

        {{-- ticket theme --}}
        <div class="panel" id="panel-theme" hidden>
            <h2>Ticket theme</h2>
            <p class="muted small">How this event's tickets look — one design per ticket category, so VIP buyers see the VIP design and General buyers the General one. Saving a design changes that category only; other categories keep theirs. It changes the look only, for tickets already issued too. The QR code never changes.</p>
            <form id="themeForm" class="stack" autocomplete="off">
                <label>Ticket category <select id="themeClass" class="input" aria-label="Ticket category"></select></label>
                <label>Or a new category name <input id="themeClassCustom" class="input" type="text" maxlength="100" placeholder="e.g. Student" aria-label="New category name"></label>
                <p id="themeClassSaved" class="muted small"></p>
                <div id="themeChoices" class="choices" role="radiogroup" aria-label="Theme"></div>
                <div id="themeCustom" class="card grid" hidden>
                    <label>Main colour <input id="themePrimary" class="input color" type="color" value="#111827"></label>
                    <label>Accent colour <input id="themeAccent" class="input color" type="color" value="#2563EB"></label>
                    <label>Layout <select id="themeLayout" class="input"></select></label>
                </div>
                <div class="actions"><button class="btn primary" type="submit">Save theme</button></div>
            </form>
            <form id="bannerForm" class="card stack" autocomplete="off">
                <h3>Banner or logo</h3>
                <p id="bannerInfo" class="muted small"></p>
                <input id="bannerFile" class="input" type="file" accept="image/png,image/jpeg,image/webp" aria-label="Banner image">
                <div class="actions">
                    <button class="btn" type="submit">Upload banner</button>
                    <button id="bannerRemove" class="btn ghost" type="button" hidden>Remove banner</button>
                </div>
            </form>
            <h3>Preview</h3>
            <p class="muted small">The preview shows the category picked above.</p>
            <iframe id="themePreview" class="preview" sandbox="" title="Ticket preview"></iframe>
        </div>

        {{-- payment gateways --}}
        <div class="panel" id="panel-gateways" hidden>
            <h2>Payment gateways</h2>
            <p class="muted small">Which payment methods buyers can use for this event. An event with paid tickets needs at least one before it can go on sale.</p>
            <p id="gatewaysOffered" class="small"></p>
            <form id="gatewaysForm" class="card stack" autocomplete="off">
                <div id="gatewaysChoices" class="stack"></div>
                <p id="gatewaysNote" class="muted small" hidden></p>
                <div class="actions"><button id="gatewaysSave" class="btn primary" type="submit">Save payment gateways</button></div>
            </form>
        </div>
    @endif
    </section>
</main>

{{-- One shared dialog for every action that needs a written reason (revoking a Gate Code or a staff member, declining a connect request). --}}
<dialog id="reasonDialog" data-panel-part class="dialog">@if($signedIn)
    <form id="reasonForm" method="dialog" class="stack">
        <h2 id="reasonTitle"></h2>
        <p id="reasonText" class="muted small"></p>
        <label>Reason <input id="reasonInput" class="input" type="text" minlength="3" maxlength="500" required></label>
        <div class="actions">
            <button id="reasonOk" class="btn primary" type="submit" value="ok">Confirm</button>
            <button id="reasonCancel" class="btn ghost" type="button">Cancel</button>
        </div>
    </form>
@endif
</dialog>
</body>
</html>
