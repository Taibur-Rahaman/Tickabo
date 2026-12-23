<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Organizer</title>
    {{-- Phase 4 wholesale organizer dashboard (Brief B §3B): the new dashboard from the approved
         tickabo-organizer-dashboard-sample (v5) — sidebar, top bar, KPI cards, 30-day sales,
         ticket categories, events, recent orders, gate scan activity, the 5-step Create Event
         wizard — replacing the Phase 3.3 shell. Non-secret runtime config only. Everything
         shown after sign-in comes from the authenticated /api/organizer/* endpoints, which read
         the same records (and the same SalesReadModel) as the admin console. No sample data.
         The two "signed-in" metas are only present on the response to a request that carried
         an organizer's bearer token (see OrganizerDashboardController). --}}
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
    <link rel="stylesheet" href="/panel-assets/console.css?v={{ $assetVersion }}">
    <link rel="stylesheet" href="/organizer-assets/dashboard.css?v={{ $assetVersion }}">
    <link rel="stylesheet" href="/panel-assets/nav.css?v={{ $assetVersion }}">
    <script src="/panel-assets/nav.js?v={{ $assetVersion }}" defer></script>
    <script src="/organizer-assets/dashboard.js?v={{ $assetVersion }}" defer></script>
    @include('partials.theme')
</head>
<body>
{{-- The bar is the sign-in shell's header; once signed in the console's sidebar and top bar take over (console.css). --}}
<div class="top">
    <header class="bar">
        {{-- Owner rule (2026-11-30): Home takes the user back to the main website (ticket
             buying). The brand is the Home link, and the header carries an explicit Home link
             too; dashboard.js must not hijack either back into the panel. --}}
        @include('partials.brand', ['page' => 'Organizer', 'brandId' => 'homeLink', 'homeHref' => '/organizer'])
        <div class="bar-right">
            <a id="homeNavLink" href="/">Home</a>
            <span id="who" class="muted small"></span>
            <button id="logoutBtn" class="btn ghost" type="button" hidden>Sign out</button>
        </div>
    </header>
    {{-- Phase 4 (shared nav): the shared organizer nav. Empty for visitors; the server fills it only for a
         signed-in organizer. In the console the sidebar carries these links, so the strip is hidden there. --}}
    <div id="panelNav" class="panel-nav-slot" data-nav-source="server" {{ $navArea === 'organizer' ? '' : 'hidden' }}>
        @includeWhen($navArea === 'organizer', 'nav.organizer')
    </div>
    <div id="banner" class="banner" role="status" aria-live="polite" hidden></div>
</div>

<main class="shell-main">
    {{-- ---------------------------------------------------------------- sign-in --}}
    <section id="view-login" class="narrow" hidden>
        <h1>Run your events from one place.</h1>
        <p class="lead muted">Sign in with your organizer account.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <label>Email <input id="loginEmail" class="input" type="email" autocomplete="username" required></label>
            <label>Password <input id="loginPassword" class="input" type="password" autocomplete="current-password" required></label>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small">You stay signed in on this browser until you sign out (or the sign-in expires).</p>
        {{-- Brief F point 8: the organizer sign-up entry, shown when a signed-in account is refused
             the organizer panel (or has a pending application) — the way forward, not a dead end. --}}
        <div id="becomeOrganizer" class="card" hidden>
            <h2>Not an organizer yet?</h2>
            <p id="becomeOrganizerText" class="muted small">This account is not an organizer account yet. Apply to become an organizer — send your ID proof and the Tickabo team will check it.</p>
            <p><a class="btn small" href="/organizer-application">Become an organizer</a></p>
        </div>
    </section>

    {{-- ---------------------------------------------------------------- the console (sidebar + top bar + pages) --}}
    <section id="view-console" data-panel-part hidden>@if($signedIn)
    <div class="console">
        @include('panel.organizer-sidebar')

        <div class="console-main">
            @include('panel.organizer-topbar')

            <div class="pages">
    {{-- ---------------------------------------------------------------- dashboard pages --}}
    <section id="view-dashboard" hidden>
        {{-- ============ Dashboard overview --}}
        <div class="page" data-page="dashboard">
            <div class="page-head"><div><h1>{{ __('panel.dashboard_overview') }}</h1><p class="muted">{{ __('panel.tagline') }} · <span class="tag-bn">আপনার পরবর্তী অভিজ্ঞতা শুরু হোক এখানেই।</span></p></div></div>
            {{-- KPI cards: real counts only (GET /api/organizer/stats, the same read model as the admin console).
                 Every value starts as "—" and is replaced by a real count (0 where nothing exists yet). --}}
            <div class="kpis" id="kpiTiles" aria-label="Overview">
                <div class="kpi"><div class="kpi-top">{{ __('panel.total_orders_org') }}<span class="kpi-icon">@include('panel.icon', ['name' => 'receipt'])</span></div><b class="kpi-num" id="kpiOrders">—</b><span class="muted small">Paid orders across your events</span></div>
                <div class="kpi"><div class="kpi-top">{{ __('panel.tickets_sold') }}<span class="kpi-icon">@include('panel.icon', ['name' => 'ticket'])</span></div><b class="kpi-num" id="kpiSold">—</b><span class="muted small"><span id="kpiUpcoming">—</span> upcoming published events</span></div>
                <div class="kpi"><div class="kpi-top">{{ __('panel.gross_revenue_org') }}<span class="kpi-icon">@include('panel.icon', ['name' => 'wallet'])</span></div><b class="kpi-num" id="kpiRevenue">—</b><span class="muted small">Revenue (paid orders), before the platform's share</span></div>
                <div class="kpi"><div class="kpi-top">{{ __('panel.tickets_checked_in') }}<span class="kpi-icon">@include('panel.icon', ['name' => 'qr'])</span></div><b class="kpi-num" id="kpiAdmitted">—</b><span class="muted small">Check-in rate <span id="kpiCheckin">—</span> · duplicates rejected</span></div>
            </div>

            <div class="grid2">
                <div class="card" id="salesCard">
                    <div class="row"><h2>{{ __('panel.sales_30') }}</h2><span class="badge good" id="salesTotal">—</span></div>
                    <p class="muted small" id="salesInfo">Daily gross from paid orders.</p>
                    <div class="chart" aria-hidden="true">
                        <div class="chart-axis"><span id="salesMax">৳0</span><span id="salesMid"></span><span>৳0</span></div>
                        <div class="chart-bars" id="salesBars"></div>
                        <div class="chart-labels"><span id="salesFrom"></span><span id="salesTo"></span></div>
                    </div>
                    <p class="muted small" id="salesSummary" role="status"></p>
                </div>
                <div class="card" id="categoriesCard">
                    <h2>{{ __('panel.ticket_categories') }}</h2>
                    {{-- Brief E §8: the picked event's own categories only. --}}
                    <label class="small">Event <select id="catEvent" class="input" aria-label="Event for ticket categories"></select></label>
                    <div id="categoryList"><div class="skel skel-line"></div></div>
                </div>
            </div>

            <div class="section-head"><h2>{{ __('panel.events') }}</h2><a class="small" href="/organizer#events" data-goto="events">{{ __('panel.view_all') }}</a></div>
            <ul id="dashEventList" class="event-list" aria-label="Your newest events"></ul>
            <p id="dashEventsEmpty" class="empty" hidden>No events yet. <a href="/organizer#create" data-goto="create">Create your first event.</a></p>

            <div class="grid2 mt">
                <div class="card table-card">
                    <div class="row card-head"><h2>{{ __('panel.recent_orders') }}</h2><a class="btn small" href="/organizer#orders" data-goto="orders">View all orders</a></div>
                    <div class="scroll"><table class="table"><thead><tr><th>Order</th><th>Date</th><th>Event</th><th class="num">Total</th><th>Status</th></tr></thead><tbody id="recentOrdersBody"><tr class="skel-row" aria-hidden="true"><td colspan="5"><div class="skel skel-line"></div></td></tr></tbody></table></div>
                </div>
                <div class="card table-card">
                    <div class="row card-head"><h2>{{ __('panel.gate_scan_activity') }}</h2><a class="btn small" href="/organizer#checkin" data-goto="checkin">{{ __('panel.qr_checkin') }}</a></div>
                    <div class="scroll"><table class="table"><thead><tr><th>Ticket</th><th>What happened</th><th>Result</th></tr></thead><tbody id="recentScansBody"><tr class="skel-row" aria-hidden="true"><td colspan="3"><div class="skel skel-line"></div></td></tr></tbody></table></div>
                </div>
            </div>
        </div>

        {{-- ============ Analytics: event-wise AND day-wise, with a bar chart. Every number is real —
             paid orders only, from the same read model as the admin console. No traffic or conversion
             data exists, so none is invented. (Brief F point 1: replaces the plain "What your numbers
             are made of" table, whose rows cited raw API endpoint names.) --}}
        <div class="page" data-page="analytics" hidden>
            <div class="page-head"><h1>{{ __('panel.analytics') }}</h1></div>
            <div class="kpis" aria-label="Overview">
                <div class="kpi"><div class="kpi-top">Paid orders</div><b class="kpi-num" id="anOrders">—</b><span class="muted small">Orders with status paid</span></div>
                <div class="kpi"><div class="kpi-top">Gross revenue</div><b class="kpi-num" id="anRevenue">—</b><span class="muted small">Sum of paid orders</span></div>
                <div class="kpi"><div class="kpi-top">Tickets sold</div><b class="kpi-num" id="anSold">—</b><span class="muted small">Ticket-type sold quantities</span></div>
                <div class="kpi"><div class="kpi-top">Tickets checked in</div><b class="kpi-num" id="anAdmitted">—</b><span class="muted small">Distinct tickets admitted once at a gate</span></div>
                <div class="kpi"><div class="kpi-top">Events (published · draft · total)</div><b class="kpi-num" id="anEvents">—</b><span class="muted small">Your events</span></div>
                <div class="kpi"><div class="kpi-top">Last 30 days</div><b class="kpi-num" id="anThirty">—</b><span class="muted small">Paid orders by paid date (Dhaka time)</span></div>
            </div>
            <div class="card">
                <div class="row card-head">
                    <h2 id="anChartTitle">Sales by day</h2>
                    <span class="actions">
                        <button id="anViewDayBtn" class="btn primary" type="button">Day-wise</button>
                        <button id="anViewEventBtn" class="btn" type="button">Event-wise</button>
                    </span>
                </div>
                <form id="anFilter" class="filters" autocomplete="off">
                    <label>Event <select id="anEvent" class="input" aria-label="Event for analytics"></select></label>
                    <label id="anDaysRow">Days <select id="anDays" class="input" aria-label="Day range">
                        <option value="7">Last 7 days</option>
                        <option value="30" selected>Last 30 days</option>
                        <option value="90">Last 90 days</option>
                    </select></label>
                </form>
                <div class="chart" aria-hidden="true">
                    <div class="chart-axis"><span id="anChartMax">৳0</span><span id="anChartMid"></span><span>৳0</span></div>
                    <div class="chart-bars" id="anChartBars"></div>
                    <div class="chart-labels"><span id="anChartFrom"></span><span id="anChartTo"></span></div>
                </div>
                <p class="muted small" id="anChartInfo" role="status">Daily gross from paid orders.</p>
                <div class="scroll"><table class="table"><thead><tr id="anTableHead"><th>Date</th><th class="num">Orders</th><th class="num">Tickets</th><th class="num">Gross</th></tr></thead><tbody id="anTableBody"></tbody></table></div>
                <p class="muted small">No other series is shown: Tickabo has no traffic or conversion data, so none is invented.</p>
            </div>
        </div>

        {{-- ============ My events --}}
        <div class="page" data-page="events" hidden>
            <div class="page-head"><div><h1>{{ __('panel.my_events') }}</h1><p id="eventsInfo" class="lead muted"></p></div><a class="btn primary" href="/organizer#create" data-goto="create">{{ __('panel.create_event') }}</a></div>
            {{-- Brief F point 4: type filter (Published / Draft) + date filter beside it, at the top of the Events list. --}}
            <form class="filters" id="eventsFilter" autocomplete="off">
                <label>Type
                    <select id="eventsStatusFilter" class="input" aria-label="Filter events by type">
                        <option value="all">All types</option>
                        <option value="published">Published</option>
                        <option value="draft">Draft</option>
                    </select>
                </label>
                <label>Date
                    <input id="eventsDateFilter" class="input" type="date" aria-label="Filter events by start date">
                </label>
            </form>
            {{-- Skeleton placeholders (audit #1): loadEvents clears this list when real events arrive. --}}
            <ul id="eventList" class="event-list" aria-label="Your events">
                <li class="skel-event" aria-hidden="true"><div class="skel skel-line skel-w40"></div><div class="skel skel-line skel-w80"></div></li>
                <li class="skel-event" aria-hidden="true"><div class="skel skel-line skel-w40"></div><div class="skel skel-line skel-w80"></div></li>
            </ul>
            <p id="eventsEmpty" class="empty" hidden>No events yet. Create your first draft with Create Event.</p>
            <div class="card mt" id="approvalCard">
                <h2>Approval, then publish</h2>
                <p class="muted small">Creating an event files an approval request automatically. Once it is approved, publish the event from its card — it then appears on the public home page for ticket buyers. An unapproved event never appears there.</p>
            </div>
        </div>

        {{-- ============ Create Event (Brief E §10): five steps in order — 1 Basic info (here), then on the event's page
             2 Tickets, 3 Gates (add a gate, pick which tickets use it), 4 Payment, 5 Review & publish. Extra options
             stay folded under "Advanced settings". --}}
        <div class="page" data-page="create" hidden>
            <div class="page-head"><h1>{{ __('panel.create_event') }}</h1></div>
            <ol class="steps" aria-label="Create Event steps">
                <li aria-current="step">1 · Basic info</li><li>2 · Tickets</li><li>3 · Gates</li><li>4 · Payment</li><li>5 · Review &amp; publish</li>
            </ol>
            <form id="createForm" class="card grid" autocomplete="off">
                <h2 class="span">Step 1 · Basic info</h2>
                <label id="createOrgRow" hidden>Organizer <select id="createOrg" class="input"></select></label>
                <label class="span">Event name <input id="createTitle" class="input" type="text" maxlength="200" placeholder="e.g. Dhaka Winter Music Night" required></label>
                <label>Starts <input id="createStarts" class="input" type="datetime-local" required></label>
                <label>Ends <input id="createEnds" class="input" type="datetime-local" required></label>
                <label class="span">Venue <input id="createVenue" class="input" type="text" maxlength="200" placeholder="e.g. Bangabandhu International Conference Center, Dhaka"></label>
                {{-- Brief H, H-F1b: the event description — optional. Shown on the public event page under
                     "ইভেন্ট সম্পর্কে" when filled in; blank stays empty and the page shows nothing. --}}
                <label class="span">Event description (optional)
                    <textarea id="createDescription" class="input" rows="4" maxlength="5000" placeholder="e.g. Three days of winter music — gates open at 5pm."></textarea>
                    <span class="muted small" id="createDescriptionCount">0 / 5,000</span>
                    <span class="muted small">Shown on the public event page. Leave it blank if you have nothing to add yet — you can add it later from the event page.</span>
                </label>
                <details class="advanced span">
                    <summary>Advanced settings</summary>
                    <div class="advanced-body">
                        {{-- OD-046: where the event is listed on the public home page. The list is Event::CATEGORIES. --}}
                        <label>Home page category (optional)
                            <select id="createCategory" class="input">
                                <option value="">No category</option>
                                @foreach (\App\Modules\Events\Models\Event::CATEGORIES as $category)
                                    <option value="{{ $category }}">{{ ucfirst($category) }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                </details>
                <p class="muted small span">Saved as a draft: nobody can see it or buy tickets yet. Next: add your tickets.</p>
                <div class="actions span"><button class="btn primary" type="submit">Save and go to step 2</button></div>
            </form>
        </div>

        {{-- ============ Ticket types / Studio / Attendees / QR check-in: pick an event, open its section --}}
        <div class="page" data-page="types" hidden>
            {{-- Brief E §8: one event at a time — only the picked event's own ticket categories are listed. --}}
            <div class="page-head"><div><h1>{{ __('panel.ticket_types') }}</h1><p class="muted">Pick an event to see its ticket categories (price, how many, how many sold).</p></div></div>
            <form class="filters" autocomplete="off" id="typesEventForm"><label>Event <select id="typesEvent" class="input"></select></label></form>
            <div class="card table-card scroll"><table class="table"><thead><tr><th>Category</th><th class="num">Price</th><th class="num">Sold / total</th><th></th></tr></thead><tbody id="typesOverviewBody"></tbody></table></div>
        </div>

        <div class="page" data-page="studio" hidden>
            <div class="page-head"><div><h1>{{ __('panel.ticket_studio') }}</h1><p class="muted">One theme per event; every category prints on that theme with its own gradient. Open an event's Studio to pick the theme, design each category, try header artwork on the sample ticket and preview the ticket.</p></div></div>
            <div class="card table-card scroll"><table class="table"><thead><tr><th>Event</th><th>Status</th><th></th></tr></thead><tbody id="studioBody"><tr><td colspan="3" class="none">Loading events…</td></tr></tbody></table></div>
            <p class="muted small">{{ __('panel.soon_studio_pdf') }}</p>
        </div>

        <div class="page" data-page="seating" hidden>
            <div class="page-head"><h1>{{ __('panel.seating') }}</h1></div>
            <div class="soon-card"><div class="q-head"><b>{{ __('panel.seating') }}</b><span class="badge soon">{{ __('panel.coming_soon') }}</span></div><p class="muted">{{ __('panel.soon_seating') }}</p></div>
        </div>

        {{-- ============ Orders: every order across own events (GET /api/organizer/orders, the same rows the admin lists) --}}
        <div class="page" data-page="orders" hidden>
            <div class="page-head"><div><h1>{{ __('panel.orders') }}</h1><p id="allOrdersInfo" class="muted"></p></div></div>
            <form id="allOrdersFilter" class="filters" autocomplete="off">
                {{-- Brief F point 6b: event dropdown — All shows all orders, one event shows only its orders. --}}
                <label>Event
                    <select id="allOrdersEvent" class="input">
                        <option value="">All events</option>
                    </select>
                </label>
                <label>Status
                    <select id="allOrdersStatus" class="input">
                        <option value="">All</option><option value="paid">Paid</option><option value="pending_payment">Awaiting payment</option><option value="payment_review">In review</option><option value="payment_failed">Payment failed</option><option value="expired">Expired</option><option value="cancelled">Cancelled</option><option value="refunded">Refunded</option>
                    </select>
                </label>
                <label>Order code <input id="allOrdersQ" class="input mono" type="text" maxlength="20" placeholder="OR-…"></label>
                <div class="actions"><button class="btn primary" type="submit">Show</button></div>
            </form>
            <div class="card table-card scroll"><table class="table"><thead><tr><th>Order</th><th>Event</th><th>Customer</th><th class="num">Tickets</th><th class="num">Total</th><th>Placed</th><th>Status</th></tr></thead><tbody id="allOrdersBody"></tbody></table></div>
            <div class="pager"><button id="allOrdersPrev" class="btn" type="button">Newer</button><button id="allOrdersNext" class="btn" type="button">Older</button></div>
        </div>

        <div class="page" data-page="attendees" hidden>
            <div class="page-head"><div><h1>{{ __('panel.attendees') }}</h1><p class="muted">Ticket holders per event — ticket code, category, holder, status and check-in time. Never a QR credential.</p></div></div>
            <div class="card table-card scroll"><table class="table"><thead><tr><th>Event</th><th>Status</th><th>Dates</th><th></th></tr></thead><tbody id="attendeesBody"></tbody></table></div>
        </div>

        <div class="page" data-page="checkin" hidden>
            <div class="page-head"><div><h1>{{ __('panel.qr_checkin') }}</h1><p class="muted">Gate scans across your events, newest first. A ticket is admitted once — online or offline; a second scan is blocked.</p></div><button id="checkinRefresh" class="btn" type="button">{{ __('panel.refresh') }}</button></div>
            <div class="card table-card scroll"><table class="table"><thead><tr><th>When</th><th>Ticket</th><th>Event · gate</th><th>Mode</th><th>Result</th></tr></thead><tbody id="checkinBody"></tbody></table></div>
            <div class="section-head"><h2>Per event</h2></div>
            <div class="card table-card scroll"><table class="table"><thead><tr><th>Event</th><th>Status</th><th>Dates</th><th></th></tr></thead><tbody id="checkinEventsBody"></tbody></table></div>
            {{-- Brief F point 8: the organizer sign-up entry kept in the check-in section — a signed-in
                 user who is not an organizer yet applies here instead of hitting a dead end. --}}
            <div class="card">
                <h2>Become an organizer</h2>
                <p class="muted small">Want to list your own events? Apply to become an organizer — send your ID proof and the Tickabo team will check it.</p>
                <p><a class="btn small" href="/organizer-application">Become an organizer</a></p>
            </div>
        </div>

        <div class="page" data-page="coupons" hidden>
            <div class="page-head"><h1>{{ __('panel.coupons') }}</h1></div>
            <div class="soon-card"><div class="q-head"><b>{{ __('panel.coupons') }}</b><span class="badge soon">{{ __('panel.coming_soon') }}</span></div><p class="muted">{{ __('panel.soon_coupons') }}</p></div>
        </div>
        <div class="page" data-page="promotions" hidden>
            <div class="page-head"><h1>{{ __('panel.promotions') }}</h1></div>
            <div class="soon-card"><div class="q-head"><b>{{ __('panel.promotions') }}</b><span class="badge soon">{{ __('panel.coming_soon') }}</span></div><p class="muted">{{ __('panel.soon_promotions') }}</p></div>
        </div>

        {{-- ============ Revenue & payouts --}}
        <div class="page" data-page="revenue" hidden>
            <div class="page-head"><h1>{{ __('panel.revenue_payouts') }}</h1></div>
            <div class="grid2">
                <div class="card">
                    <h2>How a sale is split</h2>
                    <p class="kpi-num" id="revGross">—</p><p class="muted small">Gross from paid orders across your events.</p>
                    <ol class="split">
                        <li><span><b>Tickabo's platform share</b> is taken first.</span></li>
                        <li><span><b>The payment gateway's charge</b> per transaction comes next.</span></li>
                        <li><span><b>The rest is yours.</b> Payments go to the platform first, never straight to you; you then ask for a payout below.</span></li>
                    </ol>
                </div>
                <div class="card" id="payoutCard">
                    <h2>Payouts</h2>
                    <p class="muted small">1 · You ask for an amount up to your available balance · 2 · the platform sends the money by hand, in part or in full · 3 · each payment and admin note shows in your history below.</p>
                    <p class="muted small">Available to request: <b id="payoutAvailable">—</b> · already paid out <span id="payoutDisbursed">—</span> · waiting on open requests <span id="payoutReserved">—</span>.</p>
                    <form id="payoutForm" class="stack" autocomplete="off">
                        <label>Amount (৳) <input id="payoutAmount" class="input" type="number" min="1" step="0.01" required></label>
                        <label>Method <input id="payoutMethod" class="input" type="text" maxlength="255" placeholder="bKash, Nagad or bank" required></label>
                        <label>Account details <input id="payoutDetails" class="input" type="text" maxlength="500" placeholder="Wallet or account number (optional)"></label>
                        <label>Event <select id="payoutEvent" class="input"></select></label>
                        <button class="btn primary" type="submit">Request a payout</button>
                    </form>
                    <p class="muted small">Requests are paid by hand — this records the request only.</p>
                    <ul id="payoutList" class="payout-list" aria-label="Past payout requests">
                        <li class="skel-payout" aria-hidden="true"><div class="skel skel-line skel-w60"></div><div class="skel skel-line skel-w80"></div></li>
                    </ul>
                    <p id="payoutsEmpty" class="empty" hidden>No payout requests yet.</p>
                </div>
            </div>
            {{-- Brief F point 25 (Group E): Balance — total after Tickabo's share + per-event breakdown. --}}
            <div class="card" id="balanceCard">
                <h2>Balance</h2>
                <p class="kpi-num" id="balTotal">—</p>
                <p class="muted small">Available to request now. Gross <span id="balGross2">—</span> · Tickabo's share <span id="balShare2">—</span> · your earnings <span id="balNet2">—</span> · already paid out <span id="balPayouts2">—</span> · waiting on open requests <span id="balReserved2">—</span>.</p>
                <div class="card table-card scroll">
                    <table class="table"><thead><tr><th>Event</th><th class="num">Tickets sold</th><th class="num">Money in</th><th class="num">Tickabo's share</th><th class="num">Yours</th><th>Tickets sold</th></tr></thead>
                        <tbody id="balEventsBody"></tbody></table>
                </div>
                <p id="balInfo" class="muted small">Paid orders only, your events only.</p>
            </div>
        </div>

        {{-- ============ Team management: Gate Code model + the Staff Connection Requests inbox --}}
        <div class="page" data-page="team" hidden>
            <div class="page-head"><h1>{{ __('panel.team') }}</h1></div>
            {{-- Brief N2 C: create-staff + printable slips ON the Team page (was only
                 inside one event's Staff tab, so it could not be found from here). --}}
            <div class="card" id="teamPageBox">
                <h2>Team — create staff</h2>
                <p class="muted small">Pick an event and a gate: the system makes each person's login ID and password before the event. Print the slips and hand one to each person — they sign in on the Staff tab and their gate is already set. Passwords are shown once only. Backup: staff can also self-register and you accept or reject them below.</p>
                <form id="teamPageForm" class="grid" autocomplete="off">
                    <label>Event <select id="tpEvent" class="input" required></select></label>
                    <label>Gate <select id="tpGate" class="input" required></select></label>
                    <label>Name (optional) <input id="tpName" class="input" type="text" maxlength="100" placeholder="e.g. Gate team"></label>
                    <label>How many <input id="tpCount" class="input" type="number" min="1" max="50" value="1"></label>
                    <div class="actions span"><button class="btn primary" type="submit">+ Create staff</button></div>
                </form>
                <div id="tpSlips" hidden>
                    <p class="small"><strong>Staff slips — shown once.</strong> Print now; passwords cannot be shown again.</p>
                    <div id="tpSlipList"></div>
                    <div class="actions"><button id="tpPrint" class="btn primary" type="button">Print slips</button>
                    <button id="tpSlipsHide" class="btn ghost" type="button">Hide slips</button></div>
                </div>
                <style>
                    #tpSlipList .staff-slip{border:1.5px dashed #888;border-radius:10px;padding:14px 16px;margin:10px 0;page-break-inside:avoid}
                    #tpSlipList .staff-slip h4{margin:0 0 6px}#tpSlipList .staff-slip p{margin:3px 0}
                    @media print{body *{visibility:hidden}#tpSlips,#tpSlips *{visibility:visible}#tpSlips{position:absolute;inset:0 auto auto 0;width:100%}#tpPrint,#tpSlipsHide{display:none}}
                </style>
            </div>
            <div class="card">
                <h2>Gate Code is the approval</h2>
                <p class="muted small">Issue a Gate Code per event + gate (event page → Gate Codes). When a staff member types it in the scanner app, their account link, gate assignment, device registration and offline ticket list all happen automatically. Gate staff can only scan QR tickets — they can never open this panel. Revoking a staff member stops their scanner at that gate.</p>
            </div>
            {{-- Phase 4 (Brief B §3B): the Staff Connection Requests inbox. The SAME records as the admin console's
                 staff connect list and each event's Staff tab: answering here updates every view. Visibility is
                 the existing rule (DECISION-1 still open): a request shows here when the person opened one of your
                 events' staff links, has worked one of your events before, or shows you the SC- code on their phone. --}}
            <div class="card" id="inboxCard">
                <h2>Staff connection requests</h2>
                <p class="muted small">People who signed in to the scanner app and tapped the connect button, for any of your events. A first-time request from the plain scanner, with no event and no code, is only visible to the platform admin until they show you their code.</p>
                <form id="inboxFind" class="inline" autocomplete="off">
                    <label>Code on the person's phone <input id="inboxCode" class="input mono" type="text" maxlength="12" placeholder="SC-XXXXXX" spellcheck="false" autocapitalize="characters"></label>
                    <button class="btn" type="submit">Find request</button>
                    <button id="inboxRefresh" class="btn ghost" type="button">{{ __('panel.refresh') }}</button>
                </form>
                <div class="scroll">
                    <table class="table">
                        <thead><tr><th>Person</th><th>Event</th><th>Phone</th><th>Code</th><th>Asked</th><th>Status</th><th>Gate</th><th></th></tr></thead>
                        <tbody id="inboxBody">
                            <tr class="skel-row" aria-hidden="true"><td colspan="8"><div class="skel skel-line"></div></td></tr>
                        </tbody>
                    </table>
                </div>
                <p id="inboxInfo" class="muted small"></p>
                <p class="muted small">Approving picks one of that event's gates; the phone that asked then sets itself up. A request with no event yet needs one of your events picked first.</p>
            </div>
        </div>

        {{-- ============ Settings --}}
        <div class="page" data-page="settings" hidden>
            <div class="page-head"><h1>{{ __('panel.settings') }}</h1></div>
            <form id="languageForm" class="card" autocomplete="off">
                <h2>{{ __('panel.language') }}</h2>
                <p class="muted small">{{ __('panel.language_note') }}</p>
                <div class="inline">
                    <label>{{ __('panel.language') }}
                        <select id="languageSelect" class="input">
                            <option value="en" @selected(app()->getLocale() === 'en')>{{ __('panel.lang_en') }}</option>
                            <option value="bn" @selected(app()->getLocale() === 'bn')>{{ __('panel.lang_bn') }}</option>
                        </select>
                    </label>
                    <button class="btn primary" type="submit">{{ __('panel.save_language') }}</button>
                </div>
            </form>
            <div class="card">
                <h2>{{ __('panel.account') }}</h2>
                <table class="table"><tbody>
                    <tr><td>Name</td><td id="setName"></td></tr>
                    <tr><td>Email</td><td id="setEmail"></td></tr>
                    <tr><td>Organizer profile</td><td id="setOrgs"></td></tr>
                </tbody></table>
                <p class="muted small">To change your password, sign out and use "Forgot your password?" on the sign-in page.</p>
            </div>
        </div>
    </section>

    {{-- ---------------------------------------------------------------- one event --}}
    <section id="view-event" hidden>
        <p><a id="backLink" class="back" href="{{ $panelUrl }}">All events</a></p>
        <div class="event-head"><h1 id="evTitle"></h1></div>
        <p class="tags">
            <span id="evCode" class="pill mono"></span>
            <span id="evStatus" class="pill"></span>
        </p>
        <p id="evMeta" class="lead muted"></p>
        {{-- Brief E §10: the Create Event steps continue here after step 1 (?wizard=…), in order. Each step opens the
             tab that does it, all on existing endpoints; Back / Next move between them. Shown only in wizard mode. --}}
        <div class="wizard" id="wizard" hidden>
            <b>Create Event</b>
            <ol class="steps" id="wizardSteps" aria-label="Create Event steps">
                <li class="done">1 · Basic info</li><li data-step="types">2 · Tickets</li><li data-step="gates">3 · Gates</li><li data-step="gateways">4 · Payment</li><li data-step="publish">5 · Review &amp; publish</li>
            </ol>
            <p id="wizardHint" class="muted small"></p>
            <div class="actions"><button id="wizardBack" class="btn" type="button">Back</button><span><button id="wizardExit" class="btn ghost" type="button">Leave the wizard</button> <button id="wizardNext" class="btn primary" type="button">Next</button></span></div>
        </div>
        {{-- MISMATCH-047: publishing lives here, wired to the existing publish / approval-request
             endpoints by dashboard.js (renderPublishCard). No button here is ever dead: every
             control shown is backed by an API that exists and is called. --}}
        <div class="card" id="publishCard">
            <h2>Publishing</h2>
            <p id="publishStatus" class="muted small"></p>
            {{-- Brief E follow-up item 8: step 5 (Review & publish) as a checklist a beginner can read.
                 The four rows are filled in by dashboard.js (renderPublishChecklist) from the same data
                 the wizard steps write; each row shows what is ready or exactly what is still missing. --}}
            <ul id="publishChecklist" class="checklist" aria-label="Before you publish" hidden>
                <li data-check="tickets"><span class="mark" aria-hidden="true"></span><b>Tickets</b> <span class="check-state">Checking…</span></li>
                <li data-check="gates"><span class="mark" aria-hidden="true"></span><b>Gates</b> <span class="check-state">Checking…</span></li>
                <li data-check="payment"><span class="mark" aria-hidden="true"></span><b>Payment</b> <span class="check-state">Checking…</span></li>
                <li data-check="approval"><span class="mark" aria-hidden="true"></span><b>Approval</b> <span class="check-state">Checking…</span></li>
            </ul>
            <div id="publishActions" class="actions"></div>
        </div>
        <nav id="tabs" class="tabs" aria-label="Event sections">
            <button type="button" class="tab" data-tab="types">Tickets</button>
            <button type="button" class="tab" data-tab="gates">Gates</button>
            <button type="button" class="tab" data-tab="codes">Gate codes</button>
            <button type="button" class="tab" data-tab="gateways">Payment</button>
            <button type="button" class="tab" data-tab="orders">Orders</button>
            <button type="button" class="tab" data-tab="scans">Scans</button>
        </nav>
        {{-- Brief E §10: extra options, folded so the main steps stay simple. --}}
        <details class="advanced" id="advancedSettings">
            <summary>Advanced settings</summary>
            <div class="advanced-body">
                <nav class="tabs" aria-label="Advanced settings">
                    <button type="button" class="tab" data-tab="staff">Staff</button>
                    <button type="button" class="tab" data-tab="artwork">Pictures</button>
                    <button type="button" class="tab" data-tab="theme">Ticket design</button>
                </nav>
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
            <span class="muted small">Which filter on the home page shows this event. With no category it shows under All events only.</span>
        </form>
            </div>
        </details>

        {{-- Brief H, H-F1b: the event description, edited here after creation. Saved through the same
             existing PATCH /api/organizer/events/{event}; blank clears it and the public page then shows nothing.
             H-F1b v2 (F1b-3, F1b-4): moved OUT of the Advanced settings details above so it is always
             visible — the create-form hint says "you can add it later from the event page", and inside
             the folded details it could not be found. Stacked (class "card", not "card inline") so the
             4-row textarea, button and hint are not squeezed into one flex row. --}}
        {{-- Brief K: event edit. Title, venue and dates were only settable at creation — the PATCH
             endpoint always accepted them, but no form sent them, so "edit the event" was impossible.
             Only changed fields are sent; the server still refuses title/date changes after sales. --}}
        <form id="eventEditForm" class="card grid" autocomplete="off">
            <h3 class="span">Edit event</h3>
            <label class="span">Event name <input id="evEditTitle" class="input" type="text" maxlength="200" required></label>
            <label>Starts <input id="evEditStarts" class="input" type="datetime-local" required></label>
            <label>Ends <input id="evEditEnds" class="input" type="datetime-local" required></label>
            <label class="span">Venue <input id="evEditVenue" class="input" type="text" maxlength="200" placeholder="e.g. Bangabandhu International Conference Center, Dhaka"></label>
            <p class="muted small span">After tickets are sold, only the venue (and the description and category) can still change.</p>
            <div class="actions span"><button class="btn primary" type="submit">Save event</button></div>
        </form>

        <form id="descriptionForm" class="card" autocomplete="off">
            <label>Event description (optional)
                <textarea id="evDescription" class="input" rows="4" maxlength="5000" placeholder="e.g. Three days of winter music — gates open at 5pm."></textarea>
            </label>
            <span class="muted small" id="evDescriptionCount">0 / 5,000</span>
            <button class="btn" type="submit">Save description</button>
            <span class="muted small">Shown on the public event page under "ইভেন্ট সম্পর্কে". Leave it blank to show nothing there.</span>
        </form>

        {{-- ticket types --}}
        <div class="panel" id="panel-types" hidden>
            <h2>Tickets</h2>
            <p class="muted small">Each ticket category (for example General and VIP) with its price and how many you sell.</p>
            <p id="typesTotals" class="muted small"></p>
            <div class="scroll">
                <table class="table">
                    <thead><tr><th>Name</th><th>Status</th><th class="num">Price</th><th class="num">Total</th><th class="num">Sold</th><th class="num">Held</th><th class="num">Left</th><th class="num">Max per order</th><th>On sale</th><th></th></tr></thead>
                    <tbody id="typesBody"></tbody>
                </table>
            </div>
            <form id="typeEditForm" class="card grid" autocomplete="off" hidden>
                <h3 id="typeEditTitle" class="span"></h3>
                <label>Name <input id="typeEditName" class="input" type="text" maxlength="100" required></label>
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
                <h3 class="span">Add a ticket category</h3>
                <label>Name <input id="typeName" class="input" type="text" maxlength="100" placeholder="e.g. General or VIP" required></label>
                <label>Price (৳, 0 for free) <input id="typePrice" class="input" type="number" min="0" step="0.01" required></label>
                <label>How many tickets <input id="typeTotal" class="input" type="number" min="1" step="1" required></label>
                <details class="advanced span">
                    <summary>Advanced settings</summary>
                    <div class="advanced-body grid">
                        <label>Max per order <input id="typeMax" class="input" type="number" min="1" step="1" placeholder="Default"></label>
                        <label>Sale starts <input id="typeStarts" class="input" type="datetime-local"></label>
                        <label>Sale ends <input id="typeEnds" class="input" type="datetime-local"></label>
                        <p class="muted small span">Leave the sale dates empty to sell from now until the event starts.</p>
                    </div>
                </details>
                <div class="actions span"><button class="btn primary" type="submit">Add ticket category</button></div>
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
                <label>New gate <input id="gateName" class="input" type="text" maxlength="100" placeholder="e.g. Main Gate" required></label>
                <button class="btn primary" type="submit">Add gate</button>
            </form>
            {{-- Brief E §6 / OD-049: which gate lets in which ticket category. Every category needs at least one gate
                 before the event can be published. Ticking one gate for several categories is the organizer's
                 permission for that gate's staff to scan all of them. The gate's name is printed on the ticket. --}}
            <div class="card" id="assignCard">
                <h3>Which tickets use which gate</h3>
                <p class="muted small">Tick the gate(s) for each ticket category. Staff at a gate can only scan the categories ticked for that gate.</p>
                <form id="assignForm" autocomplete="off">
                    <div id="assignGrid" class="assign-grid"></div>
                    <p id="bindingsInfo" class="muted small" role="status"></p>
                    <div class="actions">
                        <button id="assignAllBtn" class="btn" type="button" hidden></button>
                        <button id="assignSave" class="btn primary" type="submit">Save gates</button>
                    </div>
                </form>
            </div>
        </div>

        {{-- gate codes --}}
        <div class="panel" id="panel-codes" hidden>
            <h2>Gate codes</h2>
            <p class="muted small">One code per gate. Give it to the people scanning there: they sign in on the scanner and type it once. You can see and copy a gate's code here at any time. A new code for a gate replaces the old one.</p>
            {{-- Kept for the moment right after issuing (the new code, highlighted); the table below always shows it too. --}}
            <div id="codeReveal" class="card reveal" hidden>
                <p class="small">New code for <strong id="codeRevealGate"></strong>:</p>
                <p id="codeRevealCode" class="code mono"></p>
                <p class="small muted">Scanner: <span id="codeRevealUrl" class="mono"></span></p>
                <div class="actions">
                    <button id="codeCopyBtn" class="btn" type="button">Copy code</button>
                    <button id="codeHideBtn" class="btn ghost" type="button">Close</button>
                </div>
            </div>
            <div class="scroll">
                <table class="table">
                    <thead><tr><th>Gate</th><th>Code</th><th>Status</th><th>Expires</th><th class="num">Joined</th><th>Issued</th><th></th></tr></thead>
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
            {{-- Brief N item 11: Organizer Team. Create staff (generated ID + password, shown once,
                 printable slips, gate ready beforehand) + accept/reject self-registered staff. --}}
            <div id="teamBox" class="card">
                <h3>Team — create staff</h3>
                <p class="muted small">Create staff for a gate before the event: the system makes each person's login ID and password. Print the slips and hand one to each person — they sign in on the Staff tab and their gate is already set. Passwords are shown once only; use Reset to make a new one. Backup: staff can also self-register with this event's code (<span id="teamEventCode" class="mono"></span>) and you accept or reject them below.</p>
                <form id="teamForm" class="grid" autocomplete="off">
                    <label>Gate <select id="teamGate" class="input" required></select></label>
                    <label>Name (optional) <input id="teamName" class="input" type="text" maxlength="100" placeholder="e.g. Gate team"></label>
                    <label>How many <input id="teamCount" class="input" type="number" min="1" max="50" value="1"></label>
                    <label>Auto-freeze days after event (optional) <input id="teamAutoFreeze" class="input" type="number" min="0" max="365" placeholder="Default"></label>
                    <div class="actions span"><button class="btn primary" type="submit">+ Create staff</button></div>
                </form>
                <div id="teamSlips" hidden>
                    <p class="small"><strong>Staff slips — shown once.</strong> Print now; passwords cannot be shown again (Reset makes a new one).</p>
                    <div id="teamSlipList"></div>
                    <div class="actions"><button id="teamPrint" class="btn primary" type="button">Print slips</button>
                    <button id="teamSlipsHide" class="btn ghost" type="button">Hide slips</button></div>
                </div>
                <h4>Team members &amp; staff requests</h4>
                <div class="scroll">
                    <table class="table">
                        <thead><tr><th>Person</th><th>How</th><th>Status</th><th>Gate</th><th></th></tr></thead>
                        <tbody id="teamBody"></tbody>
                    </table>
                </div>
            </div>
            <style>
                .staff-slip{border:1.5px dashed #888;border-radius:10px;padding:14px 16px;margin:10px 0;page-break-inside:avoid}
                .staff-slip h4{margin:0 0 6px}.staff-slip p{margin:3px 0}.staff-slip .mono{font-family:ui-monospace,monospace;word-break:break-all}
                @media print{body *{visibility:hidden}#teamSlips,#teamSlips *{visibility:visible}#teamSlips{position:absolute;inset:0 auto auto 0;width:100%}#teamPrint,#teamSlipsHide{display:none}}
            </style>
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

        {{-- artwork & media (OD-046): the event's own three images, on the existing organizer artwork endpoints. --}}
        <div class="panel" id="panel-artwork" hidden>
            <h2>Pictures</h2>
            <div class="for-event"><b>Uploading for this event only</b><p class="muted small" id="artworkFor"></p></div>
            <div class="slots">
                <form class="slot" data-slot="header" autocomplete="off"><div class="slot-art" id="artHeader"><b>Header artwork</b><span class="muted small">Event page hero image</span></div><input class="input" type="file" accept="image/png,image/jpeg,image/webp" aria-label="Header artwork"><div class="actions"><button class="btn primary" type="submit">Upload</button><button class="btn ghost" type="button" data-remove hidden>Remove</button></div></form>
                <form class="slot" data-slot="footer" autocomplete="off"><div class="slot-art" id="artFooter"><b>Footer strip</b><span class="muted small">Thin banner under the ticket</span></div><input class="input" type="file" accept="image/png,image/jpeg,image/webp" aria-label="Footer strip"><div class="actions"><button class="btn primary" type="submit">Upload</button><button class="btn ghost" type="button" data-remove hidden>Remove</button></div></form>
                <form class="slot" data-slot="promo" autocomplete="off"><div class="slot-art" id="artPromo"><b>Promo poster</b><span class="muted small">Share &amp; social artwork</span></div><input class="input" type="file" accept="image/png,image/jpeg,image/webp" aria-label="Promo poster"><div class="actions"><button class="btn primary" type="submit">Upload</button><button class="btn ghost" type="button" data-remove hidden>Remove</button></div></form>
            </div>
            <p class="muted small">PNG, JPEG or WebP. Keep important text in the middle of the picture. A picture shows publicly once the event is published.</p>
        </div>

        {{-- ticket theme --}}
        <div class="panel" id="panel-theme" hidden>
            <h2>Ticket design</h2>
            <p class="muted small">How this event's tickets look. Each ticket category has its own design. The Tickabo team sets the designs: ask them if you want a change. Here you can see each category's ticket.</p>
            <form id="themeForm" class="stack" autocomplete="off" hidden>
                <label>Ticket category <select id="themeClass" class="input" aria-label="Ticket category"></select></label>
                <label hidden>Or a new category name <input id="themeClassCustom" class="input" type="text" maxlength="100" placeholder="e.g. Student" aria-label="New category name"></label>
                <p id="themeClassSaved" class="muted small"></p>
                <div id="themeChoices" class="choices" role="radiogroup" aria-label="Theme"></div>
                <div id="themeCustom" class="card grid" hidden>
                    <label>Main colour <input id="themePrimary" class="input color" type="color" value="#111827"></label>
                    <label>Accent colour <input id="themeAccent" class="input color" type="color" value="#2563EB"></label>
                    <label>Layout <select id="themeLayout" class="input"></select></label>
                </div>
                <div class="actions"><button class="btn primary" type="submit">Save theme</button></div>
            </form>
            <label class="stack">Ticket category <select id="themePreviewClass" class="input" aria-label="Ticket category to preview"></select></label>
            <form id="bannerForm" class="card stack" autocomplete="off" hidden>
                <h3>Banner or logo</h3>
                <p id="bannerInfo" class="muted small"></p>
                <input id="bannerFile" class="input" type="file" accept="image/png,image/jpeg,image/webp" aria-label="Banner image">
                <div class="actions">
                    <button class="btn" type="submit">Upload banner</button>
                    <button id="bannerRemove" class="btn ghost" type="button" hidden>Remove banner</button>
                </div>
            </form>
            <h3>Preview</h3>
            <p class="muted small">The preview shows the ticket category picked above.</p>
            <iframe id="themePreview" class="preview" sandbox="" title="Ticket preview"></iframe>
        </div>

        {{-- payment gateways --}}
        <div class="panel" id="panel-gateways" hidden>
            <h2>Payment</h2>
            <p class="muted small">How buyers pay for this event. An event with paid tickets needs at least one payment method before it can go on sale.</p>
            <p id="gatewaysOffered" class="small"></p>
            <form id="gatewaysForm" class="card stack" autocomplete="off">
                <div id="gatewaysChoices" class="stack"></div>
                <p id="gatewaysNote" class="muted small" hidden></p>
                <div class="actions"><button id="gatewaysSave" class="btn primary" type="submit">Save payment methods</button></div>
            </form>
        </div>
    </section>
            </div>
        </div>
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
