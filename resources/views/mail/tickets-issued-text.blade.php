Your tickets for {!! $eventTitle !!} are confirmed. Order {!! $orderCode !!}.

The QR codes are in the HTML version of this email and in your Tickabo account.
Each QR admits one person, once. Don't share it.
@if (! empty($hasPdf))
The same tickets are attached as a PDF, one page per ticket.
@endif

@foreach ($tickets as $ticket)
{!! $eventTitle !!}
@if ($venue !== '')
{!! $venue !!}
@endif
@if ($startsAt !== '')
{!! $startsAt !!}
@endif
{!! $ticket['ticket_type'] !!}
Ticket {!! $ticket['code'] !!}
View in your account: {!! $ticket['url'] !!}

@endforeach
