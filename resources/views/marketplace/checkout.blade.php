@extends('marketplace.layout')

@section('body_class', 'page-checkout')

{{-- Task 28 (OD-035): guest checkout. Buy without an account: pick tickets, give name / phone / email, pay.
     Server-rendered from live data; guest.js posts to POST /api/guest/orders and follows the payment redirect.
     No inline script or style (the page is served with a strict Content-Security-Policy). --}}

@section('title', $title)

@push('head')
    <link rel="stylesheet" href="/marketplace-assets/guest.css?v={{ $assetVersion }}">
    <script src="/marketplace-assets/guest.js?v={{ $assetVersion }}" defer></script>
@endpush

@section('content')
<main id="main" class="co" tabindex="-1">
    <div class="wrap co-grid">
        <section class="co-event" aria-labelledby="co-event-title">
            @include('marketplace.partials.poster', ['t' => $event + ['state' => $over ? 'sold_out' : 'on_sale']])
            <div class="co-event-body">
                <p class="card-when"><time datetime="{{ $event['datetime'] }}">{{ $event['date_text'] }}, {{ $event['time_text'] }}</time></p>
                <h1 class="co-title" id="co-event-title">{{ $event['title'] }}</h1>
                @if ($event['venue'] !== '')
                    <p class="card-venue">{{ $event['venue'] }}</p>
                @endif
            </div>
        </section>

        <div class="co-side">
            {{-- §P: a failed/cancelled payment returns the customer here with a clear message. --}}
            @if (($payment ?? null) === 'failed')
                <p class="co-alert" role="alert">পেমেন্ট সম্পন্ন হয়নি, তাই টিকিট তৈরি হয়নি। আবার চেষ্টা করুন।</p>
            @elseif (($payment ?? null) === 'unverified')
                {{-- H-C1: verification failed — the money may still have been taken, so do NOT tell
                     the customer to pay again. Check the ticket lookup first. --}}
                <p class="co-alert" role="alert">আপনার পেমেন্ট যাচাই করা যায়নি। টাকা কেটে থাকলে আবার পেমেন্ট করবেন না — অর্ডার কোড আর ইমেইল দিয়ে টিকিট দেখুন।</p>
            @endif
            @if (! $can_buy)
                <section class="co-panel" data-co-closed>
                    @if ($over)
                        <h2>এই ইভেন্ট শেষ হয়ে গেছে</h2>
                        <p class="co-lede">এই ইভেন্টের টিকিট বিক্রি বন্ধ।</p>
                    @elseif ($no_payment)
                        <h2>এখন অনলাইনে কেনা যাচ্ছে না</h2>
                        <p class="co-lede">এই ইভেন্টের অনলাইন পেমেন্ট এখনো চালু হয়নি। একটু পরে আবার দেখুন, অথবা আয়োজকের সঙ্গে যোগাযোগ করুন।</p>
                    @else
                        <h2>এখন কেনার মতো টিকিট নেই</h2>
                        <p class="co-lede">সব টিকিট শেষ, অথবা বিক্রি এখনো শুরু হয়নি। নিচে প্রতিটি টিকিটের অবস্থা দেখুন।</p>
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
                    <p><a class="btn btn--quiet" href="/#events">অন্য ইভেন্ট দেখুন</a></p>
                </section>
            @else
                <form class="co-panel" id="co-form" novalidate
                      data-api="{{ $apiBase }}" data-lookup="{{ $lookupUrl }}"
                      data-can-pay="{{ $can_pay ? '1' : '0' }}">
                    <h2>টিকিট বেছে নিন</h2>
                    <ul class="co-types">
                        @foreach ($types as $type)
                            <li class="co-type{{ $type['pickable'] ? '' : ' co-type--off' }}"
                                @if ($type['pickable']) data-type="{{ $type['id'] }}" data-price="{{ $type['price_minor'] }}" data-max="{{ $type['max'] }}" @endif>
                                <div class="co-type-info">
                                    <p class="co-type-name">{{ $type['name'] }}</p>
                                    <p class="price">{{ $type['price_text'] }}</p>
                                    {{-- Brief F point 22(c): sold / remaining counts per category. --}}
                                    <p class="co-hint">{{ \App\Modules\Marketplace\Support\Bangla::count($type['sold']) }} বিক্রি হয়েছে · {{ \App\Modules\Marketplace\Support\Bangla::count($type['remaining']) }} বাকি</p>
                                    @if (! $type['buyable'])
                                        <p class="badge badge--{{ $type['state'] }}">{{ $type['state_label'] }}</p>
                                    @elseif (! $type['pickable'])
                                        <p class="co-hint">এই টিকিটের অনলাইন পেমেন্ট এখন চালু নেই।</p>
                                    @elseif ($type['max_reason'] === 'stock')
                                        <p class="co-hint">শুধু {{ \App\Modules\Marketplace\Support\Bangla::count($type['remaining']) }} বাকি, তাই এক অর্ডারে সর্বোচ্চ {{ \App\Modules\Marketplace\Support\Bangla::count($type['max']) }}</p>
                                    @elseif ($type['max_reason'] === 'order')
                                        <p class="co-hint">এক অর্ডারে সর্বোচ্চ {{ \App\Modules\Marketplace\Support\Bangla::count($type['max']) }} (এক অর্ডারের সীমা)</p>
                                    @else
                                        <p class="co-hint">এক অর্ডারে সর্বোচ্চ {{ \App\Modules\Marketplace\Support\Bangla::count($type['max']) }} (এই ক্যাটাগরির সীমা)</p>
                                    @endif
                                </div>
                                @if ($type['pickable'])
                                    <div class="co-qty">
                                        <button class="co-step" type="button" data-step="-1" aria-label="{{ $type['name'] }}: একটি কমান">−</button>
                                        <input class="co-count" type="number" inputmode="numeric" min="0" max="{{ $type['max'] }}" step="1" value="0"
                                               aria-label="{{ $type['name'] }}: টিকিটের সংখ্যা">
                                        <button class="co-step" type="button" data-step="1" aria-label="{{ $type['name'] }}: একটি বাড়ান">+</button>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>

                    {{-- Brief F point 22(c): a breakdown, not just a total — one line per picked
                         category, then the total. The total is the ticket total: nothing is added
                         on top of it here. --}}
                    <div class="co-breakdown" id="co-breakdown" aria-live="polite">
                        <ul class="co-lines" id="co-lines"></ul>
                        <p class="co-subtotal">টিকিটের দাম <strong id="co-subtotal">৳০</strong></p>
                        <p class="co-hint">এর বাইরে আর কিছু দিতে হবে না।</p>
                    </div>
                    <p class="co-total">মোট <strong id="co-total" aria-live="polite">৳০</strong></p>

                    @if (count($gateways) > 1)
                        <fieldset class="co-pay" id="co-gateways">
                            <legend>পেমেন্টের মাধ্যম</legend>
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

                    <h2>আপনার তথ্য</h2>
                    <p class="co-lede">অ্যাকাউন্ট খোলা লাগবে না। টিকিট আর QR কোড এই ইমেইলে যাবে, তাই ঠিকানাটা মিলিয়ে নিন।</p>
                    <label class="co-field">নাম
                        <input id="co-name" name="name" type="text" autocomplete="name" maxlength="100" required>
                        <span class="co-error" data-error="buyer.name" hidden></span>
                    </label>
                    <label class="co-field">মোবাইল নম্বর
                        <input id="co-phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="20" placeholder="01712345678" required>
                        <span class="co-error" data-error="buyer.phone" hidden></span>
                    </label>
                    <label class="co-field">ইমেইল
                        <input id="co-email" name="email" type="email" inputmode="email" autocomplete="email" maxlength="255" placeholder="you@example.com" required>
                        <span class="co-error" data-error="buyer.email" hidden></span>
                    </label>

                    <p class="co-alert" id="co-alert" role="alert" hidden></p>
                    <button class="btn btn--primary co-submit" id="co-submit" type="submit" disabled>টিকিট কিনুন</button>
                    <noscript><p class="co-alert">টিকিট কিনতে এই পাতায় JavaScript চালু থাকা দরকার।</p></noscript>
                    <p class="co-note">আগে কিনেছেন? <a href="{{ $lookupUrl }}">অর্ডার কোড আর ইমেইল দিয়ে টিকিট খুঁজুন</a>।</p>
                </form>

                <section class="co-panel" id="co-done" tabindex="-1" hidden>
                    <h2 id="co-done-title"></h2>
                    <p class="co-lede" id="co-done-text"></p>
                    <p class="co-code">অর্ডার কোড <strong id="co-done-code"></strong></p>
                    <p class="co-note">এই কোডটা লিখে রাখুন। ইমেইল না পেলে কোড আর ইমেইল ঠিকানা দিয়ে টিকিট আবার বের করা যাবে।</p>
                    <ul class="co-tickets" id="co-done-tickets" hidden></ul>
                    <p class="co-actions">
                        <a class="btn btn--primary" id="co-done-pay" href="#" hidden>এখনই পেমেন্টে যান</a>
                        <a class="btn btn--quiet" id="co-done-lookup" href="{{ $lookupUrl }}">টিকিট খুঁজুন</a>
                    </p>
                </section>
            @endif
        </div>
    </div>
</main>
@endsection
