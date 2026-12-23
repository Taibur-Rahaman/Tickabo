{{-- Brief F (points 14, 18): the admin console sidebar, shared by the dashboard and every
     standalone admin page (refund requests, payout requests, home page editor). One list, one order,
     one set of group headings: 22 items in 6 groups (sample v2 order + Group E Balance and Custom Ticket). Standalone pages pass their
     own key as $active and get the lavender highlight on their link; the dashboard passes nothing
     (its script marks the current hash page itself). Hash links use the full /admin#... path, the
     same pattern the organizer console already uses, so they work from any admin page. --}}
<aside class="sidebar" aria-label="{{ __('panel.admin_console') }}">
    <div class="side-brand">
        <a class="logo" href="/admin" aria-label="Tickabo — {{ __('panel.dashboard') }}">T</a>
        <div><b>Tickabo</b><span class="sub">{{ __('panel.admin_console') }}</span></div>
    </div>
    <nav class="side-nav" aria-label="{{ __('panel.admin_console') }}">
        <div class="side-group">{{ __('panel.g_overview') }}</div>
        <a class="side-link" href="/admin#dashboard" data-page="dashboard"@if(($active ?? null) === 'dashboard') aria-current="page"@endif>@include('panel.icon', ['name' => 'grid']){{ __('panel.dashboard') }}</a>
        <a class="side-link" href="/admin#analytics" data-page="analytics"@if(($active ?? null) === 'analytics') aria-current="page"@endif>@include('panel.icon', ['name' => 'chart']){{ __('panel.analytics') }}</a>

        <div class="side-group">{{ __('panel.g_organizers') }}</div>
        <a class="side-link" href="/admin/organizer-applications"@if(($active ?? null) === 'organizer-applications') aria-current="page"@endif>@include('panel.icon', ['name' => 'user-plus']){{ __('panel.organizer_applications') }}<span id="navApplicants" class="count" hidden></span></a>
        <a class="side-link" href="/admin#organizers" data-page="organizers"@if(($active ?? null) === 'organizers') aria-current="page"@endif>@include('panel.icon', ['name' => 'users']){{ __('panel.all_organizers') }}</a>

        <div class="side-group">{{ __('panel.g_events') }}</div>
        <a class="side-link" href="/admin#approvals" data-page="approvals"@if(($active ?? null) === 'approvals') aria-current="page"@endif>@include('panel.icon', ['name' => 'check']){{ __('panel.event_approvals') }}<span id="navApprovals" class="count" hidden></span></a>
        <a class="side-link" href="/admin#events" data-page="events"@if(($active ?? null) === 'events') aria-current="page"@endif>@include('panel.icon', ['name' => 'calendar']){{ __('panel.all_events') }}</a>
        <a class="side-link" href="/admin#studio" data-page="studio"@if(($active ?? null) === 'studio') aria-current="page"@endif>@include('panel.icon', ['name' => 'palette']){{ __('panel.ticket_studio') }}</a>

        <div class="side-group">{{ __('panel.g_sales') }}</div>
        <a class="side-link" href="/admin#orders" data-page="orders"@if(($active ?? null) === 'orders') aria-current="page"@endif>@include('panel.icon', ['name' => 'cart']){{ __('panel.orders') }}</a>
        {{-- Brief F points 24–25 (Group E): admin balance dashboard + admin-only complimentary tickets. --}}
        <a class="side-link" href="/admin#balance" data-page="balance"@if(($active ?? null) === 'balance') aria-current="page"@endif>@include('panel.icon', ['name' => 'wallet'])Balance</a>
        <a class="side-link" href="/admin#custom-ticket" data-page="custom-ticket"@if(($active ?? null) === 'custom-ticket') aria-current="page"@endif>@include('panel.icon', ['name' => 'ticket'])Custom Ticket</a>
        <a class="side-link" href="/admin/refund-requests"@if(($active ?? null) === 'refund-requests') aria-current="page"@endif>@include('panel.icon', ['name' => 'refund']){{ __('panel.refund_requests') }}</a>
        <a class="side-link" href="/admin/payout-requests"@if(($active ?? null) === 'payout-requests') aria-current="page"@endif>@include('panel.icon', ['name' => 'wallet']){{ __('panel.payout_requests') }}</a>
        <a class="side-link" href="/admin#fee" data-page="fee"@if(($active ?? null) === 'fee') aria-current="page"@endif>@include('panel.icon', ['name' => 'percent']){{ __('panel.platform_fee') }}</a>

        <div class="side-group">{{ __('panel.g_system') }}</div>
        <a class="side-link" href="/admin/payment-gateways"@if(($active ?? null) === 'payment-gateways') aria-current="page"@endif>@include('panel.icon', ['name' => 'card']){{ __('panel.payment_gateways') }}</a>
        <a class="side-link" href="/admin#qr-rules" data-page="qr-rules"@if(($active ?? null) === 'qr-rules') aria-current="page"@endif>@include('panel.icon', ['name' => 'qr']){{ __('panel.qr_rules') }}<span class="soon">{{ __('panel.coming_soon') }}</span></a>
        <a class="side-link" href="/admin/homepage"@if(($active ?? null) === 'homepage') aria-current="page"@endif>@include('panel.icon', ['name' => 'layout']){{ __('panel.homepage_layout') }}</a>
        <a class="side-link" href="/admin#service-charge" data-page="service-charge"@if(($active ?? null) === 'service-charge') aria-current="page"@endif>@include('panel.icon', ['name' => 'bag']){{ __('panel.service_charge') }}</a>
        <a class="side-link" href="/admin#settings" data-page="settings"@if(($active ?? null) === 'settings') aria-current="page"@endif>@include('panel.icon', ['name' => 'gear']){{ __('panel.settings') }}</a>
        {{-- Brief E §3: the site colours (every page follows them). --}}
        <a class="side-link" href="/admin#colors" data-page="colors"@if(($active ?? null) === 'colors') aria-current="page"@endif>@include('panel.icon', ['name' => 'palette'])Theme colours</a>

        {{-- Keep-list (Brief B §3A): working admin tools the sample's sidebar has no slot for. They stay,
             grouped here, so nothing the old panel did silently disappears. --}}
        <div class="side-group">{{ __('panel.g_access') }}</div>
        <a class="side-link" href="/admin#users" data-page="users"@if(($active ?? null) === 'users') aria-current="page"@endif>@include('panel.icon', ['name' => 'phone']){{ __('panel.users_devices') }}</a>
        <a class="side-link" href="/admin#staff" data-page="staff"@if(($active ?? null) === 'staff') aria-current="page"@endif>@include('panel.icon', ['name' => 'shield']){{ __('panel.staff_scanners') }}<span id="navConnect" class="count" hidden></span></a>
        <a class="side-link" href="/admin#activity" data-page="activity"@if(($active ?? null) === 'activity') aria-current="page"@endif>@include('panel.icon', ['name' => 'activity']){{ __('panel.activity_log') }}</a>
    </nav>
    {{-- Brief G item 39 (§O): "Collapse sidebar" — icon-only rail; see panel/sidebar-collapse. --}}
    @include('panel.sidebar-collapse')
    <div class="side-foot">
        <span id="sideAvatar" class="avatar" aria-hidden="true"></span>
        <div><b id="sideName"></b><span id="sideRole" class="muted small"></span></div>
        <div class="actions">
            <a class="btn small" href="/">@include('panel.icon', ['name' => 'home']){{ __('panel.home') }}</a>
            <button id="consoleSignOut" class="btn small" type="button">@include('panel.icon', ['name' => 'logout']){{ __('panel.sign_out') }}</button>
        </div>
    </div>
</aside>
