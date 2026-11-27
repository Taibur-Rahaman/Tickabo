{{-- v3 date block: the card's "preview" area is the date itself, set in type (events have no poster field; OD-033). --}}
<div class="datebox{{ $t['state'] === 'sold_out' ? ' datebox--used' : '' }}" aria-hidden="true">
    <span class="datebox-wd">{{ $t['weekday'] }}</span>
    <span class="datebox-day">{{ $t['day'] }}</span>
    <span class="datebox-month">{{ $t['month'] }}</span>
    <span class="datebox-time">{{ $t['time_text'] }}</span>
</div>
