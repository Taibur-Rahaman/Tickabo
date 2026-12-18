Your tickets for {!! $eventTitle !!} are confirmed. Order {!! $orderCode !!}.

@if (! empty($hasPdf))
{!! ! empty($zipped) ? 'Your tickets are attached as one ZIP file holding each ticket\'s PDF.' : (count($tickets) === 1 ? 'Your ticket is attached as a PDF.' : 'Each ticket is attached as its own PDF.') !!} Show the QR code at the gate.
@else
The QR codes are in the HTML version of this email. Show the QR code at the gate.
@endif
Each QR admits one person, once. Don't share it.

{!! $eventTitle !!}
@if ($venue !== '')
{!! $venue !!}
@endif
@if ($startsAt !== '')
{!! $startsAt !!}
@endif
@foreach ($tickets as $ticket)
Ticket {!! $ticket['code'] !!} - {!! $ticket['ticket_type'] !!}
@endforeach

{!! empty($guest) ? 'Your tickets are also under My tickets in your Tickabo account.' : 'Keep this email: it holds your tickets.' !!}
