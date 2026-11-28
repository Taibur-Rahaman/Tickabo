@extends('mail.layout')
@section('title', 'Your tickets')
@section('head')
<meta name="referrer" content="no-referrer">
@endsection
@section('content')
    <p style="margin-top:0;">Your tickets for <strong>{{ $eventTitle }}</strong> are confirmed. Order {{ $orderCode }}.</p>
    <p>Show the QR code at the gate. Each QR admits one person, once. Don't share it: whoever scans first gets in.</p>
    @if (! empty($hasPdf))<p>The same tickets are attached as a PDF, one page per ticket, for printing or offline use.</p>@endif

    @foreach ($tickets as $ticket)
    <div style="border:1px solid #e4e4e7;border-radius:8px;padding:16px;margin:16px 0;">
        <p style="margin:0 0 4px 0;font-size:17px;"><strong>{{ $eventTitle }}</strong></p>
        @if ($venue !== '')<p style="margin:0;">{{ $venue }}</p>@endif
        @if ($startsAt !== '')<p style="margin:0;">{{ $startsAt }}</p>@endif
        <p style="margin:8px 0 0 0;">{{ $ticket['ticket_type'] }}</p>
        <p style="margin:0;">Ticket {{ $ticket['code'] }}</p>
        <p style="margin:12px 0;text-align:center;">
            <img src="{{ $message->embedData($ticket['qr_png'], $ticket['code'].'.png', 'image/png') }}" alt="QR code for ticket {{ $ticket['code'] }}" width="264" height="264" style="display:inline-block;width:264px;height:264px;">
        </p>
        <p style="margin:0;"><a href="{{ $ticket['url'] }}" rel="noreferrer">{{ empty($guest) ? 'View this ticket in your account' : 'Find this order again with your order code and this email address' }}</a></p>
    </div>
    @endforeach

    <p style="margin-bottom:0;color:#555555;font-size:13px;">@if (empty($guest))If this email doesn't arrive or the QR won't show, sign in to your Tickabo account: your tickets are always there.@else You bought these tickets without an account, so keep this email. To get them again, open the link above and enter order code {{ $orderCode }} with this email address.@endif</p>
@endsection
