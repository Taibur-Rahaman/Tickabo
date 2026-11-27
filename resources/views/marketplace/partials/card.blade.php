{{-- One event card (21st.dev look: white surface, hairline border, restrained hover). Samples carry a label and no purchase link. --}}
<article class="card{{ $t['state'] === 'sold_out' ? ' card--used' : '' }}{{ $lead ? ' card--lead' : '' }}" id="{{ $t['id'] }}" aria-labelledby="{{ $t['id'] }}-title">
    @include('marketplace.partials.poster', ['t' => $t])
    <div class="card-body">
        <div class="card-pills">
            <p class="pill pill--{{ $t['state_class'] }}">{{ $t['state_label'] }}</p>
            @if ($t['sample'])
                <p class="pill pill--sample">{{ \App\Modules\Marketplace\Demo\DemoEvents::LABEL }}</p>
            @endif
        </div>
        <h3 class="card-title" id="{{ $t['id'] }}-title">{{ $t['title'] }}</h3>
        <p class="card-venue">{{ $t['venue'] }}</p>
        <p class="card-when"><time datetime="{{ $t['datetime'] }}">{{ $t['date_text'] }}, {{ $t['time_text'] }}</time></p>
        @if ($t['price_text'])
            <p class="price">{{ $t['price_text'] }}</p>
        @endif
        <div class="card-actions">
            @if ($t['buy_url'] && $t['buyable'])
                <a class="btn btn--buy" href="{{ $t['buy_url'] }}">টিকিট কিনুন</a>
            @else
                <span class="btn btn--buy" aria-disabled="true">{{ $t['sample'] ? 'টিকিট কিনুন (নমুনা)' : $t['state_label'] }}</span>
            @endif
            <details class="addcal">
                <summary class="btn btn--line">ক্যালেন্ডারে রাখুন</summary>
                <div class="addcal-menu">
                    <a href="{{ $t['gcal_url'] }}" target="_blank" rel="noopener">Google Calendar</a>
                    @if ($t['ics_url'])
                        <a href="{{ $t['ics_url'] }}" download>Apple Calendar (.ics)</a>
                    @endif
                    <p>টিকিট কেনার লিংকসহ যোগ হবে।</p>
                </div>
            </details>
        </div>
    </div>
</article>
