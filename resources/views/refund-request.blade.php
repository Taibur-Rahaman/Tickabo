<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Request a refund</title>
    {{-- Task 26. Non-secret runtime config only. This page creates a refund REQUEST (Pending) — it does
         not refund anything; the organizer still executes refunds through the existing flow. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    <link rel="stylesheet" href="/refund-assets/refund-request.css">
    <script src="/refund-assets/refund-request.js" defer></script>
    @include('partials.theme')
</head>
<body>
<header class="bar">@include('partials.brand', ['page' => ''])</header>
<main>
    <section id="view-form">
        <h2>Request a refund</h2>
        <p class="muted">Tell us about your order. We record your request as Pending and the organizer reviews it — the money is returned by hand, the same way you paid.</p>
        <form id="refundForm" class="stack" autocomplete="on">
            <label>Order code
                <input id="fOrder" class="input" type="text" placeholder="OR-XXXXXXXXXX" aria-label="Order code" required>
            </label>
            <label>Your name
                <input id="fName" class="input" type="text" aria-label="Your name" required>
            </label>
            <label>Mobile (bKash number)
                <input id="fMobile" class="input" type="tel" placeholder="01712345678" aria-label="Mobile" required>
            </label>
            <label>Event
                <input id="fEvent" class="input" type="text" placeholder="Event name or EV-XXXXXX code" aria-label="Event" required>
            </label>
            <label>Ticket price (৳)
                <input id="fPrice" class="input" type="text" placeholder="2500" aria-label="Ticket price" required>
            </label>
            <label>bKash transaction ID
                <input id="fTrxid" class="input" type="text" placeholder="As shown in your bKash receipt" aria-label="bKash transaction ID" required>
            </label>
            <label>Reason
                <textarea id="fReason" class="input" rows="3" aria-label="Reason" required></textarea>
            </label>
            <button class="btn primary" type="submit">Send refund request</button>
        </form>
        <div id="banner" class="banner" hidden></div>
    </section>
    <section id="view-done" hidden>
        <h2>Refund request</h2>
        <p id="doneText"></p>
        <p class="muted small">Keep your order code safe — the organizer may ask for it when returning the money.</p>
    </section>
</main>
</body>
</html>
