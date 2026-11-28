{{--
    Phase 4: the one shared theme for Tickabo's HTML emails. Used by mail.tickets-issued and mail.password-reset
    through @extends('mail.layout'); the two text templates do not use it.

    Sections: `title` (the <title>), `head` (optional extra <head> lines), `content` (the email body).

    Theme: light-grey page (#f4f4f5), one centred 560px white card with a hairline border (#e4e4e7) and rounded
    corners (8px), near-black text (#18181b), a text-only "Tickabo" wordmark above a hairline, one plain-text footer
    line under the card. A call-to-action button is a link styled inline, black on white text:
    display:inline-block;padding:12px 20px;background:#18181b;color:#ffffff;text-decoration:none;border-radius:6px;

    Rules: inline styles only. No <style> block, no CSS file, no web font, no image, no remote content of any kind,
    no tracking pixel. The header is text, so the email reads the same with images off.

    Width: side padding is kept small (body 8px + card 20px) because the ticket email's QR image is a fixed 264px
    wide and sits inside a ticket card with its own 16px padding. Widening these paddings pushes the QR out of its
    card on narrow phones.
--}}<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
@yield('head')
<title>@yield('title')</title>
</head>
<body style="margin:0;padding:24px 8px;background:#f4f4f5;color:#18181b;font-family:Arial,Helvetica,sans-serif;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e4e4e7;border-radius:8px;border-collapse:separate;">
<tr><td style="padding:18px 20px;border-bottom:1px solid #e4e4e7;font-size:18px;line-height:1.2;font-weight:bold;color:#18181b;">Tickabo</td></tr>
<tr><td style="padding:28px 20px;font-size:15px;line-height:1.5;color:#18181b;">
@yield('content')
</td></tr>
</table>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;margin:0 auto;">
<tr><td style="padding:16px 20px 0;font-size:12px;line-height:1.5;color:#71717a;text-align:center;">Tickabo — tickabo.replypilotai.shop</td></tr>
</table>
</body>
</html>
