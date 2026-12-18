{{-- Brief F point 7: the organizer console top bar, shared by the dashboard and the History
     page. Search + bell + avatar + role, as on the dashboard, plus the Create event button.
     On the History page the search goes to the dashboard's Orders page (the dashboard search is
     orders-scoped); the bell opens the same honest "no notifications" note. --}}
<header class="topbar">
    <form id="topSearch" role="search" autocomplete="off">
        @include('panel.icon', ['name' => 'search'])
        <input id="topSearchInput" class="input" type="search" maxlength="20" placeholder="{{ __('panel.search_organizer') }}" aria-label="{{ __('panel.search_organizer') }}">
    </form>
    <span class="spacer"></span>
    {{-- Brief K: visible EN/বাংলা switch on every panel page (English default); session.js stores the choice. --}}
    <button class="btn small" type="button" data-lang-toggle aria-label="Switch language / ভাষা বদলান">{{ app()->getLocale() === 'bn' ? 'English' : 'বাংলা' }}</button>
    <span class="bell-wrap">
        <button id="bellBtn" class="icon-btn" type="button" aria-expanded="false" aria-controls="bellPanel" aria-label="{{ __('panel.notifications') }}">@include('panel.icon', ['name' => 'bell'])</button>
        <div id="bellPanel" class="popover" role="dialog" aria-label="{{ __('panel.notifications') }}" hidden><b>{{ __('panel.no_notifications') }}</b><p class="muted small">{{ __('panel.notifications_soon') }}</p></div>
    </span>
    <div class="who-block"><div><b id="topName"></b><span class="muted small">{{ __('panel.organizer_account') }}</span></div><span id="topAvatar" class="avatar" aria-hidden="true"></span></div>
    <a class="btn primary" href="/organizer#create" data-goto="create">@include('panel.icon', ['name' => 'plus']){{ __('panel.create_event') }}</a>
</header>
