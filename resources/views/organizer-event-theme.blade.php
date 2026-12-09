<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Ticket Studio</title>
    {{-- Ticket Studio (Phase 6, Brief D; OD-042; rebuilt Brief E follow-up item 5 to the owner-approved
         "Layered Ticket" demo, same-to-same: same panels, same order, same controls — in English, wired
         to the real backend. All data comes from the authenticated API after sign-in; the page itself
         holds nothing. The ticket preview stays server-rendered (the same renderer issued tickets use),
         so the preview shows the real ticket with a server QR — never a demo ticket. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <meta name="tickabo-event" content="{{ $eventId }}">
    {{-- Phase 4: which placement this is — 'organizer' (/organizer/events/{event}/theme) or 'admin'
         (/admin/events/{event}/theme). The script uses that area's theme API only. --}}
    <meta name="tickabo-studio-area" content="{{ $studioArea ?? 'organizer' }}">
    <link rel="stylesheet" href="/history-assets/history.css">
    <link rel="stylesheet" href="/organizer-assets/event-theme.css">
    <script src="/organizer-assets/event-theme.js" defer></script>
    @include('partials.theme')
</head>
<body>
<header class="bar">
    @include('partials.brand', ['page' => ($studioArea ?? 'organizer') === 'admin' ? 'Ticket Design Studio · Admin' : 'Ticket Design Studio'])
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
        {{-- Preview-first (Brief D; layered demo): on entry only this bar and the ticket preview show.
             Edit opens the left panels; Save closes them again and the saved design shows on the ticket.
             Panel order follows the Layered Ticket demo exactly: event & category, page customise
             (01 background, 02 theme & glass, 03 header, 04 page size), ticket info, 05 print & save. --}}
        <div class="catbar">
            <div class="catbar-row">
                <label class="catbar-field grow">Event
                    <select id="eventSelect" class="input" aria-label="Event"></select>
                </label>
                <label class="catbar-field grow">Ticket category
                    <select id="topClass" class="input" aria-label="Ticket category to preview"></select>
                </label>
                <button id="editBtn" class="btn primary" type="button">Edit design</button>
                <a id="backLink" class="muted small" href="/organizer">← Back to the dashboard</a>
            </div>
            <p class="headtone-note" id="modeStatus" role="status">Preview mode — only the ticket is shown. Press Edit to change the design.</p>
        </div>

        <div class="layout">
            <div class="panels-col" id="editPanel" hidden>
                {{-- Panel 1 — Event & category: which ticket is being edited. Events are opened in the
                     Create Event wizard, not here; categories are this event's own ticket types. --}}
                <div class="panel">
                    <h2>Event &amp; category — which ticket you are editing</h2>
                    <label class="catbar-field">Event
                        <select id="eventSelectEdit" class="input" aria-label="Event to edit"></select>
                    </label>
                    <p class="hint">Only your own open events are listed here — never another organizer's event.</p>
                    <label class="catbar-field" style="margin-top:12px">Category
                        <select id="saveClass" class="input" aria-label="Ticket category">
                            <option>General</option>
                        </select>
                    </label>
                    <div style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap">
                        <button type="button" class="btn" id="exitEditBtn">Back to preview</button>
                    </div>
                    <div id="currentTheme" class="muted small"></div>
                    <label class="catbar-field" style="margin-top:12px">New category name
                        <input id="saveClassCustom" class="input" type="text" maxlength="100" placeholder="e.g. Student, Gold, Backstage" aria-label="Custom category name" autocomplete="off">
                    </label>
                    <div style="margin-top:8px"><button id="addClassBtn" class="btn" type="button">Edit this category</button></div>
                    <p class="hint">Each category keeps its own saved design — General, VIP, VVIP, Premium and your own. A design applies to tickets whose ticket type has that name.</p>
                    <ul id="classList" class="class-list small"></ul>
                </div>

                {{-- Panel 2 — Page customise: the layered model. Layer 1 is one full-page background
                     image; over it sits a low-opacity glass layer; the header artwork is independent;
                     shapes and info containers sit on top; the QR comes from the server. --}}
                <div class="panel" id="customizePanel">
                    <h2>Page customise</h2>

                    <h2 style="margin-top:4px">01 — Page Background</h2>
                    <div class="org-preview" id="orgPreviewBox">
                        <img id="orgPreview" src="" alt="Current page background" hidden>
                        <div class="org-preview-empty" id="orgPreviewEmpty">No background image yet</div>
                        <span class="org-badge" id="orgBadge">Current background: none</span>
                    </div>
                    <div class="preset-row" id="bgPresets" role="group" aria-label="Background images"></div>
                    <label class="dropzone" id="bgDropZone">
                        <strong>Upload a new background image</strong>
                        <span>Click to choose an image, or drag &amp; drop it here. The upload changes the page background only — never the ticket design.</span>
                        <input type="file" id="bgFile" accept="image/png,image/jpeg,image/webp">
                    </label>
                    <div style="margin-top:10px">
                        <button type="button" class="btn" id="bgReset">Back to the default background</button>
                        <button type="button" class="btn" id="bgClear">Show without a background</button>
                    </div>
                    <p class="hint"><span id="bgState">No page background — only the ticket's own design is shown.</span></p>

                    <h2 style="margin-top:18px">02 — Theme &amp; Glass Effect</h2>
                    {{-- The theme-preset grid keeps its id="themeGrid" container (the preset buttons render into #themeBtns). --}}
                    <div id="themeGrid">
                        <div class="themes" id="themeBtns"></div>
                    </div>
                    <h2 style="margin-top:16px;font-size:13.5px">Custom theme — build your own</h2>
                    <div class="themes" id="customThemes" style="margin-top:10px"></div>
                    <p class="hint" id="customEmpty">No custom theme built yet — set the colours below and press Apply, and the theme joins this list.</p>
                    <form id="customForm" class="custom-grid" autocomplete="off">
                        <label class="muted small">Theme name<input id="customName" class="input" type="text" value="My Theme" maxlength="100" aria-label="Custom theme name"></label>
                        <label class="muted small">Border colour <input id="customBorder" class="input color" type="color" value="#A855F7" aria-label="Border colour"></label>
                        <label class="muted small">Main box background <input id="customPageBg" class="input color" type="color" value="#1E0A38" aria-label="Main box background colour"></label>
                        <label class="muted small">Main text colour <input id="customWashInk" class="input color" type="color" value="#FFFFFF" aria-label="Main text colour"></label>
                        <label class="muted small">Header box background <input id="customHeadBg" class="input color" type="color" value="#7C3AED" aria-label="Header box background colour"></label>
                        <label class="muted small">Info box background <input id="customGridBg" class="input color" type="color" value="#FFFFFF" aria-label="Info box background"></label>
                        <label class="muted small">Info box text <input id="customCardInk" class="input color" type="color" value="#111827" aria-label="Info box text colour"></label>
                        <label class="muted small">Terms box background <input id="customTermsBg" class="input color" type="color" value="#2E1065" aria-label="Terms box background"></label>
                        <label class="muted small">Terms text <input id="customTermsInk" class="input color" type="color" value="#FFFFFF" aria-label="Terms text colour"></label>
                        <label class="muted small">Pill / footer background <input id="customPillBg" class="input color" type="color" value="#7C3AED" aria-label="Pill and footer background"></label>
                        <label class="muted small">Main colour <input id="customPrimary" class="input color" type="color" value="#7C3AED" aria-label="Main colour"></label>
                        <label class="muted small">Accent <input id="customAccent" class="input color" type="color" value="#A855F7" aria-label="Accent colour"></label>
                        <label class="muted small">Accent 2 (ADMIT ONE strip end) <input id="customAccent2" class="input color" type="color" value="#2563EB" aria-label="Second accent colour"></label>
                        <label class="muted small">Layout
                            {{-- Only the two layouts that exist (config/ticket_themes.php `layouts`). --}}
                            <select id="customLayout" class="input" aria-label="Layout">
                                <option value="stub">Stub + ADMIT ONE</option>
                                <option value="banner">Full-page banner</option>
                            </select>
                        </label>
                        <p class="muted small span2">A hand-picked text colour is used only when it reads clearly on its box — otherwise the readable colour is used instead.</p>
                        <button class="btn primary span2" type="submit">Apply custom theme</button>
                    </form>
                    <p class="headtone-note" id="ctState" role="status"></p>

                    <label style="display:block;font-size:13.5px;font-weight:700;margin-top:16px">Glass opacity — <span id="glassValue">10%</span></label>
                    <input type="range" id="glassOpacity" class="range" min="0" max="40" step="1" value="10" aria-label="Glass opacity">

                    <h2 style="margin-top:16px;font-size:13.5px">Text colour</h2>
                    <div class="seg" id="textToneSeg">
                        <button type="button" data-ttone="auto" aria-pressed="true">Auto</button>
                        <button type="button" data-ttone="white" aria-pressed="false">White</button>
                        <button type="button" data-ttone="black" aria-pressed="false">Black</button>
                    </div>
                    <p class="headtone-note" id="guardState" role="status"></p>
                    <p id="resolvedText" class="muted small"></p>

                    <h2 style="margin-top:16px;font-size:13.5px">Header text tone</h2>
                    <div class="seg" id="headToneSeg">
                        <button type="button" data-htone="auto" aria-pressed="true">Auto</button>
                        <button type="button" data-htone="light" aria-pressed="false">Light text</button>
                        <button type="button" data-htone="dark" aria-pressed="false">Dark text</button>
                    </div>
                    <p class="headtone-note" id="headToneState" role="status">Auto reads the header artwork and picks the text that reads on it.</p>

                    <h2 style="margin-top:18px">03 — Header Artwork</h2>
                    <div class="preset-row" id="headerPresets" role="group" aria-label="Header artwork"></div>
                    <label class="file-btn">Upload a header image<input type="file" id="headFile" accept="image/png,image/jpeg,image/webp"></label>
                    <button type="button" class="btn" id="headReset" style="margin-left:8px">Back to the built-in art</button>
                    <p class="hint" id="headState">The ticket's own built-in art is in the header — no header image is set.</p>

                    <h2 style="margin-top:16px;font-size:13.5px">Image fitting</h2>
                    <div class="seg" id="fitSeg">
                        <button type="button" data-fit="cover" aria-pressed="true">Crop</button>
                        <button type="button" data-fit="contain" aria-pressed="false">Fit</button>
                        <button type="button" data-fit="stretch" aria-pressed="false">Stretch</button>
                    </div>
                    <label class="catbar-field" style="margin-top:12px">Background position
                        <select id="backgroundPosition" class="input" aria-label="Background position">
                            <option value="center">Centre</option>
                            <option value="top">Top</option>
                            <option value="bottom">Bottom</option>
                        </select>
                    </label>
                    <label class="catbar-field" style="margin-top:8px">Header position
                        <select id="headerPosition" class="input" aria-label="Header position">
                            <option value="center">Centre</option>
                            <option value="top">Top</option>
                        </select>
                    </label>
                    <h2 style="margin-top:16px;font-size:13.5px">Footer &amp; promo artwork</h2>
                    <div id="artworkSlots" class="stack wide"></div>

                    <h2 style="margin-top:18px">04 — Page Size</h2>
                    <div class="seg" id="pageSeg">
                        <button type="button" data-page="A4" aria-pressed="true">A4</button>
                        <button type="button" data-page="A3" aria-pressed="false">A3</button>
                        <button type="button" data-page="Legal" aria-pressed="false">Legal</button>
                    </div>
                    <p class="headtone-note" id="pageState">Page size: A4 (210 × 297 mm)</p>
                </div>

                {{-- Panel 3 — Ticket info: what the ticket shows. The fields below edit the PREVIEW only —
                     they change the sample ticket shown here, never a real ticket and never the event. A real
                     ticket's name, phone, ticket number and order number come from the buyer and the order.
                     Season, tagline and artists have no slot on a real ticket, so they are not offered here;
                     the ticket has no separate Ticket No. either — the Ticket ID is its number. --}}
                <div class="panel">
                    <h2>Ticket info — type and the preview changes</h2>
                    <label class="catbar-field">Event
                        <select id="infoEventSelect" class="input" aria-label="Event shown in the preview"></select>
                    </label>
                    <div class="custom-grid" style="margin-top:12px">
                        <label class="catbar-field">Class / pass
                            <input id="infoClass" class="input" type="text" maxlength="60" placeholder="General" aria-label="Class or pass shown on the ticket" autocomplete="off">
                        </label>
                        <label class="catbar-field">Ticket ID
                            <input id="infoTicket" class="input" type="text" maxlength="30" placeholder="TK-PREVIEW00" aria-label="Ticket ID shown on the ticket" autocomplete="off">
                        </label>
                        <label class="catbar-field">Order ID
                            <input id="infoOrder" class="input" type="text" maxlength="30" placeholder="OR-PREVIEW00" aria-label="Order ID shown on the ticket" autocomplete="off">
                        </label>
                        <label class="catbar-field">Name
                            <input id="infoName" class="input" type="text" maxlength="120" placeholder="Sample Holder" aria-label="Holder name shown on the ticket" autocomplete="off">
                        </label>
                        <label class="catbar-field">Phone
                            <input id="infoPhone" class="input" type="text" maxlength="30" placeholder="01XXXXXXXXX" aria-label="Holder phone shown on the ticket" autocomplete="off">
                        </label>
                        <label class="catbar-field">Date &amp; venue
                            <input id="infoDate" class="input" type="text" maxlength="120" placeholder="Event date &amp; venue" aria-label="Date and venue shown on the ticket" autocomplete="off">
                        </label>
                    </div>
                    <p class="hint">Preview only — typing here changes the sample ticket in the preview, not a real ticket and not the event. Gate number, gate opening time and venue come from the event automatically.</p>
                </div>

                {{-- Panel 4 — 05 Print & save. --}}
                <div class="panel">
                    <h2>05 — Print &amp; Save</h2>
                    <div class="builder-actions">
                        <button id="fullPreviewBtn" class="btn" type="button">Open full-page preview</button>
                        <button id="printBtn" class="btn" type="button">Print preview</button>
                    </div>
                    <p class="hint">The whole page at the chosen paper size — nothing cut off at the bottom, at any size.</p>
                    <button id="saveDesignBtn" class="btn primary" type="button" style="margin-top:6px">Save template for this category</button>
                    <p id="saveHint" class="muted small">Saves this design for the category picked at the top of the panel and returns to the preview. Tickets sold from now on use it; tickets already sold keep the design they were sold with.</p>
                    <p class="headtone-note" id="saveState" role="status"></p>
                    <div id="savedList"></div>
                    <button type="button" class="btn" id="copyCfgBtn" style="margin-top:12px">Copy template configuration</button>
                    <p class="headtone-note" id="copyState" role="status"></p>
                </div>

                <section id="termsBox" hidden>
                    <h3>Terms &amp; Conditions (admin only)</h3>
                    <p class="muted small">One term per line, printed on every ticket of this event. Empty = the standard terms.</p>
                    <textarea id="termsText" class="input terms-text" rows="10" maxlength="5000" aria-label="Terms and conditions"></textarea>
                    <button id="termsStandardBtn" class="btn" type="button">Fill in the standard terms</button>
                    <button id="termsSaveBtn" class="btn primary" type="button">Save terms</button>
                </section>
            </div>

            <div class="stage-col">
                <div class="stage-head">
                    <h2 id="stageTitle">General ticket — preview</h2>
                    <span>Preview — the QR is not a ticket</span>
                </div>
                <div class="stage" id="stageBox">
                    <div id="previewBox" class="preview-box"></div>
                </div>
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
