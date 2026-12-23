{{-- Brief F point 7: the organizer console sidebar, shared by the dashboard and the History
     page. Same items, grouping and order as the organizer dashboard: Overview (Dashboard,
     Analytics), Event Management (My Events, Create Event, Ticket Types, Ticket Studio, Seating),
     Sales & Operations (Orders, Attendees, QR Check-in, Coupons, Promotions), Finance & Settings
     (Revenue & payouts, Team, Settings). History lives in the side foot, as on the dashboard;
     the History page passes $active = 'history' and gets the highlight there. --}}
<aside class="sidebar" aria-label="Organizer">
    <div class="side-brand">
        <a class="logo" href="/organizer" aria-label="Tickabo — {{ __('panel.dashboard') }}">T</a>
        <div><b>Tickabo</b><span class="sub">{{ __('panel.tagline') }}</span></div>
        <span class="tag-bn">আপনার পরবর্তী অভিজ্ঞতা শুরু হোক এখানেই।</span>
    </div>
    <nav class="side-nav" aria-label="Organizer">
        <div class="side-group">{{ __('panel.g_overview') }}</div>
        <a class="side-link" href="/organizer#dashboard" data-page="dashboard">@include('panel.icon', ['name' => 'grid']){{ __('panel.dashboard') }}</a>
        <a class="side-link" href="/organizer#analytics" data-page="analytics">@include('panel.icon', ['name' => 'chart']){{ __('panel.analytics') }}</a>

        <div class="side-group">{{ __('panel.g_event_management') }}</div>
        <a class="side-link" href="/organizer#events" data-page="events">@include('panel.icon', ['name' => 'calendar']){{ __('panel.my_events') }}</a>
        <a class="side-link" href="/organizer#create" data-page="create">@include('panel.icon', ['name' => 'plus']){{ __('panel.create_event') }}</a>
        <a class="side-link" href="/organizer#types" data-page="types">@include('panel.icon', ['name' => 'ticket']){{ __('panel.ticket_types') }}</a>
        <a class="side-link" href="/organizer#studio" data-page="studio">@include('panel.icon', ['name' => 'palette']){{ __('panel.ticket_studio') }}</a>
        <a class="side-link" href="/organizer#seating" data-page="seating">@include('panel.icon', ['name' => 'seat']){{ __('panel.seating') }}<span class="soon">{{ __('panel.coming_soon') }}</span></a>

        <div class="side-group">{{ __('panel.g_sales_ops') }}</div>
        <a class="side-link" href="/organizer#orders" data-page="orders">@include('panel.icon', ['name' => 'receipt']){{ __('panel.orders') }}<span id="navOrders" class="count" hidden></span></a>
        <a class="side-link" href="/organizer#attendees" data-page="attendees">@include('panel.icon', ['name' => 'users']){{ __('panel.attendees') }}</a>
        <a class="side-link" href="/organizer#checkin" data-page="checkin">@include('panel.icon', ['name' => 'qr']){{ __('panel.qr_checkin') }}</a>
        <a class="side-link" href="/organizer#coupons" data-page="coupons">@include('panel.icon', ['name' => 'star']){{ __('panel.coupons') }}<span class="soon">{{ __('panel.coming_soon') }}</span></a>
        <a class="side-link" href="/organizer#promotions" data-page="promotions">@include('panel.icon', ['name' => 'megaphone']){{ __('panel.promotions') }}<span class="soon">{{ __('panel.coming_soon') }}</span></a>

        <div class="side-group">{{ __('panel.g_finance_settings') }}</div>
        <a class="side-link" href="/organizer#revenue" data-page="revenue">@include('panel.icon', ['name' => 'wallet']){{ __('panel.revenue_payouts') }}</a>
        <a class="side-link" href="/organizer#team" data-page="team">@include('panel.icon', ['name' => 'user-plus']){{ __('panel.team') }}<span id="navInbox" class="count" hidden></span></a>
        <a class="side-link" href="/organizer#settings" data-page="settings">@include('panel.icon', ['name' => 'gear']){{ __('panel.settings') }}</a>
    </nav>
    {{-- Brief G item 39 (§O): "Collapse sidebar" — icon-only rail; see panel/sidebar-collapse. --}}
    @include('panel.sidebar-collapse')
    <div class="side-foot">
        <span id="sideAvatar" class="avatar" aria-hidden="true"></span>
        <div><b id="sideName"></b><span class="muted small">{{ __('panel.organizer_account') }}</span></div>
        <div class="actions">
            <a class="btn small" href="/">@include('panel.icon', ['name' => 'home']){{ __('panel.home') }}</a>
            <a class="btn small" href="/organizer/history"@if(($active ?? null) === 'history') aria-current="page"@endif>History</a>
            <button id="consoleSignOut" class="btn small" type="button">@include('panel.icon', ['name' => 'logout']){{ __('panel.sign_out') }}</button>
        </div>
    </div>
</aside>
