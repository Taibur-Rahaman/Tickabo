{{-- P1: public event page, GET /events/{public_code}. Title, date/time, venue, ticket types with prices, one buy button.
     Look and tokens: design-system/pages/event.md. No script of its own. --}}
@extends('marketplace.layout')

@section('title', $title.' | Tickabo')
@section('body_class', 'page-event')
@section('theme_color', '#FFFFFF')
@section('skip-href', '#event')
@section('skip-label', __('public.ev_skip'))

{{-- Item 31 (§N11): preload the hero banner — it is the page's largest image and was
     discovered only after the stylesheet, so first paint showed a blank white hero for
     ~2s. The preload uses the same URL as the <img> below, so the browser reuses it. --}}
@push('head')
    @if ($hero_image)
        <link rel="preload" as="image" href="{{ $hero_image }}" fetchpriority="high">
    @endif
@endpush

@section('content')
<main id="event" class="ev" tabindex="-1" data-state="{{ $state }}">
    {{-- Brief F point 22(a): the hero is an IMAGE, not the purple colour — the event's own header
         artwork (uploaded by the organizer inside the event, or by an admin), else the site's
         header picture, else a neutral placeholder tile, never a solid colour block. --}}
    @if ($hero_image)
        <div class="ev-hero ev-hero--img"><img src="{{ $hero_image }}" alt="" fetchpriority="high" decoding="async"></div>
    @else
        <div class="ev-hero ev-hero--none" role="img" aria-label="{{ __('public.ev_no_image') }}"></div>
    @endif
    <div class="wrap ev-grid">
        <header class="ev-head">
            <p><span class="badge badge--{{ $state_class }}">{{ $state_label }}</span></p>
            <h1 class="ev-title">{{ $title }}</h1>
            <dl class="ev-facts">
                <div>
                    <dt>{{ __('public.ev_when') }}</dt>
                    <dd>
                        <time datetime="{{ $datetime }}">{{ $date_text }}, {{ $time_text }}</time>
                        @if ($ends_text)
                            <span class="ev-sub">{{ $ends_text }}</span>
                        @endif
                        <span class="ev-sub">{{ $tz_label }}</span>
                    </dd>
                </div>
                @if ($venue)
                    <div>
                        <dt>{{ __('public.ev_venue') }}</dt>
                        <dd>{{ $venue }}</dd>
                    </div>
                @endif
            </dl>

            {{-- Brief H, H-F1: description + organizer info, below the venue block, in the left
                 column. Real data only: the description section renders only when a description
                 is stored (otherwise nothing — no invented copy); the organizer name comes from
                 the event's real organizer record. --}}
            @if (! $description)
                <section class="ev-about" aria-labelledby="ev-about-title">
                    <h2 id="ev-about-title">{{ __('public.ev_about') }}</h2>
                    <p class="ev-about-empty">{{ __('public.ev_no_description') }}</p>
                </section>
            @endif
            @if ($description)
                <section class="ev-about" aria-labelledby="ev-about-title">
                    <h2 id="ev-about-title">{{ __('public.ev_about') }}</h2>
                    {{-- Brief H, H-F1b v2 (F1b-2): a long description is clamped to about 6 lines so it
                         cannot push the ticket panel off screen on phones; the button below expands it.
                         The button stays hidden until site.js measures that the text is actually clamped. --}}
                    <p class="ev-about-text" id="evAboutText">{!! nl2br(e($description)) !!}</p>
                    <button type="button" class="ev-about-more" id="evAboutMore" hidden aria-expanded="false" data-read-more="{{ __('public.ev_read_more') }}" data-read-less="{{ __('public.ev_read_less') }}">{{ __('public.ev_read_more') }}</button>
                </section>
            @endif
            @if ($organizer_name)
                <section class="ev-organizer" aria-labelledby="ev-organizer-title">
                    <h2 id="ev-organizer-title">{{ __('public.ev_organizer') }}</h2>
                    <p>{{ $organizer_name }}</p>
                </section>
            @endif
        </header>

        <section class="ev-panel" aria-labelledby="ev-tickets-title">
            <h2 id="ev-tickets-title">{{ __('public.ev_types') }}</h2>
            @if (count($types) > 0)
                <ul class="ev-types">
                    @foreach ($types as $type)
                        <li class="ev-type{{ $type['muted'] ? ' ev-type--off' : '' }}">
                            <span class="ev-type-name">{{ $type['name'] }}</span>
                            @if ($type['badge'])
                                <span class="badge badge--{{ $type['badge_class'] }}">{{ $type['badge'] }}</span>
                            @endif
                            <span class="ev-type-price">{{ $type['price_text'] }}</span>
                            {{-- Brief L EV-05: no exact sold count in public; remaining only when low. --}}
                            @if ($type['few_left'])
                                <span class="ev-type-counts ev-type-counts--few" data-few-left>{{ __('public.only_left', ['left' => \App\Modules\Marketplace\Support\Display::count($type['remaining'])]) }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($buyable)
                <a class="btn btn--buy ev-cta" href="{{ $checkout_url }}">{{ __('public.buy') }}</a>
            @else
                <p class="ev-note">{{ $note }}</p>
            @endif
        </section>
    </div>
</main>
@endsection
