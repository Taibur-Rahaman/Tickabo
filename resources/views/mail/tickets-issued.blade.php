@extends('mail.layout')
@section('title', 'Your tickets')
@section('head')
<meta name="referrer" content="no-referrer">
@endsection
@section('content')
    {{-- Brief J: a short confirmation and a ticket summary. The tickets themselves are the attached PDF files;
         nothing has to be opened, looked up or verified to get them. --}}
    <p style="margin-top:0;">Your tickets for <strong>{{ $eventTitle }}</strong> are confirmed. Order {{ $orderCode }}.</p>
    @if (! empty($hasPdf))
    @php($attachedLine = ! empty($zipped) ? 'Your '.count($tickets).' tickets are attached as one ZIP file holding each ticket\'s PDF.' : (count($tickets) === 1 ? 'Your ticket is attached as a PDF.' : 'Each ticket is attached as its own PDF.'))
    <p>{{ $attachedLine }} Print it or keep it on your phone, and show the QR code at the gate.</p>
    @else
    <p>Show the QR code below at the gate.</p>
    @endif
    <p>Each QR admits one person, once. Don't share it: whoever scans first gets in.</p>

    <div style="border:1px solid #e4e4e7;border-radius:8px;padding:16px;margin:16px 0;">
        <p style="margin:0 0 4px 0;font-size:17px;"><strong>{{ $eventTitle }}</strong></p>
        @if ($venue !== '')<p style="margin:0;">{{ $venue }}</p>@endif
        @if ($startsAt !== '')<p style="margin:0;">{{ $startsAt }}</p>@endif
        @foreach ($tickets as $ticket)
        <p style="margin:8px 0 0 0;">Ticket {{ $ticket['code'] }} · {{ $ticket['ticket_type'] }}</p>
        @if (empty($hasPdf))
        <p style="margin:12px 0;text-align:center;">
            <img src="{{ $message->embedData($ticket['qr_png'], $ticket['code'].'.png', 'image/png') }}" alt="QR code for ticket {{ $ticket['code'] }}" width="264" height="264" style="display:inline-block;width:264px;height:264px;">
        </p>
        @endif
        @endforeach
    </div>

    <p style="margin-bottom:0;color:#555555;font-size:13px;">{{ empty($guest) ? 'Your tickets are also under My tickets in your Tickabo account.' : 'Keep this email: it holds your tickets.' }}</p>
@endsection
