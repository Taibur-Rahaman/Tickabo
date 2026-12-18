@extends('marketplace.layout')

@section('content')
{{-- HERO (21st.dev look): white, centred, one pill, a short bold headline, a subline, search + black CTA.
     The four rows rise once on load (MotionSites timing); nothing else on the page moves by itself. --}}
<section class="hero" aria-labelledby="hero-title">
    <p class="pill pill--hero rise" style="--i: 0">
        @if ($on_sale_now)
            <span class="dot" aria-hidden="true"></span>{{ __('public.demo_on_sale') }}
        @else
            {{ __('public.demo_by_date') }}
        @endif
    </p>
    <h1 id="hero-title" class="rise" style="--i: 1">{{ __('public.demo_h1_1') }}<br>{{ __('public.demo_h1_2') }}</h1>
    <p class="hero-sub rise" style="--i: 2">{{ __('public.demo_sub') }}</p>
    <form class="hero-search rise" style="--i: 3" action="/" method="get" role="search">
        @if (! empty($demo))<input type="hidden" name="preview" value="demo">@endif
        <label class="visually-hidden" for="hero-q">{{ __('public.demo_search_label') }}</label>
        <input id="hero-q" name="q" type="search" value="{{ $q }}" placeholder="{{ __('public.demo_search_placeholder') }}" autocomplete="off">
        <button class="btn btn--black" type="submit">{{ __('public.demo_search_button') }}</button>
    </form>
</section>

{{-- Proof strip, 21st.dev style, real number only: published upcoming events from the same listing query.
     Omitted entirely when there are none, and while a search is active. --}}
@if ($q === '' && $live_total > 0)
    <section class="proof" aria-label="{{ __('public.demo_proof_label') }}">
        <p>
            @if (! empty($demo))
                {{ __('public.demo_proof_sample', ['count' => \App\Modules\Marketplace\Support\Display::count($live_total)]) }}
            @else
                {{ __('public.demo_proof_live', ['count' => \App\Modules\Marketplace\Support\Display::count($live_total)]) }}
            @endif
        </p>
    </section>
@endif

<main id="events" class="section events" tabindex="-1">
    <div class="wrap">
        <header class="sec-head">
            @if ($q !== '')
                <h2>{{ __('public.demo_search_results', ['q' => $q, 'count' => \App\Modules\Marketplace\Support\Display::count($tickets_total)]) }}</h2>
                <p><a href="{{ $homeUrl }}#events">{{ __('public.demo_see_all') }}</a></p>
            @else
                <h2>{{ __('public.demo_all_events') }}</h2>
                @if ($tickets_total > 0)
                    <p>{{ __('public.demo_soonest_first') }}</p>
                @endif
            @endif
        </header>

        @if ($tickets_total > 0)
            <div class="grid">
                @foreach ($tickets as $ti => $t)
                    @include('marketplace.partials.card', ['t' => $t, 'lead' => $ti === 0])
                @endforeach
            </div>
        @elseif ($q !== '')
            <div class="empty">
                <h3>{{ __('public.demo_none_found') }}</h3>
                <p>{{ __('public.demo_try_other') }} <a href="{{ $homeUrl }}#events">{{ __('public.demo_see_all') }}</a></p>
            </div>
        @else
            <div class="empty">
                <h3>{{ __('public.demo_none_yet') }}</h3>
                <p>{{ __('public.demo_none_yet_text') }}</p>
            </div>
        @endif

        @if ($has_more)
            <p class="more">{{ __('public.demo_more') }} <a href="{{ route('events.page') }}">{{ __('public.demo_full_list') }}</a></p>
        @endif
    </div>
</main>

