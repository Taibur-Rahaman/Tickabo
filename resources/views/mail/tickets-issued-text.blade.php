Your tickets for {!! $eventTitle !!} are confirmed. Order {!! $orderCode !!}.

{!! empty($guest) ? 'The QR codes are in the HTML version of this email and in your Tickabo account.' : 'The QR codes are in the HTML version of this email. You bought without an account: to get the tickets again, use your order code and this email address on the lookup page below.' !!}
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
{!! empty($guest) ? 'View in your account' : 'Find this order again' !!}: {!! $ticket['url'] !!}

@endforeach
