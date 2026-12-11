{{-- P1: public event page, GET /events/{public_code}. Title, date/time, venue, ticket types with prices, one buy button.
     Look and tokens: design-system/pages/event.md. No script of its own. --}}
@extends('marketplace.layout')

@section('title', $title.' | Tickabo')
@section('body_class', 'page-event')
@section('theme_color', '#FFFFFF')
@section('skip-href', '#event')
@section('skip-label', 'ইভেন্টের তথ্যে যান')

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
        <div class="ev-hero ev-hero--none" role="img" aria-label="এই ইভেন্টের কোনো ছবি আপলোড করা হয়নি"></div>
    @endif
    <div class="wrap ev-grid">
        <header class="ev-head">
            <p><span class="badge badge--{{ $state_class }}">{{ $state_label }}</span></p>
            <h1 class="ev-title">{{ $title }}</h1>
            <dl class="ev-facts">
                <div>
                    <dt>তারিখ ও সময়</dt>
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
                        <dt>স্থান</dt>
                        <dd>{{ $venue }}</dd>
                    </div>
                @endif
            </dl>
        </header>

        <section class="ev-panel" aria-labelledby="ev-tickets-title">
            <h2 id="ev-tickets-title">টিকিটের ধরন ও দাম</h2>
            @if (count($types) > 0)
                <ul class="ev-types">
                    @foreach ($types as $type)
                        <li class="ev-type{{ $type['muted'] ? ' ev-type--off' : '' }}">
                            <span class="ev-type-name">{{ $type['name'] }}</span>
                            @if ($type['badge'])
                                <span class="badge badge--{{ $type['badge_class'] }}">{{ $type['badge'] }}</span>
                            @endif
                            <span class="ev-type-price">{{ $type['price_text'] }}</span>
                            {{-- Brief F point 22(c): sold / remaining counts per category. --}}
                            <span class="ev-type-counts">{{ \App\Modules\Marketplace\Support\Bangla::count($type['sold']) }} বিক্রি হয়েছে · {{ \App\Modules\Marketplace\Support\Bangla::count($type['remaining']) }} বাকি</span>
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($buyable)
                <a class="btn btn--buy ev-cta" href="{{ $checkout_url }}">টিকিট কিনুন</a>
            @else
                <p class="ev-note">{{ $note }}</p>
            @endif
        </section>
    </div>
</main>
@endsection
