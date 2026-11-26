@extends('marketplace.layout')

@section('content')
{{-- HERO: the page's one bold moment. Stage-light shader behind, featured events as a 3D hover gallery. --}}
<section class="hero" aria-labelledby="hero-title">
    <canvas class="hero-stage" aria-hidden="true"></canvas>
    <div class="hero-inner">
        <div class="hero-copy">
            <h1 id="hero-title">
                <span class="hero-line" style="--l: 0">পরের ইভেন্ট খুঁজুন,</span>
                <span class="hero-line" style="--l: 1">টিকিট কাটুন এখানেই।</span>
            </h1>
            <p class="hero-lede" style="--l: 2">তারিখ ধরে দেখুন কোথায় কী হচ্ছে, পছন্দেরটা নিজের ক্যালেন্ডারে রাখুন, সময়মতো টিকিট কিনুন।</p>
            <div class="hero-actions" style="--l: 3">
                <a class="btn btn--primary" href="#events" data-magnetic>ইভেন্ট দেখুন</a>
                <a class="btn btn--ghost" href="#organizer">ইভেন্ট আয়োজক হোন</a>
                @if ($hero_count)
                    <p class="hero-count">{{ $hero_count }}</p>
                @endif
            </div>
        </div>

        @if (count($featured) > 0)
            <div class="gallery" role="group" aria-label="সামনের ইভেন্ট" style="--l: 4">
                @foreach ($featured as $fi => $t)
                    <article class="g-item{{ $fi === 0 ? ' is-active' : '' }}" data-g-item>
                        <button class="g-toggle" type="button" aria-pressed="{{ $fi === 0 ? 'true' : 'false' }}"
                                aria-label="{{ $t['title'] }}, {{ $t['date_text'] }}"></button>
                        @include('marketplace.partials.poster', ['t' => $t])
                        <div class="g-info">
                            @if ($t['sample'])
                                <p class="sample-tag">{{ \App\Modules\Marketplace\Demo\DemoEvents::LABEL }}</p>
                            @endif
                            <h2 class="g-title">{{ $t['title'] }}</h2>
                            <p>{{ $t['date_text'] }}, {{ $t['time_text'] }}</p>
                            <p>{{ $t['venue'] }}</p>
                            <p class="g-buy">
                                @if ($t['price_text'])<span class="price">{{ $t['price_text'] }}</span>@endif
                                <a class="g-link" href="#{{ $t['id'] }}">বিস্তারিত দেখুন</a>
                            </p>
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    </div>
</section>

@if ($calendar)
<section class="cal" id="calendar" aria-labelledby="cal-title">
    <div class="wrap">
        <header class="sec-head">
            <h2 id="cal-title">ইভেন্ট ক্যালেন্ডার</h2>
            <p>একটা তারিখে চাপ দিন: সেদিন কোথায় কী আছে, আর পরের তারিখগুলোতে কটা ইভেন্ট।</p>
        </header>
        <div class="cal-body">
            <div class="cal-months">
                @foreach ($calendar['months'] as $mi => $month)
                    <div class="cal-month" data-month="{{ $month['key'] }}" @if ($month['key'] !== $calendar['selected_month']) hidden @endif>
                        <div class="cal-nav">
                            <button class="cal-step" type="button" data-step="-1" aria-label="আগের মাস" @if ($mi === 0) disabled @endif>‹</button>
                            <h3>{{ $month['label'] }}</h3>
                            <button class="cal-step" type="button" data-step="1" aria-label="পরের মাস" @if ($mi === count($calendar['months']) - 1) disabled @endif>›</button>
                        </div>
                        <div class="cal-grid">
                            @foreach ($calendar['week_head'] as $wd)
                                <span class="cal-wd" aria-hidden="true">{{ $wd }}</span>
                            @endforeach
                            @foreach ($month['cells'] as $cell)
                                @if ($cell === null)
                                    <span class="cal-cell cal-cell--blank" aria-hidden="true"></span>
                                @elseif ($cell['count'] > 0)
                                    <button class="cal-cell cal-cell--has{{ $cell['is_today'] ? ' is-today' : '' }}{{ $cell['key'] === $calendar['selected'] ? ' is-on' : '' }}"
                                            type="button" data-day="{{ $cell['key'] }}" aria-label="{{ $cell['label'] }}"
                                            aria-pressed="{{ $cell['key'] === $calendar['selected'] ? 'true' : 'false' }}">
                                        <span class="cal-n">{{ $cell['day'] }}</span>
                                        <span class="cal-c">{{ $cell['count_label'] }}</span>
                                    </button>
                                @else
                                    <span class="cal-cell{{ $cell['is_today'] ? ' is-today' : '' }}{{ $cell['is_past'] ? ' is-past' : '' }}" aria-label="{{ $cell['label'] }}">
                                        <span class="cal-n">{{ $cell['day'] }}</span>
                                    </span>
                                @endif
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>

            <div class="cal-panels" aria-live="polite">
                @foreach ($calendar['panels'] as $panel)
                    <section class="cal-panel" data-panel="{{ $panel['key'] }}" aria-label="{{ $panel['label'] }}" @if ($panel['key'] !== $calendar['selected']) hidden @endif>
                        <h3>{{ $panel['label'] }}</h3>
                        <p class="cal-panel-count">{{ $panel['count_label'] }}</p>
                        <ul class="cal-events">
                            @foreach ($panel['events'] as $t)
                                <li>
                                    <a href="#{{ $t['id'] }}">{{ $t['title'] }}</a>
                                    <span>{{ $t['time_text'] }}, {{ $t['venue'] }}</span>
                                    <span class="badge badge--{{ $t['state_class'] }}">{{ $t['state_label'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                        @if (count($panel['next']) > 0)
                            <h4>পরের তারিখগুলো</h4>
                            <ul class="cal-next">
                                @foreach ($panel['next'] as $n)
                                    <li><button type="button" data-day="{{ $n['key'] }}">{{ $n['label'] }} <span>{{ $n['count_label'] }}</span></button></li>
                                @endforeach
                            </ul>
                        @endif
                    </section>
                @endforeach
            </div>
        </div>
    </div>
</section>
@endif

<main id="events" class="events" tabindex="-1">
    <div class="wrap">
        <header class="sec-head">
            <h2>সব ইভেন্ট</h2>
            @if ($tickets_total > 0)
                <p>সবচেয়ে কাছের তারিখ আগে। {{ \App\Modules\Marketplace\Support\Bangla::count($tickets_total) }} ইভেন্ট।</p>
            @endif
        </header>

        @if ($tickets_total > 0)
            <div class="grid">
                @foreach ($tickets as $ti => $t)
                    @include('marketplace.partials.card', ['t' => $t, 'lead' => $ti === 0])
                @endforeach
            </div>
        @else
            <div class="empty">
                <h3>এখনো কোনো ইভেন্ট প্রকাশিত হয়নি</h3>
                <p>আয়োজকেরা নতুন ইভেন্ট প্রকাশ করলেই এখানে আর ক্যালেন্ডারে দেখা যাবে, সঙ্গে দাম আর টিকিট আছে কি না।</p>
            </div>
        @endif

        @if ($has_more)
            <p class="more">আরও ইভেন্ট আছে। পুরো তালিকার পাতা আসছে শীঘ্রই।</p>
        @endif
    </div>
</main>

<section class="org" id="organizer" aria-labelledby="org-title">
    <div class="wrap org-grid">
        <div class="org-copy">
            <h2 id="org-title">ইভেন্ট আয়োজক হোন</h2>
            <p class="org-lede">টিকিট বিক্রি থেকে গেটে ঢোকা পর্যন্ত, সব এক জায়গায়।</p>

            <h3>কেন Tickabo</h3>
            <ul class="org-why">
                <li>ক্রেতা তারিখ ধরে ইভেন্ট খোঁজেন, আর এক চাপে নিজের Google বা Apple ক্যালেন্ডারে রাখেন, সঙ্গে টিকিট কেনার লিংক। পরে ফিরে এসে কেনেন।</li>
                <li>টিকিট আছে কি না, সব সময় আসল হিসাব দেখায়। বিক্রি শেষ হলে সঙ্গে সঙ্গে "সব টিকিট শেষ"।</li>
            </ul>

            <h3>যা যা পাবেন</h3>
            <dl class="org-list">
                <div><dt>ইন্টারনেট ছাড়াও গেট চলে</dt><dd>নেট না থাকলেও স্টাফের ফোনে টিকিট স্ক্যান হয়; নেট ফিরলে সব মিলিয়ে নেয়।</dd></div>
                <div><dt>এক কোডে গেট স্টাফ</dt><dd>গেট কোড দিলেই স্টাফের ফোন সেই গেটের জন্য তৈরি। আলাদা সেটআপ লাগে না।</dd></div>
                <div><dt>এক টিকিটে একবার প্রবেশ</dt><dd>প্রতিটি QR একবারই ঢোকায়। দ্বিতীয় স্ক্যান আটকায়, তালিকায় থেকে যায়।</dd></div>
                <div><dt>টিকিট সরাসরি ক্রেতার কাছে</dt><dd>কেনার পর ইমেইলে আর অ্যাকাউন্টের পাতায় QR টিকিট।</dd></div>
                <div><dt>বিনা মূল্যের টিকিটও</dt><dd>ফ্রি টিকিট একই নিয়মে স্ক্যান আর হিসাব হয়।</dd></div>
                <div><dt>কে কী করল, সব লেখা থাকে</dt><dd>অনুমোদন, বদল, রিফান্ড: পুরো ইতিহাস আপনার পাতায়।</dd></div>
            </dl>
        </div>

        <form class="org-form" aria-labelledby="signup-title">
            <h3 id="signup-title">সাইন আপ</h3>
            <p class="org-form-lede">সাইন আপের পর অ্যাকাউন্ট অনুমোদন হলে ইভেন্ট খোলা, টিকিটের ধরন, গেট কোডসহ সব কাজের পাতা খুলবে।</p>
            <label>আপনার নাম<input name="name" autocomplete="name"></label>
            <label>আয়োজক বা প্রতিষ্ঠানের নাম<input name="organization" autocomplete="organization"></label>
            <label>মোবাইল নম্বর<input name="phone" type="tel" inputmode="tel" autocomplete="tel"></label>
            <label>ইমেইল<input name="email" type="email" autocomplete="email"></label>
            <button class="btn btn--primary" type="submit" disabled aria-describedby="signup-note">সাইন আপ করুন</button>
            <p class="org-note" id="signup-note">নমুনা পাতা: সাইন আপ এখনো চালু হয়নি। মালিকের অনুমোদনের পর চালু হবে।</p>
        </form>
    </div>
</section>
@endsection
