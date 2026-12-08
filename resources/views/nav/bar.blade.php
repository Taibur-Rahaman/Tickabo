{{-- Phase 3.6 (OD-037): shared markup for the role nav partials. Never include this directly from a page:
     include nav.organizer, nav.admin or nav.customer, which each pass their own area's links only.
     No inline style or script (the shells' CSP allows neither); styling is /panel-assets/nav.css, and on wide
     screens /css/tickabo-ui.css turns it into the left sidebar every panel shares (Brief E §2). --}}
<nav class="panel-nav" data-panel-nav="{{ $nav['area'] }}" aria-label="{{ $nav['label'] }} navigation">
    <span class="panel-nav__brand">@include('partials.brand', ['page' => ''])</span>
    <span class="panel-nav__badge">{{ $nav['label'] }}</span>
    <ul class="panel-nav__links">
        @foreach ($nav['links'] as $link)
            <li><a class="panel-nav__link" href="{{ $link['path'] }}"@if ($link['current']) aria-current="page"@endif>{{ $link['label'] }}</a></li>
        @endforeach
    </ul>
    <button class="panel-nav__signout" type="button" data-nav-signout>Sign out</button>
</nav>
