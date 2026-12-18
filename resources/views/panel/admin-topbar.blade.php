{{-- Brief F (points 14, 18): the admin console top bar, shared by the dashboard and every
     standalone admin page. Search + bell + avatar + role, as on the dashboard. On a standalone
     page the search goes to the dashboard's Orders page (the dashboard search is orders-scoped);
     the bell opens the same honest "no notifications" note. --}}
<header class="topbar">
    <form id="topSearch" role="search" autocomplete="off">
        @include('panel.icon', ['name' => 'search'])
        <input id="topSearchInput" class="input" type="search" maxlength="20" placeholder="{{ __('panel.search_admin') }}" aria-label="{{ __('panel.search_admin') }}">
    </form>
    <span class="spacer"></span>
    {{-- No notifications system exists: the bell opens an honest note, never a fake count. --}}
    {{-- Brief K: visible EN/বাংলা switch on every panel page (English default); session.js stores the choice. --}}
    <button class="btn small" type="button" data-lang-toggle aria-label="Switch language / ভাষা বদলান">{{ app()->getLocale() === 'bn' ? 'English' : 'বাংলা' }}</button>
    <span class="bell-wrap">
        <button id="bellBtn" class="icon-btn" type="button" aria-expanded="false" aria-controls="bellPanel" aria-label="{{ __('panel.notifications') }}">@include('panel.icon', ['name' => 'bell'])</button>
        <div id="bellPanel" class="popover" role="dialog" aria-label="{{ __('panel.notifications') }}" hidden><b>{{ __('panel.no_notifications') }}</b><p class="muted small">{{ __('panel.notifications_soon') }}</p></div>
    </span>
    <div class="who-block"><div><b id="topName"></b><span id="topRole" class="muted small"></span></div><span id="topAvatar" class="avatar" aria-hidden="true"></span></div>
</header>
