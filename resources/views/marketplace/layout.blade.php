<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="@yield('theme_color', '#FFFFFF')">
    <title>@yield('title', 'Tickabo: বাংলাদেশের ইভেন্টের টিকিট')</title>
    <meta name="description" content="@yield('description', 'বাংলাদেশের ইভেন্ট, তারিখ ধরে: কোথায়, কখন, টিকিট আছে কি না আর দাম কত থেকে শুরু। পছন্দের ইভেন্ট নিজের ক্যালেন্ডারে রাখুন।')">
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
<a class="skip" href="@yield('skip-href', $skipHref ?? '#events')">@yield('skip-label', $skipText ?? 'ইভেন্টের তালিকায় যান')</a>

@if (! empty($demo))
    <div class="sample-banner" role="note">
        <p><strong>নমুনা প্রিভিউ:</strong> এই পাতার ইভেন্টগুলো ডিজাইন দেখানোর জন্য, আসল নয়; টিকিট কেনা আর সাইন আপ এখানে চালু নেই।
            <span lang="en">Sample preview: these events are not real.</span></p>
    </div>
@endif

<header class="nav">
    <div class="nav-in">
        @include('partials.brand', ['page' => ''])
        <nav class="nav-links" aria-label="প্রধান মেনু">
            @hasSection('nav')
                @yield('nav')
            @else
                {{-- Task 28: on non-home pages $home is the home page URL, so these anchors lead back to it. --}}
                <a href="{{ $home ?? '' }}#events">ইভেন্ট</a>
                <a href="{{ $home ?? '' }}#calendar">ক্যালেন্ডার</a>
                <a class="bar-host" href="{{ $home ?? '' }}#organizer">আয়োজক হোন</a>
                <a href="{{ $home ?? '' }}#faq">প্রশ্ন</a>
            @endif
        </nav>
        {{-- Task 25: a page may replace the home search form (empty on the organizers page — it must have exactly one form). $__env->hasSection is the existence check; @hasSection/@sectionMissing only see non-empty content. --}}
        @if ($__env->hasSection('nav-search'))
            @yield('nav-search')
        @else
        <form class="nav-search" action="/" method="get" role="search">
            @if (! empty($demo))<input type="hidden" name="preview" value="demo">@endif
            <label class="visually-hidden" for="nav-q">ইভেন্ট খুঁজুন</label>
            <input id="nav-q" name="q" type="search" value="{{ $q }}" placeholder="ইভেন্ট খুঁজুন" autocomplete="off" data-search>
            <kbd aria-hidden="true">/</kbd>
        </form>
        @endif
        @if ($__env->hasSection('header-cta'))
            @yield('header-cta')
        @else
        <a class="btn btn--black btn--sm" href="#events">টিকিট দেখুন</a>
        @endif
        {{-- Brief E §4: the same combined sign-in entry as the home page header. --}}
        <a class="btn btn--line btn--sm tk-header-login" href="/login">Admin / Organizer Login</a>
    </div>
</header>

@yield('content')

<footer class="foot">
    <div class="foot-in">
        <p class="foot-brand">Tickabo</p>
        @if ($__env->hasSection('footer-links'))
            @yield('footer-links')
        @else
        <nav class="foot-links" aria-label="ফুটার">
            <a href="#events">ইভেন্ট</a>
            <a href="#calendar">ক্যালেন্ডার</a>
            <a href="#organizer">আয়োজক হোন</a>
            <a href="#faq">প্রশ্ন</a>
        </nav>
        @endif
        <p class="foot-small">© {{ \App\Modules\Marketplace\Support\Bangla::digits(now()->year) }} Tickabo। বাংলাদেশের ইভেন্টের টিকিট।</p>
    </div>
</footer>
</body>
</html>
