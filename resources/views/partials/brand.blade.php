{{-- Brief E §2: the same brand mark as the home page header, on every page (logo, name, tagline, page name).
     Brief N item 2: on a control-panel page the logo goes to THAT account's dashboard home
     ($homeHref: /admin, /organizer, /scanner or /account), never the public website — from any
     panel page. Public pages pass nothing and keep "/" ($asLink false renders no link at all). --}}
@if ($asLink ?? true)
<a class="tk-brand brand" href="{{ $homeHref ?? '/' }}" aria-label="Tickabo home"@if (($brandId ?? '') !== '') id="{{ $brandId }}"@endif>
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
