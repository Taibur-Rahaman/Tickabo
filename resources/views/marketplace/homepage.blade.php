{{-- OD-046: the public home page (GET /), rebuilt from the approved design "tickabo-homepage-redesign-2".
     Server-rendered from real data only: published upcoming events, their fresh prices and availability, their own
     artwork. No sample or demo event is ever shown here (the ?preview=demo page is a different view).
     Every text is $t['…'] (config/homepage.php, editable at /admin/homepage); nothing is typed into this file.
     No server session, no cookie, no third-party request. Phase 5 / Brief C: the browser's own panel sign-in (PATCH-13,
     session.js) is read here to show a signed-in customer's profile menu; the server never sees it on this request. --}}
@php
    use App\Modules\Marketplace\Support\Display;

    $x = fn (string $key): string => (string) ($t[$key] ?? '');          // one admin-editable text
    $has = fn (string $key): bool => ($t[$key] ?? '') !== '';             // an optional text that is not empty
    $lines = fn (string $key) => new \Illuminate\Support\HtmlString(nl2br(e($t[$key] ?? ''), false)); // a multi-line text, escaped
    $q = $filters['q'] ?? '';
    $city = $filters['city'] ?? '';
    $catLabel = fn (?string $key): ?string => $key !== null && ($t['category.'.$key] ?? '') !== '' ? $t['category.'.$key] : null;
    $pills = $quick_categories;
    if ($active_category && ! in_array($active_category, $pills, true)) {
        $pills[] = $active_category; // keep the pills in step with a category chosen in the row above
    }
    // With the Upcoming section switched off there is no #events on the page: the menu goes to the list page instead.
    $eventsHref = $show_grid ? '/#events' : '/events';
    $allHref = $show_grid ? $filter_url(null) : '/events';
    $status = fn (array $c): array => match ($c['state']) {
        'on_sale' => [$x('card.status_on_sale'), 'ok'],
        'sold_out' => [$x('card.status_sold_out'), 'out'],
        'opens_later' => [$x('card.status_soon'), 'soon'],
        'closed' => [$x('card.status_closed'), 'out'],
        default => [$x('card.status_no_tickets'), 'soon'],
    };
    $cta = fn (array $c): string => ! $c['buyable'] ? $x('card.details') : ($c['is_free'] ? $x('card.register') : $x('card.buy'));
    $sizeText = fn (string $slot): string => ($artwork_sizes[$slot]['width'] ?? '').' × '.($artwork_sizes[$slot]['height'] ?? '').' px';
    $slotNames = ['header' => $x('upload.slot_header'), 'footer' => $x('upload.slot_footer'), 'promo' => $x('upload.slot_promo')];
    $faq = [];
    foreach (range(1, 8) as $n) {
        if ($has('faq.q'.$n) && $has('faq.a'.$n)) {
            $faq[] = $n;
        }
    }
    $benefits = array_values(array_filter(array_map(fn ($n) => $x('organizer.benefit_'.$n), range(1, 6)), fn ($b) => $b !== ''));
    // Messages the page script shows (newsletter and upload panel). Passed as data, never as script.
    $scriptTexts = array_filter($t, fn ($k) => str_starts_with($k, 'upload.msg_') || str_starts_with($k, 'footer.news_'), ARRAY_FILTER_USE_KEY);

    $icon = [
        'pin' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 21s-7-5.5-7-11a7 7 0 0 1 14 0c0 5.5-7 11-7 11Z"/><circle cx="12" cy="10" r="2.6"/></svg>',
        'cal' => '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/></svg>',
        'search' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.8-3.8"/></svg>',
        'ticket' => '<svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9V7a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v2a2.5 2.5 0 0 0 0 5v2a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-2a2.5 2.5 0 0 0 0-5Z"/><path d="M13 5v2M13 11v2M13 17v2"/></svg>',
        'chev' => '<svg class="chev" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9.5 6 6 6-6"/></svg>',
        'ok' => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m4.5 12.5 5 5 10-11"/></svg>',
        'left' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m14.5 5.5-6.5 6.5 6.5 6.5"/></svg>',
        'right' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9.5 5.5 6.5 6.5-6.5 6.5"/></svg>',
    ];
    $catIcon = [
        'all' => '<rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/>',
        'concert' => '<path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/>',
        'show' => '<rect x="9" y="2.5" width="6" height="11" rx="3"/><path d="M5.5 11a6.5 6.5 0 0 0 13 0M12 17.5V21M8.5 21h7"/>',
        'meetup' => '<path d="M17 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9.5" cy="7.5" r="3.5"/><path d="M22 21v-2a4 4 0 0 0-3-3.85M15.5 4.15a3.5 3.5 0 0 1 0 6.7"/>',
        'workshop' => '<path d="M22 9 12 4 2 9l10 5 10-5Z"/><path d="M6 11.5V16c0 1.7 2.7 3 6 3s6-1.3 6-3v-4.5"/>',
        'conference' => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
        'run' => '<circle cx="14" cy="4.5" r="1.8"/><path d="m12 8-2.5 5L6 15M12 8l2.5 2.5L17 12M9.5 13l2 3 1 5M12 8l-3.5 1L6 11"/>',
        'theatre' => '<path d="M4 4h16v6a8 8 0 0 1-16 0V4Z"/><path d="M9 11.5h.01M15 11.5h.01M9.5 15a3.5 3.5 0 0 0 5 0"/>',
        'other' => '<circle cx="5" cy="12" r="1.6"/><circle cx="12" cy="12" r="1.6"/><circle cx="19" cy="12" r="1.6"/>',
    ];
    // Footer social links are shown as plain monogram buttons, not as the platforms' own logos.
    $socialMark = ['facebook' => 'Fb', 'youtube' => 'Yt', 'instagram' => 'Ig', 'linkedin' => 'In'];
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="color-scheme" content="light dark">
    <meta name="theme-color" content="#6941C6">
    <title>{{ $x('meta.title') }}</title>
    <meta name="description" content="{{ $x('meta.description') }}">
    <link rel="icon" type="image/svg+xml" href="/marketplace-assets/icon.svg">
    {{-- Self-hosted fonts (OFL, see fonts/OFL.txt). No third-party requests anywhere on the page. --}}
    <link rel="preload" href="/marketplace-assets/fonts/hind-siliguri-bengali-600-normal.woff2" as="font" type="font/woff2" crossorigin>
    {{-- Design Track Phase 1, Step 1: platform design tokens (:root variables only — no visual change yet). --}}
    <link rel="stylesheet" href="/css/design-tokens.css?v={{ $assetVersion }}">
    <link rel="stylesheet" href="/marketplace-assets/home.css?v={{ $assetVersion }}">
    {{-- Phase 5 / Brief C (owner correction 2026-11-29): a signed-in customer still sees this page, with a profile menu
         in the header. The page stays one public, cookie-free page for everyone: session.js (PATCH-13) reads this
         browser's own stored sign-in and mounts the menu from GET /account/menu, which answers it only to a valid
         bearer token. No token and no account data is ever in this HTML; the mount URL carries the page language. --}}
    <meta name="tickabo-api" content="/api">
    <meta name="tickabo-mount" content="{{ route('account.menu', ['lang' => app()->getLocale()], false) }}">
    <script src="/panel-assets/session.js" defer></script>
    <script src="/marketplace-assets/home.js?v={{ $assetVersion }}" defer></script>
</head>
<body class="page-home" data-texts="{{ json_encode($scriptTexts, JSON_UNESCAPED_UNICODE) }}">
<a class="skip" href="{{ $show_grid ? '#events' : '#calendar' }}">{{ $x('nav.skip') }}</a>

{{-- ---------- Header ---------- --}}
<header class="site">
    <div class="wrap header-in">
        <a class="logo" href="/" aria-label="{{ $x('brand.home_label') }}">
            <span class="tick">{!! $icon['ticket'] !!}</span>
            <span>{{ $x('brand.name') }}@if ($has('brand.tagline'))<small>{{ $x('brand.tagline') }}</small>@endif</span>
        </a>
        <nav class="main" aria-label="{{ $x('nav.main_label') }}">
            <a href="{{ $eventsHref }}">{{ $x('nav.events') }}</a>
            <a href="/#calendar">{{ $x('nav.calendar') }}</a>
            <a href="/organizers">{{ $x('nav.organizers') }}</a>
            <a href="/#faq">{{ $x('nav.faq') }}</a>
        </nav>
        <div class="header-actions">
            <button class="icon-btn" type="button" data-focus-search aria-label="{{ $x('nav.search_label') }}">{!! $icon['search'] !!}</button>
            {{-- Phase 4 language: the switch. A plain link to /locale/{locale} sets the preference
                 cookie server-side; home.js also persists it on the account when signed in here. --}}
            @if (app()->getLocale() === 'bn')
                <a class="btn btn-ghost hide-sm" href="{{ route('locale.switch', ['locale' => 'en', 'next' => request()->getRequestUri()]) }}" data-locale-switch="en" lang="en">{{ $x('lang.to_english') }}</a>
            @else
                <a class="btn btn-ghost hide-sm" href="{{ route('locale.switch', ['locale' => 'bn', 'next' => request()->getRequestUri()]) }}" data-locale-switch="bn" lang="bn">{{ $x('lang.to_bengali') }}</a>
            @endif
            {{-- Phase 5 / Brief C: signed out, "log in" and "create account"; signed in, the customer's profile menu in
                 their place (home.js swaps them once session.js has mounted #accountMenu; it starts empty here). --}}
            <span class="auth-out" data-auth-out>
                <a class="btn btn-ghost hide-sm" href="/account">{{ $x('nav.login') }}</a>
                <a class="btn btn-purple" href="/organizers">{{ $x('nav.signup') }}</a>
            </span>
            <div id="accountMenu" data-panel-part class="account-slot" hidden></div>
            {{-- A real menu: a native disclosure, so it opens with or without JavaScript. --}}
            <details class="menu" data-menu>
                <summary class="icon-btn hamburger" aria-label="{{ $x('nav.menu_label') }}">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
                </summary>
                <nav class="menu-panel" id="mobileMenu" aria-label="{{ $x('nav.mobile_label') }}">
                    <a href="{{ $eventsHref }}">{{ $x('nav.events') }}</a>
                    <a href="/#calendar">{{ $x('nav.calendar') }}</a>
                    <a href="/organizers">{{ $x('nav.organizers') }}</a>
                    <a href="/#faq">{{ $x('nav.faq') }}</a>
                    <div class="menu-actions">
                        @if (app()->getLocale() === 'bn')
                            <a class="btn btn-ghost" href="{{ route('locale.switch', ['locale' => 'en', 'next' => request()->getRequestUri()]) }}" data-locale-switch="en" lang="en">{{ $x('lang.to_english') }}</a>
                        @else
                            <a class="btn btn-ghost" href="{{ route('locale.switch', ['locale' => 'bn', 'next' => request()->getRequestUri()]) }}" data-locale-switch="bn" lang="bn">{{ $x('lang.to_bengali') }}</a>
                        @endif
                        <span class="auth-out" data-auth-out>
                            <a class="btn btn-ghost" href="/account">{{ $x('nav.login') }}</a>
                            <a class="btn btn-purple" href="/organizers">{{ $x('nav.signup') }}</a>
                        </span>
                    </div>
                </nav>
            </details>
        </div>
    </div>
</header>

{{-- ---------- Hero + search. Layers, back to front: lavender band, the admin's background image (if any),
     the hero picture (the first featured event's 1400x560 artwork, or the site's), then the text. ---------- --}}
<div @class(['hero', 'hero--bg' => $hero_background, 'hero--plain' => ! $sections['hero_art']]) id="top">
    @if ($hero_background)
        <img class="hero-bg" src="{{ $hero_background }}" alt="" data-art-slot="hero_background">
    @endif
    @if ($sections['hero_art'])
        <div class="hero-photo" aria-hidden="true">
            <img class="main" src="{{ $artwork['header'] }}" alt="" width="1400" height="560" data-art-slot="header">
        </div>
    @endif
    <div class="wrap hero-in">
        <div class="hero-copy">
            @if ($has('hero.eyebrow'))<p class="eyebrow">{{ $x('hero.eyebrow') }}</p>@endif
            <h1>{{ $x('hero.title_1') }}@if ($has('hero.title_2'))<br><span class="accent">{{ $x('hero.title_2') }}</span>@endif</h1>
            @if ($has('hero.lead'))<p class="lead">{{ $lines('hero.lead') }}</p>@endif
            <form class="searchbar" id="search" role="search" method="get" action="/#events">
                <label class="field">
                    {!! $icon['search'] !!}
                    <input type="search" name="q" id="searchInput" value="{{ $q }}" maxlength="100"
                           placeholder="{{ $x('hero.search_placeholder') }}" aria-label="{{ $x('hero.search_label') }}">
                </label>
                <select name="city" aria-label="{{ $x('hero.city_label') }}">
                    <option value="">{{ $x('hero.city_all') }}</option>
                    @foreach ($cities as $c)
                        <option value="{{ $c }}" @selected($c === $city)>{{ $x('city.'.$c) }}</option>
                    @endforeach
                </select>
                @if ($active_category)
                    <input type="hidden" name="category" value="{{ $active_category }}">
                @endif
                <button class="btn btn-purple" type="submit">{{ $x('hero.search_button') }}</button>
            </form>
            <div class="quicktags">
                @if ($has('hero.quick_label'))<span class="lbl">{{ $x('hero.quick_label') }}</span>@endif
                @foreach ($quick_categories as $tag)
                    <a href="{{ $filter_url($tag) }}" @if ($active_category === $tag) aria-current="true" @endif>{{ $catLabel($tag) }}</a>
                @endforeach
            </div>
        </div>
        @if ($sections['hero_art'] && ($has('hero.float_title') || $has('hero.float_text')))
            <div class="hero-side">
                <div class="float-card">
                    <span class="fc-ic">{!! $icon['ticket'] !!}</span>
                    <span>@if ($has('hero.float_title'))<b>{{ $x('hero.float_title') }}</b>@endif @if ($has('hero.float_text'))<span>{{ $x('hero.float_text') }}</span>@endif</span>
                </div>
            </div>
        @endif
    </div>
</div>

{{-- ---------- Categories (server-side filter; scrolls sideways on phones with a visible cue) ---------- --}}
<div class="wrap cats">
    <div class="cats-scroller" data-cats>
        <nav class="cats-row is-scrollable" aria-label="{{ $x('category.nav_label') }}">
            <a class="cat{{ $active_category === null ? ' active' : '' }}" href="{{ $allHref }}" @if ($active_category === null) aria-current="true" @endif>
                <span class="ic"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $catIcon['all'] !!}</svg></span>{{ $x('category.all') }}
            </a>
            @foreach ($categories as $key)
                <a class="cat{{ $active_category === $key ? ' active' : '' }}" href="{{ $filter_url($key) }}" data-category="{{ $key }}" @if ($active_category === $key) aria-current="true" @endif>
                    <span class="ic"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">{!! $catIcon[$key] ?? $catIcon['other'] !!}</svg></span>{{ $catLabel($key) }}
                </a>
            @endforeach
        </nav>
        <span class="cats-fade" aria-hidden="true"></span>
    </div>
    <p class="swipe-hint" aria-hidden="true">{{ $x('category.swipe_hint') }}</p>
</div>

{{-- ---------- Featured slider: the admin's picks in the admin's order; with none, the next upcoming events ---------- --}}
@if (count($slider) > 0)
<section class="block wrap" id="featured" aria-labelledby="featTitle">
    <div class="sec-head">
        <h2 class="sec-title" id="featTitle">{{ $x('featured.title') }}</h2>
        @if ($has('featured.link'))<a class="sec-link" href="/events">{{ $x('featured.link') }}</a>@endif
    </div>
    <div class="featured" data-slider aria-roledescription="carousel">
        @foreach ($slider as $si => $s)
            <div class="slide" data-slide id="slide-{{ $si }}" role="group" aria-roledescription="slide"
                 aria-label="{{ Display::digits($si + 1) }} / {{ Display::digits(count($slider)) }}" @if ($si > 0) hidden @endif>
                <div class="f-img"><img src="{{ $s['artwork']['header'] ?: $site_artwork['header'] }}" alt="" loading="{{ $si === 0 ? 'eager' : 'lazy' }}"></div>
                <div class="f-body">
                    @if ($has('featured.badge'))<span class="f-badge">{{ $x('featured.badge') }}</span>@endif
                    <h3>{{ $s['title'] }}</h3>
                    <p class="f-sub">{{ $catLabel($s['category']) ?? $s['weekday'] }}</p>
                    <div class="f-meta">
                        <span>{!! $icon['cal'] !!}<span>{{ $s['date_long'] }}, {{ $s['time_text'] }}</span></span>
                        @if ($s['venue'])<span>{!! $icon['pin'] !!}<span>{{ $s['venue'] }}</span></span>@endif
                    </div>
                    <div><a class="btn btn-white" href="{{ $s['url'] }}">{{ $cta($s) }}</a></div>
                </div>
            </div>
        @endforeach
        @if (count($slider) > 1)
            <button class="f-nav prev" type="button" data-slide-prev aria-label="{{ $x('featured.prev_label') }}">{!! $icon['left'] !!}</button>
            <button class="f-nav next" type="button" data-slide-next aria-label="{{ $x('featured.next_label') }}">{!! $icon['right'] !!}</button>
        @endif
    </div>
    @if (count($slider) > 1)
        <div class="f-dots">
            @foreach ($slider as $si => $s)
                <button type="button" data-slide-dot="{{ $si }}" aria-controls="slide-{{ $si }}" aria-label="{{ $x('featured.dot_label') }} {{ Display::digits($si + 1) }}" @class(['on' => $si === 0]) aria-current="{{ $si === 0 ? 'true' : 'false' }}"></button>
            @endforeach
        </div>
    @endif
</section>
@endif

{{-- ---------- Event cards (the Upcoming section; also where a search or filter shows its results) ---------- --}}
@if ($show_grid)
<section class="block wrap" id="events" aria-labelledby="evTitle" tabindex="-1">
    <div class="sec-head">
        <h2 class="sec-title" id="evTitle">{{ $x('events.title') }}</h2>
        @if ($has('events.link'))<a class="sec-link" href="/#calendar">{{ $x('events.link') }}</a>@endif
    </div>
    <nav class="filters" aria-label="{{ $x('events.filter_label') }}">
        <a href="{{ $filter_url(null) }}" @class(['on' => $active_category === null]) @if ($active_category === null) aria-current="true" @endif>{{ $x('events.filter_all') }}</a>
        @foreach ($pills as $p)
            <a href="{{ $filter_url($p) }}" data-category="{{ $p }}" @class(['on' => $active_category === $p]) @if ($active_category === $p) aria-current="true" @endif>{{ $catLabel($p) }}</a>
        @endforeach
    </nav>
    @if ($filtered)
        <p class="filter-summary">
            @if ($q !== ''){{ $x('events.summary_search') }} “{{ $q }}” · @endif
            @if ($city !== ''){{ $x('events.summary_city') }} {{ $x('city.'.$city) }} · @endif
            @if ($active_category){{ $x('events.summary_category') }} {{ $catLabel($active_category) }} · @endif
            {{ Display::count(count($grid)) }} {{ $x('events.summary_count') }}
            <a href="/#events">{{ $x('events.clear_filters') }}</a>
        </p>
    @endif

    @if (! $any_events)
        <div class="no-result" data-empty="none">{{ $x('events.empty_none') }}</div>
    @elseif (count($grid) === 0)
        <div class="no-result" data-empty="filtered">{{ $x('events.empty_filtered') }}</div>
    @endif

    <div class="grid">
        @foreach ($grid as $gi => $c)
            @php([$availText, $availClass] = $status($c))
            <article class="card{{ $c['state'] === 'sold_out' ? ' card--out' : '' }}" id="{{ $c['id'] }}" aria-labelledby="{{ $c['id'] }}-t" data-state="{{ $c['state'] }}" @if ($c['category']) data-category="{{ $c['category'] }}" @endif>
                <div class="thumb">
                    @if ($c['artwork']['promo'])
                        <img src="{{ $c['artwork']['promo'] }}" alt="" loading="lazy">
                    @else
                        <span class="poster poster--{{ $c['poster'] }}" aria-hidden="true"><span>{{ $c['title'] }}</span></span>
                    @endif
                    <span class="date-badge"><b>{{ $c['badge_day'] }}</b><span>{{ $c['badge_month'] }}</span></span>
                </div>
                <div class="c-body">
                    @if ($catLabel($c['category']))<span class="c-cat">{{ $catLabel($c['category']) }}</span>@endif
                    <h3 id="{{ $c['id'] }}-t">{{ $c['title'] }}</h3>
                    <p class="c-when"><time datetime="{{ $c['datetime'] }}">{{ $c['date_text'] }}, {{ $c['time_text'] }}</time></p>
                    @if ($c['venue'])<p class="c-venue">{!! $icon['pin'] !!}{{ $c['venue'] }}</p>@endif
                    <div class="c-foot">
                        @if ($c['is_free'])
                            <span class="c-price">{{ $x('card.free') }}@if ($has('card.free_note')) <small>{{ $x('card.free_note') }}</small>@endif</span>
                        @elseif ($c['price_amount'])
                            <span class="c-price">{{ $c['price_amount'] }}@if ($has('card.from')) <small>{{ $x('card.from') }}</small>@endif</span>
                        @endif
                        <span class="avail avail--{{ $availClass }}">{{ $availText }}</span>
                        @if ($c['opens_date'])<span class="c-opens">{{ $x('card.opens_prefix') }} {{ $c['opens_date'] }}</span>@endif
                        @if ($c['buyable'])
                            <a class="btn btn-purple btn--buy" href="{{ $c['url'] }}">{{ $cta($c) }}</a>
                        @else
                            <a class="btn btn-ghost" href="{{ $c['url'] }}">{{ $cta($c) }}</a>
                        @endif
                    </div>
                </div>
            </article>
            @if ($gi === 5 && ! $filtered)
                @include('marketplace.partials.promo-card')
            @endif
        @endforeach
        @if (! $filtered && count($grid) < 6)
            @include('marketplace.partials.promo-card')
        @endif
    </div>
    @if ($grid_has_more)
        <p class="more">{{ $x('events.more_note') }} <a href="{{ route('events.page') }}">{{ $x('events.full_list') }}</a></p>
    @endif
</section>
@endif

{{-- ---------- Calendar: every date is clickable; a date shows that day's real events or says there are none ---------- --}}
<section class="block wrap" id="calendar" aria-labelledby="calTitle">
    <div class="sec-head">
        <h2 class="sec-title" id="calTitle">{{ $x('calendar.title') }}</h2>
        @if ($has('calendar.link'))<a class="sec-link" href="/events">{{ $x('calendar.link') }}</a>@endif
    </div>
    <div class="cal-panel" data-calendar>
        <div class="cal-left">
            @foreach ($calendar['months'] as $mi => $month)
                <div class="cal-month" data-month="{{ $month['key'] }}" @if ($month['key'] !== $calendar['selected_month']) hidden @endif>
                    <div class="cal-head">
                        <button class="cal-step" type="button" data-step="-1" aria-label="{{ $x('calendar.prev_label') }}" @disabled($mi === 0)>{!! $icon['left'] !!}</button>
                        <h3>{{ $month['label'] }}</h3>
                        <button class="cal-step" type="button" data-step="1" aria-label="{{ $x('calendar.next_label') }}" @disabled($mi === count($calendar['months']) - 1)>{!! $icon['right'] !!}</button>
                    </div>
                    <div class="cal-grid">
                        @foreach ($calendar['week_head'] as $wd)
                            <span class="dow" aria-hidden="true">{{ $wd }}</span>
                        @endforeach
                        @foreach ($month['cells'] as $cell)
                            @if ($cell === null)
                                <span class="day dim" aria-hidden="true"></span>
                            @else
                                <button type="button" data-day="{{ $cell['key'] }}" data-day-label="{{ $cell['label'] }}"
                                        @class(['day', 'has' => $cell['count'] > 0, 'sel' => $cell['key'] === $calendar['selected'], 'today' => $cell['is_today'], 'past' => $cell['is_past']])
                                        aria-label="{{ $cell['label'] }}" aria-pressed="{{ $cell['key'] === $calendar['selected'] ? 'true' : 'false' }}">{{ $cell['day'] }}</button>
                            @endif
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
        <div class="cal-right" aria-live="polite">
            @foreach ($calendar['panels'] as $panel)
                <div class="cal-day" data-panel="{{ $panel['key'] }}" @if ($panel['key'] !== $calendar['selected']) hidden @endif>
                    <h3>{{ $panel['label'] }} <span class="cal-count">{{ Display::count(count($panel['events'])) }} {{ $x('calendar.count_word') }}</span></h3>
                    @foreach ($panel['events'] as $c)
                        <div class="cal-ev" data-state="{{ $c['state'] }}">
                            @if ($c['artwork']['promo'])
                                <img src="{{ $c['artwork']['promo'] }}" alt="" loading="lazy">
                            @else
                                <span class="mini-poster poster--{{ $c['poster'] }}" aria-hidden="true"></span>
                            @endif
                            <div class="e-info">
                                <b>{{ $c['title'] }}</b>
                                <span>{{ $c['time_text'] }}@if ($c['venue']) · {{ $c['venue'] }}@endif</span>
                                <span class="e-links">
                                    <a href="{{ $c['ics_url'] }}" download>{{ $x('calendar.ics') }}</a>
                                    <a href="{{ $c['gcal_url'] }}" target="_blank" rel="noopener">{{ $x('calendar.google') }}</a>
                                </span>
                            </div>
                            <span class="e-price">
                                @if ($c['is_free']){{ $x('card.free') }}@elseif ($c['price_amount']){{ $c['price_amount'] }} {{ $x('card.from') }}@endif
                            </span>
                            <a class="btn {{ $c['buyable'] ? 'btn-purple' : 'btn-ghost' }}" href="{{ $c['url'] }}">{{ $c['buyable'] ? $x('calendar.book') : $x('card.details') }}</a>
                        </div>
                    @endforeach
                </div>
            @endforeach
            <div class="cal-day" data-panel-empty @if (in_array($calendar['selected'], array_column($calendar['panels'], 'key'), true)) hidden @endif>
                @php($selDay = \Carbon\CarbonImmutable::parse($calendar['selected'], \App\Modules\Marketplace\Services\HomePage::DISPLAY_TZ))
                <h3 data-empty-title>{{ Display::dayMonth($selDay) }}, {{ Display::weekday($selDay) }}</h3>
                <div class="cal-empty">{{ $x('calendar.empty') }}</div>
            </div>
        </div>
    </div>
</section>

{{-- ---------- Artwork upload: one event at a time, organizer (own events) or admin (any event).
     Signed out, this shows a sign-in prompt and nothing else: there is no fake upload. ---------- --}}
<section class="block wrap" id="upload" aria-labelledby="upTitle">
    <div class="sec-head">
        <h2 class="sec-title" id="upTitle">{{ $x('upload.title') }}</h2>
    </div>
    <div class="upload-panel" data-upload @if ($featured_event) data-featured-code="{{ $featured_event['code'] }}" @endif>
        <div class="role-row">
            <div>
                <h3>{{ $x('upload.who_title') }}</h3>
                <p class="role-intro">{{ $x('upload.who_text') }}</p>
            </div>
            <div class="role-toggle" role="group" aria-label="{{ $x('upload.role_label') }}">
                <button type="button" class="on" data-role="organizer" aria-pressed="true">{{ $x('upload.role_organizer') }}</button>
                <button type="button" data-role="admin" aria-pressed="false">{{ $x('upload.role_admin') }}</button>
            </div>
        </div>
        <p class="role-note" data-role-note="organizer">{{ $lines('upload.note_organizer') }}</p>
        <p class="role-note" data-role-note="admin" hidden>{{ $lines('upload.note_admin') }}</p>

        <div class="up-signin" data-up-signin>
            <p>{{ $x('upload.signin_text') }} <a href="/account">{{ $x('upload.signin_link') }}</a></p>
            <noscript><p class="up-msg">{{ $x('upload.noscript') }}</p></noscript>
            <form class="up-login" data-up-login hidden>
                <label>{{ $x('upload.email') }}<input type="email" name="email" autocomplete="username" required></label>
                <label>{{ $x('upload.password') }}<input type="password" name="password" autocomplete="current-password" required></label>
                <button class="btn btn-purple" type="submit">{{ $x('upload.signin_button') }}</button>
                <p class="up-msg" data-up-login-msg role="status"></p>
            </form>
        </div>

        <div class="up-work" data-up-work hidden>
            <p class="up-who"><span data-up-who></span> · <button type="button" class="linkish" data-up-signout>{{ $x('upload.signout') }}</button></p>
            <div class="up-pick" data-pick="organizer">
                <label>{{ $x('upload.pick_event') }}
                    <select data-up-events><option value="">{{ $x('upload.pick_placeholder') }}</option></select>
                </label>
            </div>
            <form class="up-pick" data-pick="admin" data-up-admin hidden>
                <label>{{ $x('upload.code_label') }}
                    <input type="text" name="code" maxlength="9" pattern="[Ee][Vv]-[A-Za-z0-9]{6}" placeholder="EV-XXXXXX" autocomplete="off" spellcheck="false" required>
                </label>
                <button class="btn btn-ghost" type="submit">{{ $x('upload.code_button') }}</button>
            </form>
            <p class="up-msg" data-up-status role="status"></p>

            <div class="slots" data-up-slots hidden>
                @foreach ($slotNames as $slot => $label)
                    <div class="slot" data-slot="{{ $slot }}" data-w="{{ $artwork_sizes[$slot]['width'] }}" data-h="{{ $artwork_sizes[$slot]['height'] }}" data-default="{{ $site_artwork[$slot] }}">
                        <h3>{{ $label }}</h3>
                        <span class="size-chip">{{ $sizeText($slot) }}</span>
                        <div class="dz">
                            <img class="dz-preview" src="{{ $site_artwork[$slot] }}" alt="{{ $label }} {{ $x('upload.preview_alt') }}">
                            <div class="dz-hint">{{ $x('upload.recommended') }} <b>{{ $sizeText($slot) }}</b> · {{ $x('upload.formats') }}</div>
                        </div>
                        <p class="meta" data-meta></p>
                        <label class="btn btn-purple">{{ $x('upload.choose') }}<input type="file" accept="image/png,image/jpeg,image/webp" data-upload-input></label>
                        <button type="button" class="btn btn-ghost" data-remove hidden>{{ $x('upload.remove') }}</button>
                    </div>
                @endforeach
            </div>
        </div>

        @if ($has('upload.foot'))
            <div class="upload-foot">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg>
                <span>{{ $lines('upload.foot') }}</span>
            </div>
        @endif
    </div>
</section>

{{-- ---------- FAQ (answers are visible without JavaScript; the script turns them into an accordion) ---------- --}}
@if (count($faq) > 0)
<section class="block wrap" id="faq" aria-labelledby="faqTitle">
    <div class="sec-head">
        <h2 class="sec-title" id="faqTitle">{{ $x('faq.title') }}</h2>
    </div>
    <div class="faq-grid" data-faq>
        @foreach ($faq as $n)
            <div class="faq-item open">
                <button class="faq-q" type="button" aria-expanded="true" aria-controls="faq-a-{{ $n }}" id="faq-q-{{ $n }}">{{ $x('faq.q'.$n) }}{!! $icon['chev'] !!}</button>
                <div class="faq-a" id="faq-a-{{ $n }}" role="region" aria-labelledby="faq-q-{{ $n }}">{{ $lines('faq.a'.$n) }}</div>
            </div>
        @endforeach
    </div>
</section>
@endif

{{-- ---------- Organizer panel (no amount and no charge wording here: those are shown after sign-up) ---------- --}}
<section class="block wrap" id="organizer" aria-labelledby="orgTitle">
    <div class="org-panel">
        <div>
            <h2 id="orgTitle">{{ $x('organizer.title') }}</h2>
            @if ($has('organizer.text'))<p>{{ $lines('organizer.text') }}</p>@endif
            @if (count($benefits) > 0)
                <ul class="org-list">
                    @foreach ($benefits as $benefit)
                        <li><span class="ok">{!! $icon['ok'] !!}</span>{{ $benefit }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
        <div class="org-card">
            <h3>{{ $x('organizer.card_title') }}</h3>
            @if ($has('organizer.card_text'))<p>{{ $x('organizer.card_text') }}</p>@endif
            <div class="sizes">
                @foreach ($slotNames as $slot => $label)
                    <div><b>{{ $label }}</b><span>{{ $sizeText($slot) }}</span></div>
                @endforeach
            </div>
            <a class="btn btn-purple" href="/organizers">{{ $x('organizer.cta') }}</a>
            @if ($has('organizer.cta_upload'))<a class="btn btn-ghost" href="/#upload">{{ $x('organizer.cta_upload') }}</a>@endif
        </div>
    </div>
</section>

{{-- ---------- Footer strip (the first featured event's 1400x100 artwork, or the site's) ---------- --}}
<div class="footer-strip" aria-hidden="true">
    <img src="{{ $artwork['footer'] }}" alt="" loading="lazy" data-art-slot="footer">
</div>

<footer class="site">
    <div class="wrap">
        <div class="foot-grid">
            <div>
                <a class="logo" href="/" aria-label="{{ $x('brand.home_label') }}">
                    <span class="tick">{!! $icon['ticket'] !!}</span>
                    <span>{{ $x('brand.name') }}@if ($has('brand.tagline'))<small>{{ $x('brand.tagline') }}</small>@endif</span>
                </a>
                @if ($has('footer.tagline'))<p class="foot-tag">{{ $x('footer.tagline') }}</p>@endif
                {{-- Social links: only the ones an admin has set. An empty link has no icon at all. --}}
                @if (count($social) > 0)
                    <ul class="social" aria-label="{{ $x('footer.social_label') }}">
                        @foreach ($social as $name => $link)
                            <li><a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer" aria-label="{{ $link['label'] }}" title="{{ $link['label'] }}" data-social="{{ $name }}"><span aria-hidden="true">{{ $socialMark[$name] ?? mb_substr($link['label'], 0, 2) }}</span></a></li>
                        @endforeach
                    </ul>
                @endif
            </div>
            <div>
                <h4>{{ $x('footer.links_title') }}</h4>
                <ul class="foot-links">
                    <li><a href="{{ $eventsHref }}">{{ $x('nav.events') }}</a></li>
                    <li><a href="/#calendar">{{ $x('nav.calendar') }}</a></li>
                    <li><a href="/organizers">{{ $x('nav.organizers') }}</a></li>
                    <li><a href="/#faq">{{ $x('nav.faq') }}</a></li>
                </ul>
            </div>
            <div>
                <h4>{{ $x('footer.help_title') }}</h4>
                <ul class="foot-links">
                    @if ($has('footer.help_faq'))<li><a href="/#faq">{{ $x('footer.help_faq') }}</a></li>@endif
                    @if ($has('footer.help_contact'))<li><a href="/#faq">{{ $x('footer.help_contact') }}</a></li>@endif
                    @if ($has('footer.help_support'))<li><a href="/#faq">{{ $x('footer.help_support') }}</a></li>@endif
                </ul>
            </div>
            <div id="newsletter">
                <h4>{{ $x('footer.news_title') }}</h4>
                <form class="news-form" method="post" action="/api/newsletter/subscribe" data-newsletter>
                    <input type="email" name="email" id="newsEmail" required maxlength="254" autocomplete="email" placeholder="{{ $x('footer.news_placeholder') }}" aria-label="{{ $x('footer.news_label') }}">
                    <button class="btn btn-purple" type="submit" aria-label="{{ $x('footer.news_button_label') }}"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m22 2-11 11M22 2l-7 20-4-9-9-4 20-7Z"/></svg></button>
                </form>
                <p class="news-note" data-newsletter-note role="status">{{ match ($newsletter) {
                    'subscribed' => $x('footer.news_ok'),
                    'already' => $x('footer.news_already'),
                    'invalid' => $x('footer.news_invalid'),
                    default => '',
                } }}</p>
            </div>
        </div>
        <div class="foot-bottom">
            <span>© {{ Display::digits(now()->year) }} {{ $x('footer.copyright') }}</span>
        </div>
    </div>
</footer>

{{-- ---------- Phone bottom bar: real destinations ---------- --}}
<nav class="mobile-nav" aria-label="{{ $x('mobile.nav_label') }}">
    <a href="/" aria-current="page"><svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3 10.5 9-7 9 7V20a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 20V10.5Z"/><path d="M9.5 21.5v-7h5v7"/></svg>{{ $x('mobile.home') }}</a>
    <a href="/events">{!! $icon['ticket'] !!}{{ $x('mobile.events') }}</a>
    <a href="/#search" class="mid" data-focus-search aria-label="{{ $x('mobile.search_label') }}"><span class="fab">{!! $icon['search'] !!}</span></a>
    <a href="/#calendar">{!! $icon['cal'] !!}{{ $x('mobile.calendar') }}</a>
    <a href="/account"><svg width="21" height="21" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4.5 21a7.5 7.5 0 0 1 15 0"/></svg>{{ $x('mobile.account') }}</a>
</nav>
</body>
</html>
