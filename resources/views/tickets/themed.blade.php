{{--
  OD-031 (Task 15): one ticket in its event's theme. Self-contained (inline styles, tables, embedded images)
  so the account view and the ticket email (Task 10) render the same thing.
  Rules: the QR sits on its own white box with a 4-module quiet zone and is never covered or recoloured;
  every ticket detail is on white with fixed dark text; theme colours only fill bands, stubs, borders and rules.
--}}
@php
    $t = $theme;
    $layout = $t['layout'];
    $border = $layout === 'frame' ? '6px solid '.$t['primary'] : '1px solid #E5E7EB';
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ $ticket['event_title'] }} · {{ $ticket['code'] }}</title>
</head>
<body style="margin:0;padding:16px;background:#F3F4F6;font-family:Arial,Helvetica,sans-serif;color:#111827;">
<table role="presentation" data-theme="{{ $t['key'] }}" data-layout="{{ $layout }}" cellpadding="0" cellspacing="0" width="100%" style="max-width:600px;margin:0 auto;background:#FFFFFF;border:{{ $border }};border-radius:12px;border-collapse:separate;overflow:hidden;">
    @if ($banner)
    <tr><td colspan="2" style="padding:0;"><img src="{{ $banner }}" alt="" width="600" style="display:block;width:100%;max-height:180px;object-fit:cover;border:0;"></td></tr>
    @endif
    @if ($layout === 'minimal')
    <tr><td colspan="2" style="height:6px;background:{{ $t['accent'] }};font-size:0;line-height:0;">&nbsp;</td></tr>
    @elseif ($layout === 'band')
    <tr><td colspan="2" style="background:{{ $t['primary'] }};color:{{ $t['on_primary'] }};padding:18px 20px;">
        <div style="font-size:12px;letter-spacing:1px;text-transform:uppercase;">Ticket</div>
        <div style="font-size:22px;font-weight:bold;line-height:1.25;">{{ $ticket['event_title'] }}</div>
    </td></tr>
    <tr><td colspan="2" style="height:4px;background:{{ $t['accent'] }};font-size:0;line-height:0;">&nbsp;</td></tr>
    @endif
    <tr>
        @if ($layout === 'stub')
        <td width="88" valign="middle" style="width:88px;background:{{ $t['primary'] }};color:{{ $t['on_primary'] }};padding:16px 8px;text-align:center;border-right:3px dashed {{ $t['accent'] }};">
            <div style="font-size:12px;text-transform:uppercase;letter-spacing:1px;">Admit</div>
            <div style="font-size:28px;font-weight:bold;line-height:1.1;">1</div>
            <div style="font-size:11px;word-break:break-word;">{{ $ticket['ticket_type'] }}</div>
        </td>
        @endif
        <td valign="top" style="padding:20px;background:#FFFFFF;color:#111827;">
            @if ($layout !== 'band')
            <div style="font-size:22px;font-weight:bold;line-height:1.25;margin-bottom:8px;color:#111827;">{{ $ticket['event_title'] }}</div>
            @endif
            @if ($ticket['notice'])
            <div style="margin:8px 0 12px;padding:10px 12px;background:#FEF3C7;color:#78350F;border-radius:6px;font-weight:bold;">{{ $ticket['notice'] }}</div>
            @endif
            <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="font-size:14px;color:#111827;">
                <tr><td style="padding:4px 0;color:#4B5563;width:110px;">When</td><td style="padding:4px 0;font-weight:bold;">{{ $ticket['starts_at'] }}</td></tr>
                @if ($ticket['venue'])<tr><td style="padding:4px 0;color:#4B5563;">Where</td><td style="padding:4px 0;font-weight:bold;">{{ $ticket['venue'] }}</td></tr>@endif
                <tr><td style="padding:4px 0;color:#4B5563;">Ticket</td><td style="padding:4px 0;font-weight:bold;">{{ $ticket['ticket_type'] }}</td></tr>
                <tr><td style="padding:4px 0;color:#4B5563;">Price</td><td style="padding:4px 0;font-weight:bold;">{{ $ticket['price'] }}</td></tr>
                <tr><td style="padding:4px 0;color:#4B5563;">Holder</td><td style="padding:4px 0;font-weight:bold;">{{ $ticket['holder'] }}</td></tr>
                <tr><td style="padding:4px 0;color:#4B5563;">Ticket code</td><td style="padding:4px 0;font-weight:bold;font-family:'Courier New',monospace;">{{ $ticket['code'] }}</td></tr>
                <tr><td style="padding:4px 0;color:#4B5563;">Order</td><td style="padding:4px 0;font-family:'Courier New',monospace;">{{ $ticket['order_code'] }}</td></tr>
                <tr><td style="padding:4px 0;color:#4B5563;">Event</td><td style="padding:4px 0;font-family:'Courier New',monospace;">{{ $ticket['event_code'] }}</td></tr>
            </table>
            @if ($qr)
            <table role="presentation" cellpadding="0" cellspacing="0" style="margin:18px auto 4px;">
                <tr><td style="background:#FFFFFF;padding:0;border:1px solid #E5E7EB;">{!! $qr['markup'] !!}</td></tr>
            </table>
            <div style="text-align:center;font-size:12px;color:#4B5563;">Show this QR at the gate. Do not share it.</div>
            @endif
        </td>
    </tr>
    <tr><td colspan="2" style="padding:10px 20px;background:#F9FAFB;color:#4B5563;font-size:11px;border-top:1px solid #E5E7EB;">
        {{ $t['name'] }} theme · Valid once. Screenshots work, but whoever shows it first gets in.
    </td></tr>
</table>
</body>
</html>
