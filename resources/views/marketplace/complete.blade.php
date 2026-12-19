@extends('marketplace.layout')

{{-- Brief J: the post-purchase page. Straight after the purchase (payment return, or a free order) the browser that
     placed the order shows every ticket with its own "Download ticket PDF" button, plus one ZIP for several tickets.
     No order-code entry, no email check: the page proves the order with the checkout token this tab kept
     (POST /api/checkout/orders/{code}/tickets, token in the body). A browser without that token (another device,
     another tab) is told where its tickets are: the ticket email has the PDFs attached. --}}

@section('title', $title)

@push('head')
    <meta name="robots" content="noindex">
    <link rel="stylesheet" href="/marketplace-assets/guest.css?v={{ $assetVersion }}">
    <script src="/marketplace-assets/complete.js?v={{ $assetVersion }}" defer></script>
@endpush

@section('content')
<main id="main" class="co" tabindex="-1" lang="en">
    <div class="wrap co-narrow">
        <section class="co-panel" id="oc-panel" tabindex="-1" aria-live="polite"
                 data-api="{{ $apiBase }}" data-code="{{ $code }}" data-payment="{{ $payment ?? '' }}">
            <h1 class="co-title" id="oc-title">Getting your tickets</h1>
            <p class="co-lede" id="oc-text">Checking your order. This takes a moment.</p>
            <p class="co-code">Order <strong>{{ $code }}</strong></p>
            <p class="co-lede" id="oc-event" hidden></p>
            <ul class="co-tickets" id="oc-tickets" hidden></ul>
            <div class="co-actions" id="oc-all" hidden>
                <a class="btn btn--primary" id="oc-zip" href="#" rel="noopener">Download all tickets (ZIP)</a>
            </div>
            <p class="co-note" id="oc-note" hidden></p>
            <p class="co-alert" id="oc-alert" role="alert" hidden></p>
            <noscript><p class="co-alert">This page needs JavaScript to show your tickets. Your ticket email has the PDFs attached.</p></noscript>
            <p class="co-note"><a href="/account#tickets">{{ __('public.oc_account') }}</a> · <a href="/tickets/lookup">{{ __('public.oc_lookup') }}</a></p>
        </section>
    </div>
</main>
@endsection
