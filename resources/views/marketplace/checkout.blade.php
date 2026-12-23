@extends('marketplace.layout')

@section('body_class', 'page-checkout')

{{-- Task 28 (OD-035): guest checkout. Buy without an account: pick tickets, give name / phone / email, pay.
     Server-rendered from live data; guest.js posts to POST /api/guest/orders and follows the payment redirect.
     No inline script or style (the page is served with a strict Content-Security-Policy). --}}

@section('title', $title)

@push('head')
    <link rel="stylesheet" href="/marketplace-assets/guest.css?v={{ $assetVersion }}">
    {{-- Brief K lane 5: signed-in buyers get name/email prefilled from their own account
         (session.js reads this browser's stored customer sign-in; guest checkout still works
         signed out, and nothing is prefilled then). --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    <meta name="tickabo-portal" content="customer">
    <meta name="tickabo-session" content="shell">
    <script src="/panel-assets/session.js?v={{ \App\Support\AssetVersion::for('panel-assets/session.js') }}" defer></script>
    <script src="/marketplace-assets/guest.js?v={{ $assetVersion }}" defer></script>
@endpush

@section('content')
<main id="main" class="co" tabindex="-1">
    <div class="wrap co-grid">
        <section class="co-event" aria-labelledby="co-event-title">
            @include('marketplace.partials.poster', ['t' => $event + ['state' => $over ? 'sold_out' : 'on_sale']])
            <div class="co-event-body">
                {{-- Brief K: the datebox poster already shows weekday/day/month/time; repeat the
                     date in text only when artwork replaces the datebox. --}}
                @if (! empty($event['artwork']['header'] ?? null))
                <p class="card-when"><time datetime="{{ $event['datetime'] }}">{{ $event['date_text'] }}, {{ $event['time_text'] }}</time></p>
                @endif
                <h1 class="co-title" id="co-event-title">{{ $event['title'] }}</h1>
                @if ($event['venue'] !== '')
                    <p class="card-venue">{{ $event['venue'] }}</p>
                @endif
            </div>
        </section>

        <div class="co-side">
            {{-- §P: a failed/cancelled payment returns the customer here with a clear message. --}}
            @if (($payment ?? null) === 'failed')
                <p class="co-alert" role="alert">{{ __('public.co_payment_failed') }}</p>
            @elseif (($payment ?? null) === 'unverified')
                {{-- H-C1: verification failed — the money may still have been taken, so do NOT tell
                     the customer to pay again. Check the ticket lookup first. --}}
                <p class="co-alert" role="alert">{{ __('public.co_payment_unverified') }}</p>
            @endif
            @if (! $can_buy)
                <section class="co-panel" data-co-closed>
                    @if ($over)
                        <h2>{{ __('public.co_over_title') }}</h2>
                        <p class="co-lede">{{ __('public.co_over_text') }}</p>
                    @elseif ($no_payment)
                        <h2>{{ __('public.co_no_payment_title') }}</h2>
                        <p class="co-lede">{{ __('public.co_no_payment_text') }}</p>
                    @else
                        <h2>{{ __('public.co_none_title') }}</h2>
                        <p class="co-lede">{{ __('public.co_none_text') }}</p>
                    @endif
                    @if (count($types) > 0)
                        <ul class="co-types">
                            @foreach ($types as $type)
                                <li class="co-type">
                                    <div class="co-type-info">
                                        <p class="co-type-name">{{ $type['name'] }}</p>
                                        <p class="price">{{ $type['price_text'] }}</p>
                                    </div>
                                    <p class="badge badge--{{ $type['state'] }}">{{ $type['state_label'] }}</p>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <p><a class="btn btn--quiet" href="/#events">{{ __('public.co_other_events') }}</a></p>
                </section>
            @else
                {{-- Brief K: the form also works without JavaScript (dead/stale guest.js must never
                     make tickets unbuyable): it posts to the same checkout URL and the server
                     creates the order and sends the buyer to payment. guest.js intercepts the
                     submit when it loads and uses the JSON API as before. --}}
                <form class="co-panel" id="co-form" novalidate method="post" action="/events/{{ $event['code'] }}/checkout"
                      data-api="{{ $apiBase }}" data-lookup="{{ $lookupUrl }}" data-event-id="{{ $event['id'] }}"
                      data-can-pay="{{ $can_pay ? '1' : '0' }}">
                    <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                    @if (($checkout_error ?? null) !== null)
                        <p class="co-alert" role="alert">{{ $checkout_error }}</p>
                    @endif
                    {{-- Brief L FB-03: the buyer sees there is a payment step after details. --}}
                    <p class="co-hint co-steps" aria-label="{{ __('public.co_steps_label') }}"><span>{{ __('public.co_step_tickets') }}</span> → <span>{{ __('public.co_step_details') }}</span> → <span>{{ __('public.co_step_payment') }}</span></p>
                    <h2>{{ __('public.co_pick') }}</h2>
                    <ul class="co-types">
                        @foreach ($types as $type)
                            <li class="co-type{{ $type['pickable'] ? '' : ' co-type--off' }}"
                                @if ($type['pickable']) data-type="{{ $type['id'] }}" data-price="{{ $type['price_minor'] }}" data-max="{{ $type['max'] }}" @endif>
                                <div class="co-type-info">
                                    <p class="co-type-name">{{ $type['name'] }}</p>
                                    <p class="price">{{ $type['price_text'] }}</p>
                                    {{-- Brief L CO-08/EV-05: one hint line per type, and an exact
                                         remaining count only when stock is low. No sold counts. --}}
                                    @if (! $type['buyable'])
                                        <p class="badge badge--{{ $type['state'] }}">{{ $type['state_label'] }}</p>
                                    @elseif (! $type['pickable'])
                                        <p class="co-hint">{{ __('public.co_no_online_payment') }}</p>
                                    @elseif ($type['few_left'])
                                        <p class="co-hint co-hint--few" data-few-left>{{ __('public.only_left', ['left' => \App\Modules\Marketplace\Support\Display::count($type['remaining'])]) }}</p>
                                    @endif
                                </div>
                                @if ($type['pickable'])
                                    <div class="co-qty">
                                        <button class="co-step" type="button" data-step="-1" aria-label="{{ __('public.co_one_less', ['name' => $type['name']]) }}">−</button>
                                        <input class="co-count" name="qty[{{ $type['id'] }}]" type="number" inputmode="numeric" min="0" max="{{ $type['max'] }}" step="1" value="0"
                                               aria-label="{{ __('public.co_qty_label', ['name' => $type['name']]) }}">
                                        <button class="co-step" type="button" data-step="1" aria-label="{{ __('public.co_one_more', ['name' => $type['name']]) }}">+</button>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    {{-- Brief L CO-08: the per-order cap is explained once, not per type. --}}
                    <p class="co-hint">{{ __('public.co_cap_once', ['max' => \App\Modules\Marketplace\Support\Display::count($order_cap)]) }}</p>

                    {{-- A breakdown, not just a total: one line per picked category, then the
                         ticket total. Brief L CO-09: the empty state is server-rendered, so it
                         shows even before (or without) guest.js. --}}
                    <div class="co-breakdown" id="co-breakdown" aria-live="polite">
                        <ul class="co-lines" id="co-lines"><li class="co-line co-line--empty" id="co-empty">{{ __('public.co_no_tickets_picked') }}</li></ul>
                        <p class="co-subtotal">{{ __('public.co_ticket_price') }} <strong id="co-subtotal">৳{{ \App\Modules\Marketplace\Support\Display::digits(0) }}</strong></p>
                    </div>
                    <p class="co-total">{{ __('public.co_total') }} <strong id="co-total" aria-live="polite">৳{{ \App\Modules\Marketplace\Support\Display::digits(0) }}</strong></p>

                    <h2>{{ __('public.co_your_details') }}</h2>
                    <p class="co-lede">{{ __('public.co_details_lede') }}</p>
                    <label class="co-field">{{ __('public.co_name') }}
                        <input id="co-name" name="name" type="text" autocomplete="name" maxlength="100" required>
                        <span class="co-error" data-error="buyer.name" hidden></span>
                    </label>
                    <label class="co-field">{{ __('public.co_phone') }}
                        <input id="co-phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="20" placeholder="{{ __('public.co_phone_placeholder') }}" required>
                        <span class="co-error" data-error="buyer.phone" hidden></span>
                    </label>
                    <label class="co-field">{{ __('public.co_email') }}
                        <input id="co-email" name="email" type="email" inputmode="email" autocomplete="email" maxlength="255" placeholder="{{ __('public.co_email_placeholder') }}" required>
                        <span class="co-error" data-error="buyer.email" hidden></span>
                    </label>

                    {{-- Brief L CO-04: a Payment row always shows before the submit button,
                         even with one gateway. Method/charge wording is claimed only for a
                         real PayStation offering (see the controller); a free-only order
                         says so by having no payment row content beyond the refund line. --}}
                    @if ($payment_info['has_paid'])
                        <section class="co-pay" id="co-payment" aria-labelledby="co-payment-title">
                            <h2 id="co-payment-title">{{ __('public.co_payment') }}</h2>
                            @if (count($gateways) > 1)
                                <fieldset class="co-pay" id="co-gateways">
                                    <legend>{{ __('public.co_gateway') }}</legend>
                                    @foreach ($gateways as $gi => $gateway)
                                        <label class="co-choice">
                                            <input type="radio" name="gateway" value="{{ $gateway['key'] }}" @checked($gi === 0)>
                                            <span>{{ $gateway['name'] }}</span>
                                        </label>
                                    @endforeach
                                </fieldset>
                            @elseif (count($gateways) === 1)
                                <input type="hidden" name="gateway" value="{{ $gateways[0]['key'] }}">
                            @endif
                            @if ($payment_info['paystation'])
                                <p class="co-hint">{{ __('public.co_payment_methods', ['gateway' => $payment_info['paystation']['name']]) }}</p>
                                <p class="co-hint">{{ __('public.co_payment_secure', ['gateway' => $payment_info['paystation']['name']]) }}</p>
                                @if ($payment_info['customer_pays_charge'])
                                    <p class="co-hint">{{ __('public.co_payment_charge', ['gateway' => $payment_info['paystation']['name']]) }}@if ($payment_info['charge_rate_text']) {{ __('public.co_payment_charge_rate', ['rate' => $payment_info['charge_rate_text']]) }}@endif</p>
                                @endif
                            @elseif (count($gateways) === 1)
                                <p class="co-hint">{{ __('public.co_payment_gateway', ['gateway' => $gateways[0]['name']]) }}</p>
                            @else
                                <p class="co-hint">{{ __('public.co_payment_generic') }}</p>
                            @endif
                        </section>
                    @endif
                    <p class="co-note">{{ __('public.co_refund_line') }} <a href="/refund-request">{{ __('public.co_refund_link') }}</a></p>

                    <p class="co-alert" id="co-alert" role="alert" hidden></p>
                    {{-- Not disabled in the HTML: guest.js disables it until a quantity is picked, but a
                         buyer whose script never loaded must still be able to submit (server validates). --}}
                    <button class="btn btn--primary co-submit" id="co-submit" type="submit"
                            data-label-pay="{{ __('public.co_continue_payment') }}"
                            data-label-free="{{ __('public.co_get_tickets') }}">{{ $payment_info['all_free'] ? __('public.co_get_tickets') : __('public.co_continue_payment') }}</button>
                    <noscript><p class="co-note">{{ __('public.co_noscript') }}</p></noscript>
                    <p class="co-note">{{ __('public.co_bought_before') }} <a href="{{ $lookupUrl }}">{{ __('public.co_find_tickets') }}</a></p>
                </form>

                <section class="co-panel" id="co-done" tabindex="-1" hidden>
                    <h2 id="co-done-title"></h2>
                    <p class="co-lede" id="co-done-text"></p>
                    <p class="co-code">{{ __('public.co_order_code') }} <strong id="co-done-code"></strong></p>
                    <p class="co-note">{{ __('public.co_keep_code') }}</p>
                    <p class="co-actions">
                        <a class="btn btn--primary" id="co-done-pay" href="#" hidden>{{ __('public.co_pay_now') }}</a>
                        <a class="btn btn--quiet" id="co-done-lookup" href="{{ $lookupUrl }}">{{ __('public.co_lookup_link') }}</a>
                    </p>
                </section>
            @endif
        </div>
    </div>
</main>
@endsection
