{{--
  OD-031 (Task 15) + OD-042: one ticket, as an HTML document.

  Brief I — ONE renderer. This view used to BE the ticket: an HTML table that laid the ticket out a second
  time, next to the hand-drawn PDF, and the two never matched (fonts, corners, stub, fields, footer). It is
  now only the document around the ticket. The ticket itself is $svg: the page composed by
  TicketPageComposer (the one template) and painted by TicketPageSvg from the SAME drawing the PDF is
  painted from — same data, same fields, same fonts, same line breaks. The viewBox is the sheet (A4 / Legal /
  A3) in points, so what shows here is the PDF page at its true proportions, at whatever width it is given.

  Do not add ticket content to this file. Anything that belongs on a ticket belongs in the composer, where
  the preview, the on-screen ticket and the PDF all get it at once.

  Self-contained: no scripts, no external files; the page's images are embedded. FINAL A4 SPEC: the ticket is
  never shrunk to fit (no transform / zoom here) — the composer fits the inside of the ticket to the sheet.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ $title }} · {{ $code }}</title>
{{-- True paper size (OD-042, owner rule 2026-11-28): the page IS the sheet. Printing this document prints
     the sheet edge to edge — the 10 mm margins are inside the page drawing, exactly as in the PDF. --}}
<style>
@page { size: {{ $sheet }}; margin: 0; }
html, body { margin: 0; padding: 0; }
@media print {
  html, body { width: 100%; height: 100%; overflow: hidden; }
  svg { page-break-inside: avoid; break-inside: avoid; }
}
</style>
</head>
<body data-theme="{{ $theme['key'] ?? '' }}" data-layout="{{ $theme['layout'] ?? '' }}" data-class="{{ $class }}" data-paper="{{ $paper }}" style="margin:0;padding:0;background:{{ $pageBg }};">
{!! $svg !!}
</body>
</html>
