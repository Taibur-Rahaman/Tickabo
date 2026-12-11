{{-- Item 30 (§N10): the card's preview area shows the event's own header artwork when one was
     uploaded (OD-046, events.artwork_header_path), else the date block as before. No placeholder
     is invented for an event without artwork; the date stays visible in the card body either way. --}}
@if (! empty($t['artwork']['header'] ?? null))
    <div class="card-poster">
        <img src="{{ $t['artwork']['header'] }}" alt="" loading="lazy">
    </div>
@else
<div class="datebox{{ $t['state'] === 'sold_out' ? ' datebox--used' : '' }}" aria-hidden="true">
    <span class="datebox-wd">{{ $t['weekday'] }}</span>
    <span class="datebox-day">{{ $t['day'] }}</span>
    <span class="datebox-month">{{ $t['month'] }}</span>
    <span class="datebox-time">{{ $t['time_text'] }}</span>
</div>
@endif
