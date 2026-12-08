{{-- OD-046: the design's promo card. Image = the site's own promo image (an admin's upload at
     /admin/homepage, else the built-in picture) — never a featured event's banner. Each image has
     one owner: the subscribe box belongs to the site, an event's banner belongs to that event.
     The button takes the visitor to the real newsletter form in the footer. Texts are admin-editable. --}}
<div class="promo-card">
    <div class="p-img"><img src="{{ $site_artwork['promo'] }}" alt="" loading="lazy" data-art-slot="promo"></div>
    <div>
        <h3>{{ $t['promo.title_1'] ?? '' }}@if (($t['promo.title_2'] ?? '') !== '')<br>{{ $t['promo.title_2'] }}@endif</h3>
        @if (($t['promo.text'] ?? '') !== '')<p>{{ $t['promo.text'] }}</p>@endif
        <a class="btn btn-purple" href="#newsletter" data-focus-newsletter>
            <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 1 0-12 0c0 7-3 8-3 8h18s-3-1-3-8"/><path d="M10.3 21a2 2 0 0 0 3.4 0"/></svg>
            <span>{{ $t['promo.button'] ?? '' }}</span>
        </a>
    </div>
</div>