@if ($calendar)
<section class="section cal" id="calendar" aria-labelledby="cal-title">
    <div class="wrap">
        <header class="sec-head">
            <h2 id="cal-title">{{ __('public.demo_calendar') }}</h2>
            <p>{{ __('public.demo_calendar_text') }}</p>
        </header>
        <div class="cal-body">
            <div class="cal-months">
                @foreach ($calendar['months'] as $mi => $month)
                    <div class="cal-month" data-month="{{ $month['key'] }}" @if ($month['key'] !== $calendar['selected_month']) hidden @endif>
                        <div class="cal-nav">
                            <button class="cal-step" type="button" data-step="-1" aria-label="{{ __('public.demo_prev_month') }}" @if ($mi === 0) disabled @endif>‹</button>
                            <h3>{{ $month['label'] }}</h3>
                            <button class="cal-step" type="button" data-step="1" aria-label="{{ __('public.demo_next_month') }}" @if ($mi === count($calendar['months']) - 1) disabled @endif>›</button>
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
                                    <span class="pill pill--{{ $t['state_class'] }}">{{ $t['state_label'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                        @if (count($panel['next']) > 0)
                            <h4>{{ __('public.demo_next_dates') }}</h4>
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

<section class="section org" id="organizer" aria-labelledby="org-title">
    <div class="wrap org-grid">
        <div class="org-copy">
            <h2 id="org-title">{{ __('public.demo_org_title') }}</h2>
            <p class="org-lede">{{ __('public.demo_org_lede') }}</p>
            {{-- Task 25 (OD-039): the organizer landing page, where sign-up is live. The sample form below is unchanged. --}}
            <p class="org-lede"><a href="/organizers">{{ __('public.demo_org_link') }}</a></p>
            <ul class="org-why">
                <li>{{ __('public.demo_org_why_1') }}</li>
                <li>{{ __('public.demo_org_why_2') }}</li>
            </ul>
            <dl class="org-list">
                <div><dt>{{ __('public.demo_org_1_t') }}</dt><dd>{{ __('public.demo_org_1') }}</dd></div>
                <div><dt>{{ __('public.demo_org_2_t') }}</dt><dd>{{ __('public.demo_org_2') }}</dd></div>
                <div><dt>{{ __('public.demo_org_3_t') }}</dt><dd>{{ __('public.demo_org_3') }}</dd></div>
                <div><dt>{{ __('public.demo_org_4_t') }}</dt><dd>{{ __('public.demo_org_4') }}</dd></div>
                <div><dt>{{ __('public.demo_org_5_t') }}</dt><dd>{{ __('public.demo_org_5') }}</dd></div>
                <div><dt>{{ __('public.demo_org_6_t') }}</dt><dd>{{ __('public.demo_org_6') }}</dd></div>
            </dl>
        </div>

        {{-- Brief K lane 5: this was a disabled preview form (dead UI). Sign-up is live on
             /organizers, so the entry point is a real link there. --}}
        <div class="org-signup" aria-labelledby="signup-title">
            <h3 id="signup-title">{{ __('public.demo_signup_title') }}</h3>
            <p>{{ __('public.demo_signup_text') }}</p>
            <a class="btn btn--black" href="/organizers#signup">{{ __('public.demo_signup_button') }}</a>
        </div>
    </div>
</section>

<section class="section faq" id="faq" aria-labelledby="faq-title">
    <div class="wrap faq-in">
        <h2 id="faq-title">{{ __('public.demo_faq_title') }}</h2>
        <div class="faq-list">
            <details>
                <summary>{{ __('public.demo_faq1_q') }}</summary>
                <p>{{ __('public.demo_faq1_a') }}</p>
            </details>
            <details>
                <summary>{{ __('public.demo_faq2_q') }}</summary>
                <p>{{ __('public.demo_faq2_a') }}</p>
            </details>
            <details>
                <summary>{{ __('public.demo_faq3_q') }}</summary>
                <p>{{ __('public.demo_faq3_a') }}</p>
            </details>
            <details>
                <summary>{{ __('public.demo_faq4_q') }}</summary>
                <p>{{ __('public.demo_faq4_a') }}</p>
            </details>
            <details>
                <summary>{{ __('public.demo_faq5_q') }}</summary>
                <p>{{ __('public.demo_faq5_a') }}</p>
            </details>
        </div>
    </div>
</section>
@endsection
