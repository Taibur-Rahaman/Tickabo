<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    {{-- Brief K: neutral title — signed out this page IS the admin sign-in, so "Admin dashboard" misled. --}}
    <title>Tickabo · Admin</title>
    {{-- Phase 4 wholesale admin panel (Brief B §3A): the new admin console from the approved
         tickabo-admin-dashboard-sample (v2) — left sidebar, top bar, KPI cards, queues, tables —
         replacing the Phase 3.4 shell. Non-secret runtime config only. All data comes from the
         authenticated API after sign-in; the page itself holds nothing, and nothing here is
         sample data: every number, list and card is a live read or an honest empty state.
         Coming Soon only for what does not exist in the system (Analytics, QR Security Rules,
         notifications). The two old "Coming soon — Phase 3.1/3.2, not merged yet" queue cards
         stay removed (both flows are merged). --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <link rel="stylesheet" href="/panel-assets/console.css?v={{ $assetVersion }}">
    <link rel="stylesheet" href="/admin-assets/admin-dashboard.css?v={{ $assetVersion }}">
    <link rel="stylesheet" href="/panel-assets/nav.css?v={{ $assetVersion }}">
    <script src="/panel-assets/nav.js?v={{ $assetVersion }}" defer></script>
    <script src="/admin-assets/admin-dashboard.js?v={{ $assetVersion }}" defer></script>
    @include('partials.theme')
</head>
<body>
<header class="bar">
    {{-- Owner rule (2026-11-30): Home takes the user back to the main website (ticket
         buying). The brand is the Home link, and the header carries an explicit Home link too. --}}
    @include('partials.brand', ['page' => 'Admin', 'homeHref' => '/admin'])
    <div>
        <a href="/">Home</a>
        <span id="who" class="muted small"></span>
        <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
    </div>
</header>

{{-- Phase 4 (shared nav): the shared admin nav. Empty for visitors; the server fills it only for a signed-in
     Super Admin or Admin. In the console the sidebar carries every one of these links, so the strip is hidden
     there (console.css); it stays the nav of every other admin page. --}}
<div id="panelNav" class="panel-nav-slot" data-nav-source="server" {{ $navArea === 'admin' ? '' : 'hidden' }}>
    @includeWhen($navArea === 'admin', 'nav.admin')
</div>

<div id="banner" class="banner" role="status" aria-live="polite" hidden></div>

<main class="shell-main">
    <section id="view-login" hidden>
        <h2>Admin sign-in</h2>
        <p class="muted">Sign in with your Super Admin or admin account. Other accounts cannot see this dashboard.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            {{-- Brief K: visible labels, not placeholder-only fields. --}}
            <label for="loginEmail">Admin email <input id="loginEmail" name="admin-email" class="input" type="email" autocomplete="section-admin username" placeholder="you@example.com" required></label>
            <label for="loginPassword">Admin password <input id="loginPassword" name="admin-password" class="input" type="password" autocomplete="section-admin current-password" placeholder="Your password" required></label>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password? Reset your Admin password</a> · <a href="/login">Use the unified login</a></p>
    </section>

    <section id="view-dashboard" data-panel-part hidden>@if($signedIn)
    <div class="console">
        {{-- ============================================================ sidebar (sample v2 order) --}}
        @include('panel.admin-sidebar')

        <div class="console-main">
            {{-- ============================================================ top bar --}}
            @include('panel.admin-topbar')

            <div class="pages">
            {{-- ============================================================ Dashboard --}}
            <div class="page" data-page="dashboard">
                <div class="page-head">
                    <div><h1>{{ __('panel.dashboard_overview') }}</h1><p class="muted">{{ __('panel.tagline') }}</p></div>
                    <span class="note-chip">Live data · no sample figures</span>
                </div>

                <section id="section-kpis" hidden>
                    <div class="kpis">
                        <div id="kpiEventsCard" class="kpi" hidden><div class="kpi-top">{{ __('panel.total_events') }}<span class="kpi-icon">@include('panel.icon', ['name' => 'calendar'])</span></div><span class="kpi-num" id="kpiEvents">—</span><span class="muted small" id="kpiEventsNote">Every event except cancelled ones.</span></div>
                        <div id="kpiOrganizersCard" class="kpi" hidden><div class="kpi-top">{{ __('panel.total_organizers') }}<span class="kpi-icon">@include('panel.icon', ['name' => 'users'])</span></div><span class="kpi-num" id="kpiOrganizers">—</span><span class="muted small">Organizer accounts in the system.</span></div>
                        <div id="kpiOrdersCard" class="kpi" hidden><div class="kpi-top">{{ __('panel.total_orders') }}<span class="kpi-icon">@include('panel.icon', ['name' => 'cart'])</span></div><span class="kpi-num" id="kpiOrders">—</span><span class="muted small">All orders across the platform.</span></div>
                        <div id="kpiRevenueCard" class="kpi" hidden><div class="kpi-top">{{ __('panel.gross_revenue') }}<span class="kpi-icon">@include('panel.icon', ['name' => 'wallet'])</span></div><span class="kpi-num" id="kpiRevenue">—</span><span class="muted small" id="kpiRevenueNote">Paid orders only, before the platform fee.</span></div>
                        <div id="kpiSkel" class="skel-card" aria-hidden="true" hidden><div class="skel skel-line skel-w60"></div><div class="skel skel-line skel-w80"></div></div>
                    </div>
                </section>

                <section id="section-queues">
                    <div class="section-head"><h2>{{ __('panel.pending_approvals') }}</h2><span class="muted small">{{ __('panel.pending_approvals_note') }}</span></div>
                    <div class="grid2">
                        <div id="queueApplicantsLive" class="queue-card" hidden>
                            <div class="q-head"><b>@include('panel.icon', ['name' => 'user-plus'])Organizer applications</b><span class="badge" id="kpiApplicants">—</span></div>
                            <p class="muted small" id="kpiApplicantsCard">Organizer applicants waiting for review · <span id="applicantsCount"></span> · <a href="/admin/organizer-applications">Open the queue</a></p>
                        </div>
                        <div id="queueApprovalsLive" class="queue-card" hidden>
                            <div class="q-head"><b>@include('panel.icon', ['name' => 'check'])Event approvals</b><span class="badge" id="kpiApprovals">—</span></div>
                            <p class="muted small" id="kpiApprovalsCard">Events waiting for approval and the opening fee · <span id="approvalsCount"></span> · <a href="/admin/event-approvals">Open the queue</a></p>
                        </div>
                        <div id="queuePayoutsLive" class="queue-card" hidden>
                            <div class="q-head"><b>@include('panel.icon', ['name' => 'wallet'])Payout requests</b><span class="badge" id="payoutsCount">—</span></div>
                            <p class="muted small">Organizers ask from their dashboard; the money is sent by hand, then marked processing → sent. <a href="/admin/payout-requests">Open the queue</a></p>
                        </div>
                        <div id="queueRefundsLive" class="queue-card" hidden>
                            <div class="q-head"><b>@include('panel.icon', ['name' => 'refund'])Refund requests</b><span class="badge" id="refundsCount">—</span></div>
                            <p class="muted small">Buyers' refund requests. Approving refunds the paid order. <a href="/admin/refund-requests">Open the queue</a></p>
                        </div>
                        <div id="queueApprovalsSkel" class="skel-card" aria-hidden="true" hidden><div class="skel skel-line skel-w60"></div><div class="skel skel-line skel-w80"></div></div>
                        <div id="queueApplicantsSkel" class="skel-card" aria-hidden="true" hidden><div class="skel skel-line skel-w60"></div><div class="skel skel-line skel-w80"></div></div>
                    </div>
                </section>

                <section id="section-recent-orders" hidden>
                    <div class="section-head"><h2>{{ __('panel.recent_orders') }}</h2><a class="small" href="#orders" data-goto="orders">{{ __('panel.view_all') }}</a></div>
                    <div class="card table-card scroll">
                        <table class="table"><thead><tr><th>Order</th><th>Date &amp; time</th><th>Event</th><th class="num">Tickets</th><th class="num">Amount</th><th>Status</th></tr></thead>
                            <tbody id="recentOrdersBody"><tr class="skel-row" aria-hidden="true"><td colspan="6"><div class="skel skel-line"></div></td></tr></tbody></table>
                    </div>
                </section>

                <section id="section-recent-scans" hidden>
                    <div class="section-head"><h2>{{ __('panel.recent_scans') }}</h2><span class="muted small">Newest first, every event</span></div>
                    <div class="card table-card scroll">
                        <table class="table"><thead><tr><th>Ticket</th><th>Event · gate</th><th>Mode</th><th>Result</th><th>Date</th></tr></thead>
                            <tbody id="recentScansBody"><tr class="skel-row" aria-hidden="true"><td colspan="5"><div class="skel skel-line"></div></td></tr></tbody></table>
                    </div>
                </section>

                <section id="section-top-organizers" hidden>
                    <div class="section-head"><h2>All organizers</h2><a class="small" href="#organizers" data-goto="organizers">{{ __('panel.view_all') }}</a></div>
                    <div class="card table-card scroll">
                        <table class="table"><thead><tr><th>Organizer</th><th>Status</th><th class="num">Events</th><th class="num">Orders</th><th class="num">Gross</th></tr></thead>
                            <tbody id="dashOrganizersBody"></tbody></table>
                    </div>
                </section>

                <section id="section-top-events" hidden>
                    <div class="section-head"><h2>All events</h2><span id="dashEventsInfo" class="muted small"></span></div>
                    <div class="card table-card scroll">
                        <table class="table"><thead><tr><th>Event</th><th>Date &amp; time</th><th>Organizer · venue</th><th>Tickets</th><th>Status</th></tr></thead>
                            <tbody id="dashEventsBody"></tbody></table>
                    </div>
                </section>

                <section id="section-gateways" hidden>
                    <div class="section-head"><h2>Payment gateways</h2><a class="small" href="/admin/payment-gateways">Managed on the Super Admin gateway page</a></div>
                    <div class="card table-card scroll">
                        <table class="table"><thead><tr><th>Gateway</th><th>Mode</th><th>Charge</th><th>Status</th></tr></thead>
                            <tbody id="gatewaysBody"></tbody></table>
                    </div>
                </section>

                <section id="section-roles" hidden>
                    <div class="section-head"><h2>{{ __('panel.users_devices') }}</h2><a class="small" href="#users" data-goto="users">Backed by the live admin APIs</a></div>
                    <div class="grid2">
                        <div class="card"><h3>Roles in the system</h3><p class="muted small">The five roles that exist in code. A role is granted from Users &amp; roles.</p>
                            <table class="table"><tbody>
                                <tr><td><b>Super Admin</b></td><td class="muted">All pages, including payment gateways and the fee</td></tr>
                                <tr><td><b>Admin</b></td><td class="muted">Only the sections their grants allow</td></tr>
                                <tr><td><b>Organizer</b></td><td class="muted">Their own events, orders, staff and payouts</td></tr>
                                <tr><td><b>Gate Staff</b></td><td class="muted">The scanner only — never a panel</td></tr>
                                <tr><td><b>Customer / Guest</b></td><td class="muted">Buys tickets; guest orders are claimable after email verification</td></tr>
                            </tbody></table></div>
                        <div class="card"><h3>Scanner devices</h3><p class="muted small">Gate staff enter a one-time Gate Code in the scanner: account link, gate assignment and device registration happen automatically. Devices waiting for approval: <b id="devicesPending">—</b>.</p>
                            <p><a class="btn small" href="#users" data-goto="users">Open devices</a></p></div>
                    </div>
                </section>

                <section id="section-site">
                    <div class="section-head"><h2>Public site</h2></div>
                    <div class="grid2">
                        <div class="queue-card"><b>Home page</b><p class="muted small">Texts, pictures, social links and featured events · <a href="/admin/homepage">Open the editor</a></p></div>
                    </div>
                </section>
            </div>

            {{-- ============================================================ Analytics (Brief E follow-up items 3-4; Brief G item 21: day-wise view + bar chart) --}}
            <div class="page" data-page="analytics" hidden>
                <div class="page-head"><div><h1>{{ __('panel.analytics') }}</h1><p id="analyticsInfo" class="muted"></p></div></div>
                <div class="filters" role="group" aria-label="Analytics view">
                    <div class="actions">
                        <button id="analyticsDayBtn" class="btn" type="button">By day</button>
                        <button id="analyticsEventBtn" class="btn primary" type="button">By event</button>
                        <button id="analyticsOrganizerBtn" class="btn" type="button">By organizer</button>
                    </div>
                </div>
                <div class="filters" id="analyticsDayFilters" hidden>
                    <label>Days <select id="analyticsDays" class="input" aria-label="Day range">
                        <option value="7">Last 7 days</option>
                        <option value="30" selected>Last 30 days</option>
                        <option value="90">Last 90 days</option>
                    </select></label>
                    <label>Event <select id="analyticsEvent" class="input" aria-label="Event for analytics"></select></label>
                </div>
                <div class="card" id="section-analytics-chart">
                    <h2 id="analyticsChartTitle">Sales by event</h2>
                    <div class="chart" aria-hidden="true">
                        <div class="chart-axis"><span id="analyticsChartMax">৳0</span><span id="analyticsChartMid"></span><span>৳0</span></div>
                        <div class="chart-bars" id="analyticsChartBars"></div>
                        <div class="chart-labels"><span id="analyticsChartFrom"></span><span id="analyticsChartTo"></span></div>
                    </div>
                    <p class="muted small" id="analyticsChartInfo" role="status">Gross from paid orders.</p>
                </div>
                <div class="card table-card scroll" id="section-analytics-day" hidden>
                    <table class="table"><thead><tr><th>Date</th><th class="num">Orders</th><th class="num">Tickets</th><th class="num">Gross</th></tr></thead>
                        <tbody id="analyticsDayBody"></tbody></table>
                    <p class="muted small">Daily gross from paid orders (Asia/Dhaka, by paid date). Every day in the window is listed, ৳0 when nothing sold.</p>
                </div>
                <div class="card table-card scroll" id="section-analytics-event">
                    <table class="table"><thead><tr><th>Event</th><th>Organizer</th><th class="num">Tickets sold</th><th class="num">Revenue</th><th class="num">Check-ins</th><th>Gate usage</th></tr></thead>
                        <tbody id="analyticsEventBody"></tbody></table>
                    <p class="table-note">Revenue is paid orders only; check-ins count distinct tickets with a valid scan.</p>
                </div>
                <div class="card table-card scroll" id="section-analytics-organizer" hidden>
                    <table class="table"><thead><tr><th>Organizer</th><th class="num">Events</th><th class="num">Tickets sold</th><th class="num">Revenue</th><th class="num">Check-ins</th></tr></thead>
                        <tbody id="analyticsOrganizerBody"></tbody></table>
                    <p class="table-note">Revenue is paid orders only; check-ins count distinct tickets with a valid scan.</p>
                </div>
                <div class="pager" id="analyticsPager"><button id="analyticsPrevBtn" class="btn" type="button">Previous</button><button id="analyticsNextBtn" class="btn" type="button">Next</button></div>
            </div>

            {{-- ============================================================ All organizers --}}
            <div class="page" data-page="organizers" hidden>
                <div class="page-head"><div><h1>{{ __('panel.all_organizers') }}</h1><p id="organizersInfo" class="muted"></p></div><a class="btn" href="/admin/organizer-applications">{{ __('panel.organizer_applications') }}</a></div>
                <div class="card table-card scroll" id="section-organizers">
                    <table class="table"><thead><tr><th>Organizer</th><th>Status</th><th class="num">Events</th><th class="num">Paid orders</th><th class="num">Gross</th><th>Joined</th></tr></thead>
                        <tbody id="organizersBody"></tbody></table>
                </div>
                <div class="pager"><button id="organizersPrevBtn" class="btn" type="button">Previous</button><button id="organizersNextBtn" class="btn" type="button">Next</button></div>
            </div>

            {{-- ============================================================ Event approvals (decided here) --}}
            <div class="page" data-page="approvals" hidden>
                <div class="page-head"><div><h1>{{ __('panel.event_approvals') }}</h1><p class="muted">Pending requests to open an event, with the admin-set fee.</p></div><a class="btn" href="/admin/event-approvals">Open the full queue</a></div>
                {{-- Phase 4 slice 1 (OD-037): record the manual fee payment, then approve, or reject. Same API calls
                     as the full queue page (/admin/event-approvals), which keeps its status filter. --}}
                <section id="section-approvals" class="panel" hidden>
                    <p class="muted small">Record the manual payment first when the fee is above zero, then approve — the organizer can then publish. The fee flow stays manual: the organizer requests, an admin contacts them, the payment is sorted by talking, then approved here.</p>
                    <p id="approvalsInfo" class="muted small"></p>
                    <div class="scroll">
                        <table class="table" id="approvalsTable">
                            <thead><tr><th>When</th><th>Event</th><th>Organizer</th><th>Fee (৳)</th><th>Paid</th><th>Payment note</th><th>Status</th><th>Actions</th></tr></thead>
                            <tbody id="approvalsBody">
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
            </div>

            {{-- ============================================================ All events --}}
            <div class="page" data-page="events" hidden>
                <div class="page-head"><div><h1>{{ __('panel.all_events') }}</h1><p id="eventsInfo" class="muted">@if($eventsFirstPage !== null){{ $eventsTotal ? 'Page 1 of '.$eventsLastPage.' · '.$eventsTotal.' events · '.$eventsPublishedNow.' published now' : 'No events match.' }}@endif</p></div></div>
                <form id="eventsFilter" class="filters" autocomplete="off">
                    <label>Status <select id="fEventStatus"><option value="">All, cancelled included</option><option value="draft">Draft</option><option value="published">Published</option><option value="cancelled">Cancelled</option></select></label>
                    <label>Title or EV code <input id="fEventQ" class="input" type="text" maxlength="100"></label>
                    {{-- Brief N item 3: organizer filter — type a name/email to narrow the dropdown, pick one to see only their events. --}}
                    <label>Organizer search <input id="fEventOrganizerQ" class="input" type="search" maxlength="100" placeholder="Name or email"></label>
                    <label>Organizer <select id="fEventOrganizer"><option value="">All organizers</option></select></label>
                    <div class="actions"><button class="btn primary" type="submit">Show</button><button id="eventsClear" class="btn" type="button">Clear filter</button></div>
                </form>
                <div class="card table-card scroll" id="section-events">
                    <table class="table"><thead><tr><th>Event</th><th>Date &amp; time</th><th>Organizer · venue</th><th>Tickets</th><th>Approval</th><th>Status</th><th></th></tr></thead>
                        {{-- Brief G item 25 (§N defect 5): when the server rendered the first page (signed-in
                             admin with the events grant), the rows are in the HTML from the first paint — no
                             empty flash while /api/admin/events is still in flight. The script still re-reads
                             the list and replaces these rows. Anyone else gets skeleton rows instead. --}}
                        <tbody id="eventsBody">
                            @if($eventsFirstPage !== null)
                                @foreach($eventsFirstPage as $e)
                                <tr>
                                    <td><b>{{ $e['title'] }}</b><span class="sub mono">{{ $e['code'] }}</span></td>
                                    <td>{{ $e['starts_at_display'] }}</td>
                                    <td>{{ $e['organizer']['name'] }}{{ $e['venue'] ? ' · '.$e['venue'] : '' }}</td>
                                    <td>{{ $e['sold'] }} sold of {{ $e['capacity'] }}</td>
                                    <td>{{ $e['approval_status'] ?? '—' }}</td>
                                    @php($st = $e['status'] === 'cancelled' ? ['cancelled', 'Cancelled'] : ($e['ended'] ? ['ended', 'Ended'] : [$e['status'], $e['status'] === 'published' ? 'Published' : 'Draft']))
                                    <td class="status-{{ $st[0] }}">{{ $st[1] }}</td>
                                    <td><a class="btn small" href="/admin/events/{{ $e['id'] }}/theme">Studio</a></td>
                                </tr>
                                @endforeach
                                @if(empty($eventsFirstPage))
                                <tr><td colspan="7" class="muted">No events match.</td></tr>
                                @endif
                            @else
                                <tr class="skel-row" aria-hidden="true"><td colspan="7"><div class="skel skel-line"></div></td></tr>
                                <tr class="skel-row" aria-hidden="true"><td colspan="7"><div class="skel skel-line"></div></td></tr>
                            @endif
                        </tbody></table>
                    <p class="table-note">Every event, cancelled ones included.</p>
                </div>
                <div class="pager"><button id="eventsPrevBtn" class="btn" type="button">Previous</button><button id="eventsNextBtn" class="btn" type="button">Next</button></div>
            </div>

            {{-- ============================================================ Ticket Design Studio (admin placement) --}}
            <div class="page" data-page="studio" hidden>
                <div class="page-head"><div><h1>{{ __('panel.ticket_studio') }}</h1><p class="muted">Pick an event, then open its Studio: themes, per-category design, header artwork and the admin-only full-page background.</p></div></div>
                <form id="studioForm" class="card filters" autocomplete="off">
                    <label>Event <select id="studioEvent" class="input"><option value="">Loading events…</option></select></label>
                    <div class="actions"><button class="btn primary" type="submit">Open the Studio</button></div>
                </form>
                <p class="muted small">Needs the events.theme grant (Super Admin always). {{ __('panel.soon_studio_pdf') }}</p>
            </div>

            {{-- ============================================================ Orders --}}
            <div class="page" data-page="orders" hidden>
                <div class="page-head"><div><h1>{{ __('panel.orders') }}</h1><p id="ordersInfo" class="muted"></p></div></div>
                <form id="ordersFilter" class="filters" autocomplete="off">
                    <label>Status <select id="fOrderStatus"><option value="">All</option><option value="paid">Paid</option><option value="pending_payment">Awaiting payment</option><option value="payment_review">In review</option><option value="payment_failed">Payment failed</option><option value="expired">Expired</option><option value="cancelled">Cancelled</option><option value="refunded">Refunded</option></select></label>
                    <label>Organizer <select id="fOrderOrganizer"><option value="">All</option></select></label>
                    {{-- Brief F point 13: event filter + date filter, matching the other admin pages. --}}
                    <label>Event <select id="fOrderEvent"><option value="">All events</option></select></label>
                    <label>From <input id="fOrderFrom" class="input" type="date" aria-label="Orders from date"></label>
                    <label>To <input id="fOrderTo" class="input" type="date" aria-label="Orders to date"></label>
                    <label>Order or ticket code <input id="fOrderQ" class="input mono" type="text" maxlength="20" placeholder="OR-… or TK-…"></label>
                    <div class="actions"><button class="btn primary" type="submit">Show</button></div>
                </form>
                <p id="ordersOrganizerTotals" class="muted small"></p>
                <div class="card table-card scroll" id="section-orders">
                    <table class="table"><thead><tr><th>Order</th><th>Date &amp; time</th><th>Event</th><th>Organizer</th><th>Customer</th><th class="num">Tickets</th><th class="num">Amount</th><th>Status</th><th>Ticket PDFs</th></tr></thead>
                        <tbody id="ordersBody"></tbody></table>
                </div>
                {{-- Brief J: one order's tickets with View / Download PDF each and a ZIP, opened from the row's button. --}}
                <div class="card table-card scroll" id="section-order-tickets" hidden>
                    <h2 id="otTitle"></h2>
                    <div class="actions"><a id="otZipBtn" class="btn primary" href="#" rel="noopener" hidden>Download all PDFs (ZIP)</a><button id="otCloseBtn" class="btn" type="button">Close</button></div>
                    <table class="table"><thead><tr><th>Ticket code</th><th>Category</th><th>Status</th><th>Ticket PDF</th></tr></thead>
                        <tbody id="otBody"></tbody></table>
                    <p id="otInfo" class="muted small"></p>
                </div>
                <div class="pager"><button id="ordersPrevBtn" class="btn" type="button">Newer</button><button id="ordersNextBtn" class="btn" type="button">Older</button></div>

                {{-- Brief N item 5: incomplete/half-filled checkout drafts (leads), captured as the
                     buyer types. Archive only — drafts are never deleted. The export below is the
                     unified complete (paid orders) + incomplete (unconverted drafts) SMS list. --}}
                <div class="page-head"><div><h2>Incomplete / Drafts</h2><p id="draftsInfo" class="muted">Half-filled checkouts captured as buyers type, for follow-back. Archived, never deleted.</p></div></div>
                <form id="draftsFilter" class="filters" autocomplete="off">
                    <label>Completeness <select id="fDraftCompleteness"><option value="both">Complete + incomplete</option><option value="incomplete">Incomplete only</option><option value="complete">Complete only</option></select></label>
                    <label>Purchased past event <select id="fDraftPurchased"><option value="any">Any</option><option value="yes">Yes</option><option value="no">No</option></select></label>
                    <label>Organizer search <input id="fDraftOrganizerQ" class="input" type="search" maxlength="100" placeholder="Search organizer"></label>
                    <label>Organizer <select id="fDraftOrganizer"><option value="">All organizers</option></select></label>
                    <label>Event <select id="fDraftEvent"><option value="">All events</option></select></label>
                    <label>From <input id="fDraftFrom" class="input" type="date" aria-label="Drafts from date"></label>
                    <label>To <input id="fDraftTo" class="input" type="date" aria-label="Drafts to date"></label>
                    <label>Archived <select id="fDraftArchived"><option value="any">Any</option><option value="no">Not archived</option><option value="yes">Archived</option></select></label>
                    <div class="actions"><button class="btn primary" type="submit">Show drafts</button><button id="draftsExportBtn" class="btn" type="button">Export CSV</button></div>
                </form>
                <div class="card table-card scroll" id="section-drafts">
                    <table class="table"><thead><tr><th>Name</th><th>Phone</th><th>Email</th><th>Event</th><th>Organizer</th><th>Category</th><th class="num">Qty</th><th>Updated</th><th>Status</th><th>Purchased before</th><th></th></tr></thead>
                        <tbody id="draftsBody"></tbody></table>
                </div>
                <div class="pager"><button id="draftsPrevBtn" class="btn" type="button">Newer</button><button id="draftsNextBtn" class="btn" type="button">Older</button></div>
            </div>

            {{-- ============================================================ Balance (Brief F point 25, Group E) --}}
            <div class="page" data-page="balance" hidden>
                <div class="page-head"><div><h1>Balance</h1><p id="balanceInfo" class="muted">Money held on the platform, after the platform commission. Paid orders only.</p></div></div>
                <form id="balanceFilter" class="filters" autocomplete="off">
                    <label>Range <select id="fBalanceRange"><option value="lifetime">Lifetime</option><option value="this_month">This month</option><option value="custom">Custom range</option></select></label>
                    {{-- Brief G item 11 (§H4): Organizer filter, same pattern as the Orders page's Organizer filter. --}}
                    <label>Organizer search <input id="fBalanceOrganizerQ" class="input" type="search" maxlength="100" placeholder="Name or email"></label>
                    <label>Organizer <select id="fBalanceOrganizer"><option value="">All</option></select></label>
                    <label>From <input id="fBalanceFrom" class="input" type="date"></label>
                    <label>To <input id="fBalanceTo" class="input" type="date"></label>
                    <div class="actions"><button class="btn primary" type="submit">Show</button><button id="balanceReset" class="btn" type="button">All organizers</button></div>
                </form>
                <div class="grid2" id="balanceTotals">
                    <div class="card"><h2>Money in (platform account)</h2><p class="kpi-num" id="balGross">—</p><p class="muted small">Total from paid orders in this range.</p></div>
                    <div class="card"><h2>Commission to Tickabo</h2><p class="kpi-num" id="balCommission">—</p><p class="muted small">Platform fee cut from those sales (per-event fee where discounted).</p></div>
                    <div class="card"><h2>After commission</h2><p class="kpi-num" id="balNet">—</p><p class="muted small">Money in minus commission.</p></div>
                    <div class="card"><h2>Balance held</h2><p class="kpi-num" id="balHeld">—</p><p class="muted small">After commission, minus payouts already sent (<span id="balPayouts">—</span> sent).</p></div>
                </div>
                <p id="balanceCrumb" class="muted small"></p>
                <div class="card table-card scroll" id="section-balance">
                    <table class="table"><thead><tr><th>Organizer</th><th class="num">Events</th><th class="num">Paid orders</th><th class="num">Tickets</th><th class="num">Money in</th><th class="num">Commission</th><th class="num">Balance</th><th></th></tr></thead>
                        <tbody id="balanceBody"></tbody></table>
                </div>
                <div class="card table-card scroll" id="section-balance-detail" hidden>
                    <table class="table"><thead><tr><th>Event</th><th class="num">Paid orders</th><th class="num">Tickets</th><th class="num">Money in (gross)</th><th class="num">Commission (fee)</th><th class="num">After commission (net)</th><th class="num">Paid out</th><th class="num">Remaining</th><th>Tickets sold</th><th></th></tr></thead>
                        <tbody id="balanceDetailBody"></tbody></table>
                    <p class="table-note">Paid out is cleared payouts recorded against that event; remaining is net minus paid out.</p>
                </div>
                {{-- Brief N item 6: cleared-payment history (sent payouts), date + amount each time. --}}
                <div class="card table-card scroll" id="section-balance-history">
                    <h2>Payment history (cleared)</h2>
                    <table class="table"><thead><tr><th>Date cleared</th><th>Organizer</th><th>Event</th><th class="num">Amount cleared</th><th>Method</th></tr></thead>
                        <tbody id="balanceHistoryBody"></tbody></table>
                    <p class="table-note">From payout records marked sent; pending/processing requests have cleared nothing and are not listed.</p>
                </div>
            </div>

            {{-- ============================================================ Custom Ticket (Brief F point 24, Group E) --}}
            <div class="page" data-page="custom-ticket" hidden>
                <div class="page-head"><div><h1>Custom Ticket</h1><p class="muted">Generate exceptional tickets for any organizer — fully valid, QR included, same ticket design, price zero, no payment. Admin only; organizers never see this.</p></div></div>
                <form id="customTicketForm" class="filters" autocomplete="off">
                    <label>Organizer <select id="ctOrganizer" required><option value="">Select an organizer</option></select></label>
                    <label>Event <select id="ctEvent" required disabled><option value="">Select an event</option></select></label>
                    <label>Ticket category <select id="ctType" required disabled><option value="">Select a category</option></select></label>
                    <label>Guest name (optional) <input id="ctName" class="input" type="text" maxlength="100" placeholder="Leave blank if unknown"></label>
                    <label>Phone (optional) <input id="ctPhone" class="input" type="text" maxlength="20" placeholder="Leave blank if unknown"></label>
                    <label>Email (optional) <input id="ctEmail" class="input" type="email" maxlength="255" placeholder="Leave blank if unknown — no ticket email is sent"></label>
                    <label>Quantity <input id="ctQuantity" class="input" type="number" min="1" max="100" value="1" required></label>
                    {{-- Brief J addendum: tickets are generated ONLY by a click on this button. It is type="button", so the form
                         has no submit button and the browser never submits it by itself (Enter in a field, a select change). --}}
                    <div class="actions"><button id="ctGenerateBtn" class="btn primary" type="button">Generate tickets</button></div>
                </form>
                <p id="ctInfo" class="muted small"></p>
                {{-- Brief J item 1: the batch's full ticket PDFs, one per ticket (view or download) and one ZIP for all. --}}
                <div class="card table-card scroll" id="section-custom-ticket" hidden>
                    <div class="actions"><a id="ctZipBtn" class="btn primary" href="#" rel="noopener" hidden>Download all PDFs (ZIP)</a></div>
                    <table class="table"><thead><tr><th>Ticket code</th><th>Category</th><th>Status</th><th>Ticket PDF</th></tr></thead>
                        <tbody id="ctResultBody"></tbody></table>
                    <p id="ctOrderInfo" class="muted small"></p>
                </div>
            </div>

            {{-- ============================================================ Platform fee settings --}}
            <div class="page" data-page="fee" hidden>
                <div class="page-head"><h1>{{ __('panel.platform_fee') }}</h1></div>
                {{-- Portal QA #14 + DECISION-6 default (B-D4): the event-opening fee is admin-set through the existing
                     platform-settings API (Super Admin only). No amount is invented: it stays at whatever an admin saved
                     (0 = no fee set). The 10% platform fee is config, shown read-only. --}}
                <section id="section-settings" class="panel" hidden>
                    <h3>Event-opening fee</h3>
                    <p class="muted small">Charged by hand when an organizer opens a new event: the organizer requests, an admin contacts them, the payment is sorted by talking, then the admin records it and approves. 0 means no fee is set.</p>
                    <form id="feeForm" class="filters" autocomplete="off">
                        <label>Event-opening fee (৳)
                            <input id="feeInput" class="input" type="number" min="0" max="100000000" step="1" aria-label="Event-opening fee in taka">
                        </label>
                        <div class="actions"><button class="btn primary" type="submit">Save fee</button></div>
                    </form>
                    <p id="feeInfo" class="muted small"></p>
                </section>
                <section class="panel">
                    <h3>Platform fee</h3>
                    <p><span class="kpi-num" id="platformFeePercent">—</span></p>
                    <p class="muted small">Taken first from each ticket sale, then the gateway charge; the rest is the organizer's. Read-only: it is set in the server configuration, not here. Shown to admins only — never on a public page.</p>
                </section>
                {{-- Brief F point 16: per-event platform-fee discount (Super Admin only, same gate as the
                     event-opening fee above — the section stays hidden until loadSettings succeeds). One event
                     only, never the whole organizer; either a lower percent or a fixed amount off the fee. --}}
                <section id="section-event-fee" class="panel" hidden>
                    <h3>Per-event platform-fee discount</h3>
                    <p class="muted small">The default platform fee is 10%. For one specific event only — never the whole organizer — the fee can be discounted: either a lower percent, or a fixed amount off the fee. Set only one of the two. Leave both empty to clear the discount back to 10%. Admin-only: the discount never appears on any public page.</p>
                    <form id="eventFeeForm" class="filters" autocomplete="off">
                        <label>Event
                            <select id="eventFeeSelect" class="input" aria-label="Event"></select>
                        </label>
                        <label>Discounted fee (%)
                            <input id="eventFeePercent" class="input" type="number" min="0" max="10" step="0.01" aria-label="Discounted platform fee percent">
                        </label>
                        <label>Fixed amount off the fee (৳)
                            <input id="eventFeeAmount" class="input" type="number" min="0" step="1" aria-label="Fixed amount off the fee in taka">
                        </label>
                        <div class="actions">
                            <button class="btn primary" type="submit">Save discount</button>
                            <button id="eventFeeClear" class="btn" type="button">Clear discount</button>
                        </div>
                    </form>
                    <p id="eventFeeInfo" class="muted small"></p>
                </section>
                {{-- Brief G item 17 (§K1): "Discounted events" list at the BOTTOM of the fee page, with a total
                     count. Computed from stored discounts only — the only way to find discounted events used to
                     be selecting each event in the dropdown one by one. Same Super Admin gate as the discount
                     form above: the section stays hidden until loadSettings succeeds, and the list API 403s
                     for anyone else. Admin-only: never on a public page. --}}
                <section id="section-discounted-events" class="panel" hidden>
                    <h3>Discounted events</h3>
                    <p id="discountedEventsCount" class="muted small"></p>
                    <div class="card table-card scroll" id="discountedEventsTableWrap" hidden>
                        <table class="table"><thead><tr><th>Event</th><th>Discounted fee</th></tr></thead>
                            <tbody id="discountedEventsBody"></tbody></table>
                    </div>
                    <p id="discountedEventsEmpty" class="muted small" hidden>No events on discount.</p>
                </section>
            </div>

            {{-- ============================================================ QR security rules (Coming Soon) --}}
            <div class="page" data-page="qr-rules" hidden>
                <div class="page-head"><h1>{{ __('panel.qr_rules') }}</h1></div>
                <div class="soon-card"><div class="q-head"><b>{{ __('panel.qr_rules') }}</b><span class="badge soon">{{ __('panel.coming_soon') }}</span></div><p class="muted">{{ __('panel.soon_qr_rules') }}</p><p class="muted small">Missing: a rules model, table and list endpoint. Single admission itself is enforced by the scanner today: a ticket is admitted once, online or offline.</p></div>
            </div>

            {{-- ============================================================ Service charge (lives per gateway) --}}
            <div class="page" data-page="service-charge" hidden>
                <div class="page-head"><h1>{{ __('panel.service_charge') }}</h1></div>
                <div class="card"><p>The service charge is set per payment gateway: whether the customer pays the gateway charge, and its percent. It lives on the gateway page, not here.</p>
                    <p><a class="btn primary" href="/admin/payment-gateways">Open payment gateways</a></p>
                    <p class="muted small">Super Admin only.</p></div>
            </div>

            {{-- ============================================================ Settings --}}
            {{-- ============ Theme colours (Brief E §3): the colours of the WHOLE site — home page, admin, organizer,
                 customer and scanner pages and every sign-in page. Stored on the server; Reset goes back to the
                 default colours. Ticket designs are not changed (they have their own designs in the Studio). --}}
            <div class="page" data-page="colors" hidden>
                <div class="page-head"><div><h1>Theme colours</h1><p class="muted">Change the colours of the whole site. All pages and all sign-in pages follow them. Tickets keep their own designs.</p></div></div>
                <form id="colorsForm" class="card" autocomplete="off">
                    <div class="color-row">
                        <label>Main colour <span class="muted small">Buttons, links, highlights</span><span class="color-pick"><input id="colorAccent" type="color" value="#6941C6" data-color="accent"><input id="colorAccentHex" class="hex-input input" type="text" value="#6941C6" maxlength="7" spellcheck="false" autocomplete="off" data-hex-for="accent" aria-label="Main colour hex code"></span></label>
                        <label>Text colour <span class="muted small">Headings and dark text</span><span class="color-pick"><input id="colorPrimary" type="color" value="#101828" data-color="primary"><input id="colorPrimaryHex" class="hex-input input" type="text" value="#101828" maxlength="7" spellcheck="false" autocomplete="off" data-hex-for="primary" aria-label="Text colour hex code"></span></label>
                        <label>Soft colour <span class="muted small">Light highlights</span><span class="color-pick"><input id="colorSoft" type="color" value="#F4F3FF" data-color="accent_soft"><input id="colorSoftHex" class="hex-input input" type="text" value="#F4F3FF" maxlength="7" spellcheck="false" autocomplete="off" data-hex-for="accent_soft" aria-label="Soft colour hex code"></span></label>
                        <label>Page background<span class="color-pick"><input id="colorBg" type="color" value="#F8FAFC" data-color="background"><input id="colorBgHex" class="hex-input input" type="text" value="#F8FAFC" maxlength="7" spellcheck="false" autocomplete="off" data-hex-for="background" aria-label="Page background hex code"></span></label>
                        <label>Card background<span class="color-pick"><input id="colorSurface" type="color" value="#FFFFFF" data-color="surface"><input id="colorSurfaceHex" class="hex-input input" type="text" value="#FFFFFF" maxlength="7" spellcheck="false" autocomplete="off" data-hex-for="surface" aria-label="Card background hex code"></span></label>
                    </div>
                    <div class="color-swatches" aria-hidden="true"><span class="tk-sw-accent"></span><span class="tk-sw-primary"></span><span class="tk-sw-soft"></span><span class="tk-sw-bg"></span><span class="tk-sw-surface"></span></div>
                    <p id="colorsInfo" class="muted small" role="status"></p>
                    <div class="actions">
                        <button class="btn primary" type="submit">Save colours</button>
                        <button id="colorsReset" class="btn" type="button">Reset to default</button>
                    </div>
                </form>
            </div>

            <div class="page" data-page="settings" hidden>
                <div class="page-head"><h1>{{ __('panel.settings') }}</h1></div>
                <form id="languageForm" class="card" autocomplete="off">
                    <h3>{{ __('panel.language') }}</h3>
                    <p class="muted small">{{ __('panel.language_note') }}</p>
                    <div class="filters">
                        <label>{{ __('panel.language') }}
                            <select id="languageSelect" class="input">
                                <option value="en" @selected(app()->getLocale() === 'en')>{{ __('panel.lang_en') }}</option>
                                <option value="bn" @selected(app()->getLocale() === 'bn')>{{ __('panel.lang_bn') }}</option>
                            </select>
                        </label>
                        <div class="actions"><button class="btn primary" type="submit">{{ __('panel.save_language') }}</button></div>
                    </div>
                </form>
                <div class="card"><h3>Platform settings</h3><p class="muted small">The platform-settings store holds one value today: the event-opening fee, on <a href="#fee" data-goto="fee">{{ __('panel.platform_fee') }}</a>. No other setting exists, so none is shown.</p></div>
            </div>

            {{-- ============================================================ Users, roles & devices --}}
            <div class="page" data-page="users" hidden>
                <div class="page-head"><h1>{{ __('panel.users_devices') }}</h1></div>
                {{-- Brief F point 20: when the server rendered the first page (signed-in admin), the
                     section is visible with real rows from the first paint — no blank flash while the
                     live list loads. The script still re-reads the list and replaces these rows. --}}
                <section id="section-users" class="panel" @if($usersFirstPage === null) hidden @endif>
                    <h3>Users &amp; roles</h3>
                    {{-- Brief E follow-up item 7: open a new organizer account. A separate account with the
                         organizer role only — it signs in on the Organizer side, never the Admin side, and
                         this admin account does not become an organizer. --}}
                    <form id="orgCreateForm" class="card grid" autocomplete="off">
                        <h3 class="span">Open a new organizer account</h3>
                        <p class="muted small span">Creates a separate account with the organizer role only. The new account signs in on the Organizer side — it is not an admin login, and your admin account does not become an organizer.</p>
                        <label>Name <input id="orgName" class="input" type="text" maxlength="255" required></label>
                        <label>Email <input id="orgEmail" class="input" type="email" maxlength="255" required></label>
                        <label>Password <input id="orgPassword" class="input" type="password" minlength="8" autocomplete="new-password" required></label>
                        <div class="actions span"><button class="btn primary" type="submit">Create organizer account</button><span id="orgCreateMsg" class="muted small" role="status"></span></div>
                    </form>
                    <form id="userSearch" class="filters" autocomplete="off">
                        <label>Search
                            <input id="qUser" class="input" type="text" placeholder="Name or email" aria-label="Search users">
                        </label>
                        <div class="actions"><button class="btn primary" type="submit">Search</button></div>
                    </form>
                    <p id="usersInfo" class="muted small">@if($usersFirstPage !== null){{ $usersTotal ? 'Page 1 of '.(int) ceil($usersTotal / 25).' · '.$usersTotal.' users, oldest first' : 'No users match this search.' }}@endif</p>
                    <div class="scroll">
                        <table class="table" id="usersTable">
                            {{-- Brief F point 21: failed/succeeded payment counts per user. --}}
                            <thead><tr><th>Name</th><th>Email</th><th>Status</th><th>Roles</th><th class="num">Payments failed</th><th class="num">Payments succeeded</th><th>Joined</th><th>Change role</th></tr></thead>
                            <tbody id="usersBody">
                            @if($usersFirstPage !== null)
                                @foreach($usersFirstPage as $u)
                                <tr>
                                    <td>{{ $u['name'] }}</td>
                                    <td>{{ $u['email'] }}</td>
                                    <td>{{ $u['status'] }}</td>
                                    <td>{{ implode(', ', $u['roles']) }}</td>
                                    <td class="num">{{ $u['payments_failed'] ?? 0 }}</td>
                                    <td class="num">{{ $u['payments_succeeded'] ?? 0 }}</td>
                                    <td>{{ $u['created_at'] ?? '' }}</td>
                                    <td>
                                        <button class="btn small" type="button" data-action="change-role" data-id="{{ $u['id'] }}" data-name="{{ $u['name'] }}" data-email="{{ $u['email'] }}">Change role</button>
                                        @if($actorIsSuperAdmin)
                                        <button class="btn small" type="button" data-action="reset-password" data-id="{{ $u['id'] }}" data-name="{{ $u['name'] }}" data-email="{{ $u['email'] }}">Send password reset</button>
                                        @endif
                                    </td>
                                </tr>
                                @endforeach
                            @else
                                <tr class="skel-row" aria-hidden="true"><td colspan="8"><div class="skel skel-line"></div></td></tr>
                                <tr class="skel-row" aria-hidden="true"><td colspan="8"><div class="skel skel-line"></div></td></tr>
                            @endif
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
                                <option value="">All</option>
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
            </div>

            {{-- ============================================================ Staff & scanners --}}
            <div class="page" data-page="staff" hidden>
                <div class="page-head"><h1>{{ __('panel.staff_scanners') }}</h1></div>
                {{-- OD-047: "connect me as staff" requests from the scanner app, platform-wide. The SAME records the
                     organizer's Staff Connection Requests inbox reads: answering here updates the organizer's view. --}}
                <section id="section-connect" class="panel" hidden>
                    <h3>Staff connect requests</h3>
                    <p class="muted small">People who signed in to the scanner app and tapped the connect button. Approve one with an event code and one of that event's gates: the phone that asked then sets itself up. Organizers see the same requests for their own events. To cancel someone who is already connected, revoke their assignment below.</p>
                    <p id="connectInfo" class="muted small"></p>
                    <div class="scroll">
                        <table class="table" id="connectTable">
                            <thead><tr><th>Person</th><th>Phone</th><th>Code</th><th>Asked for</th><th>Status</th><th>Actions</th></tr></thead>
                            <tbody id="connectBody">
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
                                <tr class="skel-row" aria-hidden="true"><td colspan="6"><div class="skel skel-line"></div></td></tr>
                            </tbody>
                        </table>
                    </div>
                    <div class="pager">
                        <button id="staffPrevBtn" class="btn" type="button">Newer</button>
                        <button id="staffNextBtn" class="btn" type="button">Older</button>
                    </div>
                </section>
            </div>

            {{-- ============================================================ Activity log --}}
            <div class="page" data-page="activity" hidden>
                <div class="page-head"><h1>{{ __('panel.activity_log') }}</h1></div>
                <section id="section-activity" class="panel" hidden>
                    {{-- Brief F point 19: the first page is server-rendered (AdminDashboardController), so the
                         log never sits blank while the first fetch is in flight; the script replaces these rows
                         once its own fetch lands, and keeps them if that fetch fails (with one retry). --}}
                    <p id="activityInfo" class="muted small">@if(!empty($activityMeta))Page 1 of {{ $activityMeta['last_page'] }} · {{ $activityMeta['total'] }} {{ $activityMeta['total'] === 1 ? 'entry' : 'entries' }}, newest first
                    @endif</p>
                    <div class="scroll">
                        <table class="table" id="activityTable">
                            <thead><tr><th>When</th><th>Action</th><th>Result</th><th>Actor</th><th>Resource</th></tr></thead>
                            <tbody id="activityBody">
                                @if(!empty($activityRows))
                                    @foreach($activityRows as $row)
                                        <tr class="activity-row" data-activity="{{ $row['id'] }}">
                                            <td>{{ $row['created_at'] }}</td>
                                            <td>{{ $row['action'] }}</td>
                                            <td>{{ $row['result'] }}</td>
                                            <td>{{ $row['actor']['name'] ?? '—' }}</td>
                                            <td>{{ $row['event_code'] ? ($row['resource_type'].' · '.$row['event_code']) : ($row['resource_type'].($row['resource_id'] ? ' · '.$row['resource_id'] : '')) }}</td>
                                        </tr>
                                        <tr class="activity-detail" hidden><td colspan="5">
                                            @if(!empty($row['metadata']['reason']))<p><b>Reason:</b> {{ $row['metadata']['reason'] }}</p>@endif
                                            @if(!empty($row['metadata']))<pre class="meta-pre">{{ json_encode($row['metadata'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>@endif
                                            <p class="muted small">Entry {{ $row['id'] }} · {{ $row['created_at'] }}</p>
                                        </td></tr>
                                    @endforeach
                                @else
                                    <tr class="skel-row" aria-hidden="true"><td colspan="5"><div class="skel skel-line"></div></td></tr>
                                @endif
                            </tbody>
                        </table>
                    </div>
                    <div class="pager">
                        <button id="activityPrevBtn" class="btn" type="button">Newer</button>
                        <button id="activityNextBtn" class="btn" type="button">Older</button>
                        <button id="activityRetryBtn" class="btn" type="button" hidden>Retry</button>
                    </div>
                </section>
            </div>
            </div>
        </div>
    </div>
    @endif
    </section>
</main>
</body>
</html>
