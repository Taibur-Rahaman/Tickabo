<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Ticket Studio</title>
    {{-- Ticket Studio (Phase 6, Brief D; OD-042). Non-secret runtime config only. --}}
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

<main class="studio-main">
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
        {{-- Preview-first (Brief D): on entry only this bar and the ticket preview show. Edit opens the
             left panel; Save closes it again and the saved design shows on the ticket. --}}
        <div class="studio-top">
            <label class="muted small">Event
                <select id="eventSelect" class="input" aria-label="Event"></select>
            </label>
            <label class="muted small">Ticket category
                <select id="topClass" class="input" aria-label="Ticket category to preview"></select>
            </label>
            <button id="editBtn" class="btn primary" type="button">Edit design</button>
            <span id="modeStatus" class="muted small">Preview mode</span>
            <a id="backLink" class="muted small" href="/organizer">← Back to the dashboard</a>
        </div>

        <div class="studio">
            <aside id="editPanel" class="studio-panel" hidden aria-label="Edit design">
                <div class="panel-head">
                    {{-- The category being edited: switch any category's design from here. Filled from the
                         API after sign-in (seeded classes, the event's ticket types, anything saved). --}}
                    <label class="muted small">Editing the design for
                        <select id="saveClass" class="input" aria-label="Ticket category">
                            <option>General</option>
                        </select>
                    </label>
                </div>
                <div id="currentTheme" class="muted small"></div>

                <h3>1 · Background</h3>
                <p class="muted small">The full-page background covers the whole page behind the ticket. Designer spec (300 DPI): background A4 2480×3508, A3 3508×4961, Legal 2550×4200 — free of text, QR codes, barcodes and info containers.</p>
                <div id="backgroundUpload" class="stack wide"></div>

                <h3>2 · Theme</h3>
                <p class="muted small">Five ticket layouts, each used exactly as designed — only your ticket's info is placed in it. Pick one, or build your own colours below.</p>
                <div id="themeGrid" class="theme-grid"></div>
                <details id="customBox" class="custom-box">
                    <summary>Custom theme</summary>
                    <form id="customForm" class="custom-grid">
                        <label class="muted small">Main / header box <input id="customPrimary" class="input color" type="color" value="#7C3AED" aria-label="Main box colour"></label>
                        <label class="muted small">Accent <input id="customAccent" class="input color" type="color" value="#A855F7" aria-label="Accent colour"></label>
                        <label class="muted small">Accent 2 (ADMIT ONE strip end) <input id="customAccent2" class="input color" type="color" value="#2563EB" aria-label="Second accent colour"></label>
                        <label class="muted small">Border <input id="customBorder" class="input color" type="color" value="#A855F7" aria-label="Border colour"></label>
                        <label class="muted small">Theme background (page) <input id="customPageBg" class="input color" type="color" value="#1E0A38" aria-label="Page background colour"></label>
                        <label class="muted small">Info box background <input id="customGridBg" class="input color" type="color" value="#FFFFFF" aria-label="Info box background"></label>
                        <label class="muted small">Terms box background <input id="customTermsBg" class="input color" type="color" value="#2E1065" aria-label="Terms box background"></label>
                        <label class="muted small">Pill / footer background <input id="customPillBg" class="input color" type="color" value="#7C3AED" aria-label="Pill and footer background"></label>
                        <label class="muted small">Layout
                            {{-- Only the two layouts that exist (config/ticket_themes.php `layouts`). --}}
                            <select id="customLayout" class="input" aria-label="Layout">
                                <option value="stub">Stub + ADMIT ONE</option>
                                <option value="banner">Full-page banner</option>
                            </select>
                        </label>
                        <p class="muted small span2">Text on every box is chosen automatically for contrast — never white on white or black on black.</p>
                        <button class="btn primary span2" type="submit">Apply custom theme</button>
                    </form>
                    <div id="customList" class="custom-list"></div>
                </details>

                <form id="displayForm" class="stack wide">
                <h3>3 · Glass opacity</h3>
                <p class="muted small">A frosted-glass layer over the background, so the artwork shows through. 0 = no glass, 100 = white.</p>
                    <label class="muted small">Glass opacity <output id="glassValue">12</output>%
                        <input id="glassOpacity" class="range" type="range" min="0" max="100" step="1" value="12" aria-label="Glass opacity">
                    </label>
                <h3>4 · Header image</h3>
                <p class="muted small">Your own header artwork, independent of the background. Upload slots and their fixed sizes: header 1400×560, footer 1400×100, promo poster 1600×1000 (marketplace card).</p>
                <div id="headerUpload" class="stack wide"></div>
                <div id="artworkSlots" class="stack wide"></div>
                <h3>5 · Crop, fit and positioning</h3>
                <p class="muted small">Cover fills the page and crops the edges; contain fits the whole image. Position picks which part stays visible.</p>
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
                <p class="muted small">Automatic follows the header and background. White or Black overrides it — the contrast guard still flips it if it would vanish (white on white, black on black).</p>
                    <label class="muted small">Text colour
                        <select id="displayTextColor" class="input" aria-label="Text colour">
                            <option value="auto">Automatic</option>
                            <option value="white">White</option>
                            <option value="black">Black</option>
                        </select>
                    </label>
                <p id="resolvedText" class="muted small"></p>
                <h3>7 · Page size</h3>
                <p class="muted small">The page canvas is a true A4 (210 × 297 mm), Legal or A3 page. Design specs: header 1400×560, footer 1400×100, background A4 2480×3508.</p>
                    <label class="muted small">Page size
                        <select id="displayPageSize" class="input" aria-label="Page size">
                            <option value="A4">A4</option>
                            <option value="Legal">Legal</option>
                            <option value="A3">A3</option>
                        </select>
                    </label>
                </form>

                <h3>8 · Ticket category</h3>
                <p class="muted small">Each category keeps its own saved design — General, VIP, VVIP, Premium and your own. Switch the category at the top of this panel; add a category with your own name here. A design applies to tickets whose ticket type has that name.</p>
                <label class="muted small">New category name
                    <input id="saveClassCustom" class="input" type="text" maxlength="100" placeholder="e.g. Student, Gold, Backstage" aria-label="Custom category name" autocomplete="off">
                </label>
                <button id="addClassBtn" class="btn" type="button">Edit this category</button>
                <ul id="classList" class="class-list small"></ul>

                <h3>9 · Full-page preview</h3>
                <p class="muted small">The ticket on the right is the true page. Open it alone to see the whole page at full size.</p>
                <button id="fullPreviewBtn" class="btn" type="button">Open full-page preview</button>

                <h3>10 · Print preview and print</h3>
                <p class="muted small">The whole page at the chosen paper size — nothing cut off at the bottom, at any size.</p>
                <button id="printBtn" class="btn" type="button">Print preview</button>

                <h3>11 · Save template</h3>
                <p id="saveHint" class="muted small">Saves this design for the category picked at the top of the panel and returns to the preview. Tickets sold from now on use it; tickets already sold keep the design they were sold with.</p>
                <button id="saveDesignBtn" class="btn primary" type="button">Save template for this category</button>

                <section id="termsBox" hidden>
                    <h3>Terms &amp; Conditions (admin only)</h3>
                    <p class="muted small">One term per line, printed on every ticket of this event. Empty = the standard terms.</p>
                    <textarea id="termsText" class="input terms-text" rows="10" maxlength="5000" aria-label="Terms and conditions"></textarea>
                    <button id="termsStandardBtn" class="btn" type="button">Fill in the standard terms</button>
                    <button id="termsSaveBtn" class="btn primary" type="button">Save terms</button>
                </section>
            </aside>

            <div class="studio-stage">
                <h2 id="stageTitle">General ticket — preview</h2>
                <div id="previewBox" class="preview-box"></div>
            </div>
        </div>
    @endif
    </section>
</main>

<div id="printModal" class="modal" hidden role="dialog" aria-modal="true" aria-labelledby="printTitle">
    <div class="modal-card">
        <div class="modal-head">
            <b id="printTitle">Print preview — A4 (210 × 297 mm)</b>
            <span>
                <button id="printNowBtn" class="btn primary" type="button">Print</button>
                <button id="printCloseBtn" class="btn" type="button">Close</button>
            </span>
        </div>
        <div id="printBox" class="print-box"></div>
    </div>
</div>
</body>
</html>
