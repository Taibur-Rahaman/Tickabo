@extends('marketplace.layout')

{{-- Task 28 (OD-035): guest ticket lookup. Order code + the email used at checkout bring the tickets back.
     A shell over POST /api/guest/orders/lookup: the email goes in the request body, never in a URL. --}}

@section('title', $title)

@push('head')
    <meta name="robots" content="noindex">
    <link rel="stylesheet" href="/marketplace-assets/guest.css?v={{ $assetVersion }}">
    <script src="/marketplace-assets/guest.js?v={{ $assetVersion }}" defer></script>
@endpush

@section('content')
@php $bn = app()->getLocale() === 'bn'; @endphp
<main id="main" class="co" tabindex="-1">
    <div class="wrap co-narrow">
        {{-- §P: the post-payment redirect lands here with a notice (paid / review / unknown). --}}
        @if (($payment ?? null) === 'paid')
            <p class="co-alert" role="alert">{{ __('public.lk_paid') }}</p>
        @elseif (($payment ?? null) === 'review')
            <p class="co-alert" role="alert">{{ __('public.lk_review') }}</p>
        @elseif (($payment ?? null) === 'unknown')
            <p class="co-alert" role="alert">{{ __('public.lk_unknown') }}</p>
        @elseif (($payment ?? null) === 'unverified')
            <p class="co-alert" role="alert">{{ __('public.lk_unverified') }}</p>
        @endif
        <form class="co-panel" id="lk-form" novalidate data-api="{{ $apiBase }}" data-lang="{{ $bn ? 'bn' : 'en' }}">
            <h1 class="co-title">{{ __('public.lk_heading') }}</h1>
            <p class="co-lede">{{ __('public.lk_lede') }}</p>
            <label class="co-field">{{ __('public.lk_code') }}
                <input id="lk-code" name="public_code" type="text" autocomplete="off" autocapitalize="characters" spellcheck="false"
                       maxlength="20" placeholder="OR-XXXXXXXXXX" value="{{ $code }}" required aria-describedby="lk-code-help">
                <span class="co-help" id="lk-code-help">{{ $bn ? 'কোডটা OR- দিয়ে শুরু, তারপর ১০টি অক্ষর/সংখ্যা — টিকিটের ইমেইলে পাবেন, যেমন OR-AB12CD34EF।' : 'The code starts with OR- followed by 10 letters/numbers — it is in your ticket email, e.g. OR-AB12CD34EF.' }}</span>
                <span class="co-error" data-error="public_code" hidden></span>
            </label>
            <label class="co-field">{{ __('public.lk_email') }}
                <input id="lk-email" name="email" type="email" inputmode="email" autocomplete="email" maxlength="255" placeholder="you@example.com" required>
                <span class="co-error" data-error="email" hidden></span>
            </label>
            <p class="co-alert" id="lk-alert" role="alert" hidden></p>
            <button class="btn btn--primary co-submit" id="lk-submit" type="submit">{{ __('public.lk_submit') }}</button>
            <noscript><p class="co-alert">{{ __('public.lk_noscript') }}</p></noscript>
        </form>

        <section class="co-panel" id="lk-result" tabindex="-1" aria-live="polite" hidden>
            <h2 id="lk-event"></h2>
            <p class="co-lede" id="lk-when"></p>
            <p class="co-code">{{ __('public.co_order_code') }} <strong id="lk-order"></strong></p>
            <p class="badge" id="lk-status"></p>
            <p class="co-lede" id="lk-text"></p>
            <ul class="co-tickets" id="lk-tickets" hidden></ul>
            <p class="co-note" id="lk-expiry" hidden></p>
        </section>
    </div>
</main>
@endsection
