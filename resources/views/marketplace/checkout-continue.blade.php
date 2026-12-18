@extends('marketplace.layout')

@section('body_class', 'page-checkout')
@section('title', $title)

@push('head')
    <link rel="stylesheet" href="/marketplace-assets/guest.css?v={{ $assetVersion }}">
@endpush

{{-- Brief K: no-JS checkout hand-over. The order exists; this plain link (never a form redirect)
     takes the buyer to the payment gateway. --}}
@section('content')
<main id="main" class="co" tabindex="-1">
    <div class="wrap">
        <section class="co-panel">
            <h1>অর্ডার তৈরি হয়েছে</h1>
            <p class="co-lede">পেমেন্ট নিশ্চিত হলেই টিকিটের PDF ইমেইলে যাবে, আর এই ব্রাউজারেই নামানো যাবে।</p>
            <p class="co-code">অর্ডার কোড <strong>{{ $code }}</strong></p>
            <p class="co-actions">
                <a class="btn btn--primary" href="{{ $payUrl }}">এখনই পেমেন্টে যান</a>
                <a class="btn btn--quiet" href="{{ $lookupUrl }}">টিকিট খুঁজুন</a>
            </p>
        </section>
    </div>
</main>
@endsection
