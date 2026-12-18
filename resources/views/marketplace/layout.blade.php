<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="@yield('theme_color', '#FFFFFF')">
    <title>@yield('title', __('public.meta_title'))</title>
    <meta name="description" content="@yield('description', __('public.meta_description'))">
    @if (! empty($demo))
        <meta name="robots" content="noindex, nofollow">
    @endif
    <link rel="icon" type="image/svg+xml" href="/marketplace-assets/icon.svg">
    {{-- Self-hosted fonts (OFL, see fonts/OFL.txt). No third-party requests anywhere on the page. --}}
    <link rel="preload" href="/marketplace-assets/fonts/hind-siliguri-bengali-700-normal.woff2" as="font" type="font/woff2" crossorigin>
    <link rel="stylesheet" href="/marketplace-assets/site.css?v={{ $assetVersion }}">
    @if (empty($noScript))<script src="/marketplace-assets/site.js?v={{ $assetVersion }}" defer></script>@endif
{{-- ^ pages with nothing to script (the /events list) set $noScript. This comment line also keeps the line break PHP drops after @endif. --}}
    {{-- Task 25: a page may add its own stylesheet/script (same folder, same no-third-party rule). Empty on the home page. --}}
    @yield('head')
    {{-- Task 28: pages that @push('head') (guest checkout / lookup) need the stack rendered too. --}}
    @stack('head')
    {{-- Brief E §2–§3: the site colours and the home page logo (this layout keeps its own page styles). --}}
    @include('partials.theme', ['ui' => false])
</head>
<body class="@yield('body_class', 'page-home')">
{{-- Task 28: pages other than the home page pass $home (the home page URL) and $skipHref/$skipText; the Task 25 section override still wins when a page defines it. --}}
<a class="skip" href="@yield('skip-href', $skipHref ?? '#events')">@yield('skip-label', $skipText ?? __('public.skip_events'))</a>

@if (! empty($demo))
    <div class="sample-banner" role="note">
        <p>{{ __('public.demo_banner') }}</p>
    </div>
@endif

<header class="nav">
    <div class="nav-in">
        @include('partials.brand', ['page' => ''])
        <nav class="nav-links" aria-label="{{ __('public.nav_label') }}">
            @hasSection('nav')
                @yield('nav')
            @else
                {{-- Task 28: on non-home pages $home is the home page URL, so these anchors lead back to it. --}}
                <a href="/#events">{{ __('public.nav_events') }}</a>
                <a href="/#calendar">{{ __('public.nav_calendar') }}</a>
                <a class="bar-host" href="/organizers">{{ __('public.nav_organizer') }}</a>
                <a href="/#faq">{{ __('public.nav_faq') }}</a>
            @endif
        </nav>
        {{-- Task 25: a page may replace the home search form (empty on the organizers page — it must have exactly one form). $__env->hasSection is the existence check; @hasSection/@sectionMissing only see non-empty content. --}}
        @if ($__env->hasSection('nav-search'))
            @yield('nav-search')
        @else
        <form class="nav-search" action="/" method="get" role="search">
            @if (! empty($demo))<input type="hidden" name="preview" value="demo">@endif
            <label class="visually-hidden" for="nav-q">{{ __('public.search_label') }}</label>
            <input id="nav-q" name="q" type="search" value="{{ $q }}" placeholder="{{ __('public.search_placeholder') }}" autocomplete="off" data-search>
            <kbd aria-hidden="true">/</kbd>
        </form>
        @endif
        @if ($__env->hasSection('header-cta'))
            @yield('header-cta')
        @else
        <a class="btn btn--black btn--sm" href="/#events">{{ __('public.view_tickets') }}</a>
        @endif
        {{-- Brief K lane 5: visible language switch on every public page (English default). The
             plain link sets the tickabo_locale cookie via /locale/{locale} and returns here, so
             the choice persists on the next pages too. --}}
        @php($otherLocale = app()->getLocale() === 'bn' ? 'en' : 'bn')
        <a class="btn btn--line btn--sm" href="{{ '/locale/'.$otherLocale.'?next='.request()->getPathInfo() }}" data-locale-switch="{{ $otherLocale }}" lang="{{ $otherLocale }}">{{ __('public.lang_switch') }}</a>
        {{-- Brief K unified login: one Log in for every role; no staff-login link on customer pages. --}}
        <a class="btn btn--line btn--sm tk-header-login" href="/login">Log in</a>
    </div>
</header>

@yield('content')

<footer class="foot">
    <div class="foot-in">
        <p class="foot-brand">Tickabo</p>
        @if ($__env->hasSection('footer-links'))
            @yield('footer-links')
        @else
        <nav class="foot-links" aria-label="{{ __('public.footer_label') }}">
            <a href="/#events">{{ __('public.nav_events') }}</a>
            <a href="/#calendar">{{ __('public.nav_calendar') }}</a>
            <a href="/organizers">{{ __('public.nav_organizer') }}</a>
            <a href="/#faq">{{ __('public.nav_faq') }}</a>
            <a href="/tickets/lookup">{{ __('public.co_lookup_link') }}</a>
        </nav>
        @endif
        <p class="foot-small">© {{ \App\Modules\Marketplace\Support\Display::digits(now()->year) }} {{ __('public.footer_line') }}</p>
    </div>
</footer>
</body>
</html>
