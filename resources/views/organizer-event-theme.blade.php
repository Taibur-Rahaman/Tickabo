<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Ticket theme</title>
    {{-- Theme-select picker (OD-042, Fix 2). Non-secret runtime config only. --}}
    {{-- All data comes from the authenticated API after sign-in; the page itself holds nothing. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <meta name="tickabo-event" content="{{ $eventId }}">
    {{-- Phase 4: which placement this is — 'organizer' (/organizer/events/{event}/theme) or 'admin'
         (/admin/events/{event}/theme). The script uses that area's theme API only. --}}
    <meta name="tickabo-studio-area" content="{{ $studioArea ?? 'organizer' }}">
    <link rel="stylesheet" href="/history-assets/history.css">
    <link rel="stylesheet" href="/organizer-assets/event-theme.css">
    <script src="/organizer-assets/event-theme.js" defer></script>
</head>
<body>
<header class="bar">
    <div class="brand">Tickabo · {{ ($studioArea ?? 'organizer') === 'admin' ? 'Ticket Design Studio (admin)' : 'Ticket theme' }}</div>
    <div id="who" class="muted small"></div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>

<div id="banner" class="banner" hidden></div>

<main>
    <section id="view-login">
        <h2>Sign-in</h2>
        <p class="muted">@if(($studioArea ?? 'organizer') === 'admin')Admin Ticket Design Studio. Sign in with a Super Admin account, or an admin account holding the ticket-theme grant.@else Sign in to choose this event's ticket theme. Organizers design their own events' tickets here.@endif</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>

    <section id="view-picker" data-panel-part hidden>@if($signedIn)
        <h2>Ticket theme</h2>
        <p class="muted small">Build the ticket in order below — a design is saved per ticket category, so each class of buyer sees its own design.</p>
        <p class="muted small"><a id="backLink" href="/organizer">← Back to the organizer dashboard</a></p>
        <div id="currentTheme" class="card"></div>
        {{-- FINAL A4 TICKET SPEC (owner 2026-11-28 ~09:10 +06, authoritative): the Studio panel is
             11 steps, in this exact order. Steps 3/5/6/7 share one display-options form. --}}
        <h3>1 · Background</h3>
        <p class="muted small">The full-page background — the artwork that covers the whole A4 page behind the ticket. Designer spec (300 DPI): A4 2480×3508, A3 3508×4961, Legal 2550×4200; background artwork is free of text, QR codes, barcodes and info containers. A custom background upload is for admins and moderators; the header upload in step 4 is yours too.</p>
        <div id="backgroundUpload" class="stack"></div>
        <h3>2 · Theme</h3>
        <p class="muted small">Preset themes matched to the background, in our colours — 5 distinct ticket layouts (Purple Stub, Purple Full-Page, Maroon &amp; Gold, Red &amp; Black, White &amp; Red). Each layout is used exactly as designed; only the ticket info is placed in it. Every ticket class (General, VIP, VVIP, Premium, Early Bird) gets its own gradient in the same theme family — the ticket view and the downloaded pass use the same gradient.</p>
        <div id="themeGrid" class="theme-grid"></div>
        <h4>Custom colours</h4>
        <form id="customForm" class="stack">
            <label class="muted small">Primary <input id="customPrimary" class="input" type="text" placeholder="#7C3AED" aria-label="Primary colour" required></label>
            <label class="muted small">Accent <input id="customAccent" class="input" type="text" placeholder="#A855F7" aria-label="Accent colour" required></label>
            <label class="muted small">Layout
                {{-- Only the two layouts that exist (config/ticket_themes.php `layouts`). The list
                     used to offer band / minimal / frame, which the API refuses with a 422. --}}
                <select id="customLayout" class="input" aria-label="Layout">
                    <option value="stub">Stub + ADMIT ONE</option>
                    <option value="banner">Full-page banner</option>
                </select>
            </label>
            <button class="btn primary" type="submit">Save custom theme</button>
        </form>
        <form id="displayForm" class="stack">
        <h3>3 · Glass opacity</h3>
        <p class="muted small">The frosted-glass layer over the background — a translucent fill, so the background shows through. 0 means no glass, 100 means fully white. Default 12 (very low).</p>
            <label class="muted small">Glass opacity (0–100)
                <input id="glassOpacity" class="input" type="number" min="0" max="100" step="1" value="12" aria-label="Glass opacity">
            </label>
        <h3>4 · Header image</h3>
        <p class="muted small">The independent header artwork — for example the Sample Fest header — into the 1400×560 top-band slot. It changes only the header artwork; the ticket layout stays as picked above, and it never duplicates the background. A preset or an upload is stored privately and embedded into the ticket, never linked.</p>
        <div id="headerUpload" class="stack"></div>
        <h3>5 · Crop, fit and positioning</h3>
        <p class="muted small">How the images sit in their slots. Background fit: cover fills the page (crops the edges), contain fits the whole image. Position picks which part of a cropped image stays visible.</p>
            <label class="muted small">Background fit
                <select id="backgroundFit" class="input" aria-label="Background fit">
                    <option value="cover">Cover (fill the page)</option>
                    <option value="contain">Contain (fit the whole image)</option>
                </select>
            </label>
            <label class="muted small">Background position
                <select id="backgroundPosition" class="input" aria-label="Background position">
                    <option value="center">Centre</option>
                    <option value="top">Top</option>
                    <option value="bottom">Bottom</option>
                </select>
            </label>
            <label class="muted small">Header fit
                <select id="displayFit" class="input" aria-label="Header fit">
                    <option value="image">Fit to image</option>
                    <option value="page">Fit to page</option>
                </select>
            </label>
            <label class="muted small">Header position
                <select id="headerPosition" class="input" aria-label="Header position">
                    <option value="center">Centre</option>
                    <option value="top">Top</option>
                </select>
            </label>
        <h3>6 · Text colour</h3>
        <p class="muted small">Body text follows the header automatically so it stays readable on any background; pick White or Black to override it. The contrast guard always flips the colour if it would match the background, so white-on-white and black-on-black can never happen.</p>
            <label class="muted small">Text colour
                <select id="displayTextColor" class="input" aria-label="Text colour">
                    <option value="auto">Auto (follow the header)</option>
                    <option value="white">White</option>
                    <option value="black">Black</option>
                </select>
            </label>
        <p id="resolvedText" class="muted small"></p>
        <h3>7 · Page size</h3>
        <p class="muted small">The page canvas is a true A4 / Legal / A3 page with correct proportions, not an arbitrary size. A4 is the default — the full ticket fits inside one A4 page. Design specs: header 1400×560, footer 1400×100, background A4.</p>
            <label class="muted small">Page size
                <select id="displayPageSize" class="input" aria-label="Page size">
                    <option value="A4">A4</option>
                    <option value="Legal">Legal</option>
                    <option value="A3">A3</option>
                </select>
            </label>
            <button class="btn primary" type="submit">Save display options</button>
        </form>
        <h3>8 · Ticket category</h3>
        <p class="muted small">Pick the category this design is for — General, VIP, VVIP, Premium and the rest each get their own saved template. Switching the category reloads the preview with that category's saved design.</p>
        <label class="muted small">Ticket category
            {{-- Filled from the API after sign-in: the seeded classes, this event's own ticket type
                 names, and every name that already has something saved. General is only the
                 pre-sign-in placeholder; no category name is fixed in this page. --}}
            <select id="saveClass" class="input" aria-label="Ticket category">
                <option>General</option>
            </select>
        </label>
        <label class="muted small">Or a category with your own name
            <input id="saveClassCustom" class="input" type="text" maxlength="100" placeholder="e.g. Student, Gold, Backstage" aria-label="Custom category name" autocomplete="off">
        </label>
        <p class="muted small">A design saved under a name applies to tickets whose ticket type has that same name.</p>
        <h3>9 · Full-page preview</h3>
        <p class="muted small">A sample ticket in the current theme, at full width — the whole ticket fills the page width with 10 mm margins, nothing shrunk to fit. The preview QR is not a real ticket.</p>
        <div id="previewBox" class="preview-box"></div>
        <h3>10 · Print preview and print</h3>
        <p class="muted small">Shows a print preview of a sample page at the chosen paper size — the whole page, nothing cut off at the bottom, at any size.</p>
        <button id="printBtn" class="btn" type="button">Print preview</button>
        <h3>11 · Save template</h3>
        <p class="muted small">A design is saved per ticket category — save for VIP and VIP buyers see that design; save another for Premium and Premium buyers see theirs. Categories without a saved design use the event theme from step 2.</p>
        <button id="saveDesignBtn" class="btn primary" type="button">Save template for this category</button>
    @endif
    </section>
</main>
</body>
</html>
