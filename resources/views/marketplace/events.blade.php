{{-- No script on this page; the bar's calendar and organizer links point back at the home page. --}}
@extends('marketplace.layout', ['noScript' => true, 'homeUrl' => '/'])

@section('title', __('public.list_title'))

@section('content')
{{-- P1: the full list. The home page's own cards, a search box, one date filter, a pager. --}}
<main id="events" class="events list" tabindex="-1">
    <div class="wrap">
        <header class="list-head">
            <h1>{{ __('public.list_heading') }}</h1>
            @if ($total > 0)
                <p class="list-count">{{ __('public.list_count', ['count' => \App\Modules\Marketplace\Support\Display::count($total)]) }}</p>
            @endif
        </header>

        <form class="find" method="get" action="{{ route('events.page') }}" role="search" aria-label="{{ __('public.list_search_label') }}">
            <label class="find-q">{{ __('public.list_search_field') }}
                <input type="search" name="q" value="{{ $q }}" maxlength="100" autocomplete="off">
            </label>
            <label>{{ __('public.list_date') }}
                <input type="date" name="date" value="{{ $date }}">
            </label>
            <button class="btn btn--ink" type="submit">{{ __('public.list_search') }}</button>
            @if ($filtered)
                <a class="find-reset" href="{{ route('events.page') }}">{{ __('public.list_all') }}</a>
            @endif
        </form>

        @if (count($tickets) > 0)
            <div class="grid">
                @foreach ($tickets as $t)
                    @include('marketplace.partials.card', ['t' => $t, 'lead' => false])
                @endforeach
            </div>

            @if ($pager->hasPages())
                <nav class="pager" aria-label="{{ __('public.list_pager_label') }}">
                    @if ($pager->onFirstPage())
                        <span aria-disabled="true">{{ __('public.list_prev') }}</span>
                    @else
                        <a href="{{ $pager->previousPageUrl() }}" rel="prev">{{ __('public.list_prev') }}</a>
                    @endif
                    <p>{{ __('public.list_page', ['page' => \App\Modules\Marketplace\Support\Display::digits($pager->currentPage()), 'last' => \App\Modules\Marketplace\Support\Display::digits($pager->lastPage())]) }}</p>
                    @if ($pager->hasMorePages())
                        <a href="{{ $pager->nextPageUrl() }}" rel="next">{{ __('public.list_next') }}</a>
                    @else
                        <span aria-disabled="true">{{ __('public.list_next') }}</span>
                    @endif
                </nav>
            @endif
        @else
            <p class="list-none">{{ $filtered ? __('public.list_none_filtered') : __('public.list_none') }}</p>
        @endif
    </div>
</main>
@endsection
