{{-- Brief E §2: the same brand mark as the home page header, on every page (logo, name, tagline, page name).
     The logo is the Home link: it always goes back to the public site ($asLink false: the scanner, which shows
     nothing but its sign-in before sign-in). --}}
@if ($asLink ?? true)
<a class="tk-brand brand" href="/" aria-label="Tickabo home"@if (($brandId ?? '') !== '') id="{{ $brandId }}"@endif>
@else
<span class="tk-brand brand">
@endif
    <span class="tk-brand__mark" aria-hidden="true"></span>
    <span class="tk-brand__text"><b>Tickabo</b><small>Discover. Book. Experience.</small></span>
@if ($asLink ?? true)
</a>
@else
</span>
@endif
@if (($page ?? '') !== '')
    <span class="tk-brand__page">{{ $page }}</span>
@endif
