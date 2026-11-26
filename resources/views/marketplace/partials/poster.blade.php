{{-- Typographic event cover built from the event's own data (no photo field exists yet; see OD-033). --}}
<div class="poster poster--{{ $t['poster'] }}{{ $t['state'] === 'sold_out' ? ' poster--used' : '' }}" aria-hidden="true">
    <span class="poster-date"><span class="poster-day">{{ $t['day'] }}</span><span class="poster-month">{{ $t['month'] }}</span></span>
    <span class="poster-title">{{ $t['title'] }}</span>
    <span class="poster-foil"></span>
</div>
