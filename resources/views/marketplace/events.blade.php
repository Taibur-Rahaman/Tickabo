{{-- No script on this page; the bar's calendar and organizer links point back at the home page. --}}
@extends('marketplace.layout', ['noScript' => true, 'homeUrl' => '/'])

@section('title', 'সব ইভেন্ট: Tickabo')

@section('content')
{{-- P1: the full list. The home page's own cards, a search box, one date filter, a pager. --}}
<main id="events" class="events list" tabindex="-1">
    <div class="wrap">
        <header class="list-head">
            <h1>সব ইভেন্ট</h1>
            @if ($total > 0)
                <p class="list-count">{{ \App\Modules\Marketplace\Support\Bangla::count($total) }} ইভেন্ট</p>
            @endif
        </header>

        <form class="find" method="get" action="{{ route('events.page') }}" role="search" aria-label="ইভেন্ট খুঁজুন">
            <label class="find-q">ইভেন্ট বা ভেন্যুর নাম
                <input type="search" name="q" value="{{ $q }}" maxlength="100" autocomplete="off">
            </label>
            <label>তারিখ
                <input type="date" name="date" value="{{ $date }}">
            </label>
            <button class="btn btn--ink" type="submit">খুঁজুন</button>
            @if ($filtered)
                <a class="find-reset" href="{{ route('events.page') }}">সব ইভেন্ট দেখুন</a>
            @endif
        </form>

        @if (count($tickets) > 0)
            <div class="grid">
                @foreach ($tickets as $t)
                    @include('marketplace.partials.card', ['t' => $t, 'lead' => false])
                @endforeach
            </div>

            @if ($pager->hasPages())
                <nav class="pager" aria-label="পাতা">
                    @if ($pager->onFirstPage())
                        <span aria-disabled="true">আগের পাতা</span>
                    @else
                        <a href="{{ $pager->previousPageUrl() }}" rel="prev">আগের পাতা</a>
                    @endif
                    <p>পাতা {{ \App\Modules\Marketplace\Support\Bangla::digits($pager->currentPage()) }} / {{ \App\Modules\Marketplace\Support\Bangla::digits($pager->lastPage()) }}</p>
                    @if ($pager->hasMorePages())
                        <a href="{{ $pager->nextPageUrl() }}" rel="next">পরের পাতা</a>
                    @else
                        <span aria-disabled="true">পরের পাতা</span>
                    @endif
                </nav>
            @endif
        @else
            <p class="list-none">{{ $filtered ? 'কোনো ইভেন্ট পাওয়া যায়নি।' : 'এখনো কোনো ইভেন্ট নেই।' }}</p>
        @endif
    </div>
</main>
@endsection
