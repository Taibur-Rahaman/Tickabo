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
         so the preview shows the real ticket with a server QR — never a demo ticket.
         Theme-page fix (2026-12-09): the Studio runs in the Brief E console shell (sidebar + top bar,
         same as the organizer / admin dashboards) instead of the bare history.css page; the Studio's
         own CSS/JS carry the controller's cache-busting stamp, so a deploy can never leave a browser
         running a stale Studio script against this blade; the Event / Ticket category selects carry
         their first options server-rendered (see TicketThemePageController::initialOptions). --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <meta name="tickabo-event" content="{{ $eventId }}">
    {{-- Phase 4: which placement this is — 'organizer' (/organizer/events/{event}/theme) or 'admin'
         (/admin/events/{event}/theme). The script uses that area's theme API only. --}}
    <meta name="tickabo-studio-area" content="{{ $studioArea ?? 'organizer' }}">
    <link rel="stylesheet" href="/history-assets/history.css">
    <link rel="stylesheet" href="/panel-assets/console.css">
    <link rel="stylesheet" href="/panel-assets/nav.css">
    <link rel="stylesheet" href="/organizer-assets/event-theme.css?v={{ $assetVersion ?? '' }}">
    <script src="/panel-assets/nav.js" defer></script>
    <script src="/organizer-assets/event-theme.js?v={{ $assetVersion ?? '' }}" defer></script>
    @include('partials.theme')
</head>
<body @class(['studio-admin' => ($studioArea ?? 'organizer') !== 'organizer'])>
{{-- Brief G item 2 (§B): the admin placement carries the studio-admin marker so event-theme.css can
     give it the dedicated editor layout (viewport-locked shell, left panel scrolls on its own, right
     preview fixed in place) instead of the shared sticky rules. The organizer placement keeps the
     shared rules until item 3 rebuilds it; the marker is admin-only. --}}
@php $isOrganizer = ($studioArea ?? 'organizer') === 'organizer'; @endphp
{{-- The bar is the sign-in shell's header; once signed in the console's sidebar and top bar take over (console.css). --}}
<div class="top">
    <header class="bar">
        @include('partials.brand', ['page' => $isOrganizer ? 'Ticket Design Studio' : 'Ticket Design Studio · Admin'])
        <div id="who" class="muted small"></div>
        <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
    </header>
    <div id="banner" class="banner" role="status" aria-live="polite" hidden></div>
</div>

<main class="shell-main">
    <section id="view-login">
        <h2>Sign-in</h2>
        <p class="muted">@if($isOrganizer)Sign in to preview this event's ticket design. Organizers preview the design here — the Tickabo team sets the ticket designs.@else Admin Ticket Design Studio. Sign in with a Super Admin account, or an admin account holding the ticket-theme grant.@endif</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>

    <section id="view-picker" data-panel-part hidden>@if($signedIn)
    <div class="console">
        {{-- Sidebar: the same console navigation as the area's dashboard (Brief E shell). The Studio is
             the current page; the other links go to the dashboard. --}}
        @if($isOrganizer)
        <aside class="sidebar" aria-label="Organizer">
            <div class="side-brand">
                <a class="logo" href="/" aria-label="Tickabo — {{ __('panel.home') }}">T</a>
                <div><b>Tickabo</b><span class="sub">{{ __('panel.tagline') }}</span></div>
                <span class="tag-bn">আপনার পরবর্তী অভিজ্ঞতা শুরু হোক এখানেই।</span>
            </div>
            <nav class="side-nav" aria-label="Organizer">
                <div class="side-group">{{ __('panel.g_overview') }}</div>
                <a class="side-link" href="/organizer#dashboard" data-page="dashboard">@include('panel.icon', ['name' => 'grid']){{ __('panel.dashboard') }}</a>
                <a class="side-link" href="/organizer#analytics" data-page="analytics">@include('panel.icon', ['name' => 'chart']){{ __('panel.analytics') }}</a>

                <div class="side-group">{{ __('panel.g_event_management') }}</div>
                <a class="side-link" href="/organizer#events" data-page="events">@include('panel.icon', ['name' => 'calendar']){{ __('panel.my_events') }}</a>
                <a class="side-link" href="/organizer#create" data-page="create">@include('panel.icon', ['name' => 'plus']){{ __('panel.create_event') }}</a>
                <a class="side-link" href="/organizer#types" data-page="types">@include('panel.icon', ['name' => 'ticket']){{ __('panel.ticket_types') }}</a>
                <a class="side-link" href="/organizer#studio" data-page="studio" aria-current="page">@include('panel.icon', ['name' => 'palette']){{ __('panel.ticket_studio') }}</a>
                <a class="side-link" href="/organizer#seating" data-page="seating">@include('panel.icon', ['name' => 'seat']){{ __('panel.seating') }}<span class="soon">{{ __('panel.coming_soon') }}</span></a>

                <div class="side-group">{{ __('panel.g_sales_ops') }}</div>
                <a class="side-link" href="/organizer#orders" data-page="orders">@include('panel.icon', ['name' => 'receipt']){{ __('panel.orders') }}</a>
                <a class="side-link" href="/organizer#attendees" data-page="attendees">@include('panel.icon', ['name' => 'users']){{ __('panel.attendees') }}</a>
                <a class="side-link" href="/organizer#checkin" data-page="checkin">@include('panel.icon', ['name' => 'qr']){{ __('panel.qr_checkin') }}</a>
                <a class="side-link" href="/organizer#coupons" data-page="coupons">@include('panel.icon', ['name' => 'star']){{ __('panel.coupons') }}<span class="soon">{{ __('panel.coming_soon') }}</span></a>
                <a class="side-link" href="/organizer#promotions" data-page="promotions">@include('panel.icon', ['name' => 'megaphone']){{ __('panel.promotions') }}<span class="soon">{{ __('panel.coming_soon') }}</span></a>

                <div class="side-group">{{ __('panel.g_finance_settings') }}</div>
                <a class="side-link" href="/organizer#revenue" data-page="revenue">@include('panel.icon', ['name' => 'wallet']){{ __('panel.revenue_payouts') }}</a>
                <a class="side-link" href="/organizer#team" data-page="team">@include('panel.icon', ['name' => 'user-plus']){{ __('panel.team') }}</a>
                <a class="side-link" href="/organizer#settings" data-page="settings">@include('panel.icon', ['name' => 'gear']){{ __('panel.settings') }}</a>
            </nav>
            {{-- Brief G item 39 (§O): "Collapse sidebar" — icon-only rail; see panel/sidebar-collapse. --}}
            @include('panel.sidebar-collapse')
            <div class="side-foot">
                <span id="sideAvatar" class="avatar" aria-hidden="true"></span>
                <div><b id="sideName"></b><span class="muted small">{{ __('panel.organizer_account') }}</span></div>
                <div class="actions">
                    <a class="btn small" href="/">@include('panel.icon', ['name' => 'home']){{ __('panel.home') }}</a>
                    <a class="btn small" href="/organizer/history">History</a>
                    <button id="consoleSignOut" class="btn small" type="button">@include('panel.icon', ['name' => 'logout']){{ __('panel.sign_out') }}</button>
                </div>
            </div>
        </aside>
        @else
        <aside class="sidebar" aria-label="{{ __('panel.admin_console') }}">
            <div class="side-brand">
                <a class="logo" href="/" aria-label="Tickabo — {{ __('panel.home') }}">T</a>
                <div><b>Tickabo</b><span class="sub">{{ __('panel.admin_console') }}</span></div>
            </div>
            <nav class="side-nav" aria-label="{{ __('panel.admin_console') }}">
                <div class="side-group">{{ __('panel.g_overview') }}</div>
                <a class="side-link" href="/admin#dashboard" data-page="dashboard">@include('panel.icon', ['name' => 'grid']){{ __('panel.dashboard') }}</a>
                <a class="side-link" href="/admin#analytics" data-page="analytics">@include('panel.icon', ['name' => 'chart']){{ __('panel.analytics') }}</a>

                <div class="side-group">{{ __('panel.g_organizers') }}</div>
                <a class="side-link" href="/admin/organizer-applications">@include('panel.icon', ['name' => 'user-plus']){{ __('panel.organizer_applications') }}</a>
                <a class="side-link" href="/admin#organizers" data-page="organizers">@include('panel.icon', ['name' => 'users']){{ __('panel.all_organizers') }}</a>

                <div class="side-group">{{ __('panel.g_events') }}</div>
                <a class="side-link" href="/admin#approvals" data-page="approvals">@include('panel.icon', ['name' => 'check']){{ __('panel.event_approvals') }}</a>
                <a class="side-link" href="/admin#events" data-page="events">@include('panel.icon', ['name' => 'calendar']){{ __('panel.all_events') }}</a>
                <a class="side-link" href="/admin#studio" data-page="studio" aria-current="page">@include('panel.icon', ['name' => 'palette']){{ __('panel.ticket_studio') }}</a>

                <div class="side-group">{{ __('panel.g_sales') }}</div>
                <a class="side-link" href="/admin#orders" data-page="orders">@include('panel.icon', ['name' => 'cart']){{ __('panel.orders') }}</a>
                <a class="side-link" href="/admin/refund-requests">@include('panel.icon', ['name' => 'refund']){{ __('panel.refund_requests') }}</a>
                <a class="side-link" href="/admin/payout-requests">@include('panel.icon', ['name' => 'wallet']){{ __('panel.payout_requests') }}</a>
                <a class="side-link" href="/admin#fee" data-page="fee">@include('panel.icon', ['name' => 'percent']){{ __('panel.platform_fee') }}</a>

                <div class="side-group">{{ __('panel.g_system') }}</div>
                <a class="side-link" href="/admin/payment-gateways">@include('panel.icon', ['name' => 'card']){{ __('panel.payment_gateways') }}</a>
                <a class="side-link" href="/admin#qr-rules" data-page="qr-rules">@include('panel.icon', ['name' => 'qr']){{ __('panel.qr_rules') }}<span class="soon">{{ __('panel.coming_soon') }}</span></a>
                <a class="side-link" href="/admin/homepage">@include('panel.icon', ['name' => 'layout']){{ __('panel.homepage_layout') }}</a>
                <a class="side-link" href="/admin#service-charge" data-page="service-charge">@include('panel.icon', ['name' => 'bag']){{ __('panel.service_charge') }}</a>
                <a class="side-link" href="/admin#settings" data-page="settings">@include('panel.icon', ['name' => 'gear']){{ __('panel.settings') }}</a>
                <a class="side-link" href="/admin#colors" data-page="colors">@include('panel.icon', ['name' => 'palette'])Theme colours</a>

                <div class="side-group">{{ __('panel.g_access') }}</div>
                <a class="side-link" href="/admin#users" data-page="users">@include('panel.icon', ['name' => 'phone']){{ __('panel.users_devices') }}</a>
                <a class="side-link" href="/admin#staff" data-page="staff">@include('panel.icon', ['name' => 'shield']){{ __('panel.staff_scanners') }}</a>
                <a class="side-link" href="/admin#activity" data-page="activity">@include('panel.icon', ['name' => 'activity']){{ __('panel.activity_log') }}</a>
            </nav>
            {{-- Brief G item 39 (§O): "Collapse sidebar" — icon-only rail; see panel/sidebar-collapse. --}}
            @include('panel.sidebar-collapse')
            <div class="side-foot">
                <span id="sideAvatar" class="avatar" aria-hidden="true"></span>
                <div><b id="sideName"></b><span id="sideRole" class="muted small">{{ __('panel.admin_console') }}</span></div>
                <div class="actions">
                    <a class="btn small" href="/">@include('panel.icon', ['name' => 'home']){{ __('panel.home') }}</a>
                    <button id="consoleSignOut" class="btn small" type="button">@include('panel.icon', ['name' => 'logout']){{ __('panel.sign_out') }}</button>
                </div>
            </div>
        </aside>
        @endif

        <div class="console-main">
            <header class="topbar">
                <b>Ticket Design Studio</b>
                <span class="spacer"></span>
                <div class="who-block"><div><b id="topName"></b><span class="muted small">@if($isOrganizer){{ __('panel.organizer_account') }}@else{{ __('panel.admin_console') }}@endif</span></div><span id="topAvatar" class="avatar" aria-hidden="true"></span></div>
            </header>

            <div class="pages studio-pages">
        {{-- Preview-first (Brief D; layered demo): on entry only this bar and the ticket preview show.
             Edit opens the left panels; Save closes them again and the saved design shows on the ticket.
             Panel order follows the Layered Ticket demo exactly: event & category, page customise
             (01 background, 02 theme & glass, 03 header, 04 page size), ticket info, 05 print & save.
             DECISION-5: on the organizer placement the Studio is an EDITOR for the SAMPLE preview
             only (Brief G item 3) — Edit opens the same left panels + fixed right preview as the
             admin side, every change previews live through the server draft preview and nothing is
             stored; the save controls render hidden + disabled here (the blade is served fresh, so
             this holds even while a browser still runs a cached Studio script) and the server still
             refuses an organizer theme PUT with 403 + audit. --}}
        <div class="catbar">
            <div class="catbar-row">
                <label class="catbar-field grow">Event
                    <select id="eventSelect" class="input" aria-label="Event">
                        <option value="__sample">Sample Fest (practice)</option>
                        @foreach($initialEvents ?? [] as $ev)
                            <option value="{{ $ev['id'] }}" @selected($ev['id'] === $eventId)>{{ $ev['title'] }}{{ ($ev['status'] ?? '') === 'draft' ? ' (draft)' : '' }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="catbar-field grow">Ticket category
                    <select id="topClass" class="input" aria-label="Ticket category to preview">
                        @forelse($initialClasses ?? [] as $cls)
                            <option @selected($cls === 'General')>{{ $cls }}</option>
                        @empty
                            <option>General</option>
                        @endforelse
                    </select>
                </label>
                <button id="editBtn" class="btn primary" type="button">Edit design</button>
                <a id="backLink" class="muted small" href="/organizer">← Back to the dashboard</a>
            </div>
            <p class="headtone-note" id="modeStatus" role="status">@if($isOrganizer)Preview only — press Edit design to try changes on the sample ticket. The Tickabo team sets the ticket designs; nothing you change here is saved.@else Preview mode — only the ticket is shown. Press Edit to change the design.@endif</p>
        </div>

        <div class="layout">
            <div class="panels-col" id="editPanel" hidden>
                {{-- Brief H-A1 v2: the mandatory block sits at the top of the editor and is ALWAYS
                     VISIBLE. Flow (owner rule): FIRST pick the ticket category (Step 1), THEN pick
                     one of the 5 template presets (Step 2) — the design applies to the preview for
                     that category. The header image and footer image complete the mandatory three.
                     All other options moved as-is into the Advanced folders below (one folder open
                     at a time). --}}
                <div id="mandatoryStudio">
                    {{-- Step 1 — the ticket category, moved out of the collapsed Advanced folder
                         (H-A1 v2, A1-2): the category is step 1 of the normal flow, so it sits
                         here, always visible. Controls moved as-is from Panel 1; nothing removed. --}}
                    <div class="panel" id="mandatoryCategory">
                        <h2>Step 1 — Event &amp; category</h2>
                        <p class="hint">Pick the ticket category first — the design you pick below applies to it.</p>
                        <label class="catbar-field">Event
                            <select id="eventSelectEdit" class="input" aria-label="Event to edit">
                                <option value="__sample">Sample Fest (practice)</option>
                                @foreach($initialEvents ?? [] as $ev)
                                    <option value="{{ $ev['id'] }}" @selected($ev['id'] === $eventId)>{{ $ev['title'] }}{{ ($ev['status'] ?? '') === 'draft' ? ' (draft)' : '' }}</option>
                                @endforeach
                            </select>
                        </label>
                        <p class="hint">Only your own open events are listed here — never another organizer's event.</p>
                        <label class="catbar-field" style="margin-top:12px">Category
                            <select id="saveClass" class="input" aria-label="Ticket category">
                                @forelse($initialClasses ?? [] as $cls)
                                    <option @selected($cls === 'General')>{{ $cls }}</option>
                                @empty
                                    <option>General</option>
                                @endforelse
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
                    <div class="panel">
                        <h2>Step 2 — Pick a template — 1 of 5</h2>
                        <p class="hint">First pick the ticket category above, then pick one of the 5 templates — the design applies to the preview for that category.</p>
                        <div id="themeGrid">
                            <div class="themes" id="themeBtns"></div>
                        </div>
                    </div>
                    <div class="panel">
                        <h2>Header image</h2>
                        <div class="preset-row" id="headerPresets" role="group" aria-label="Header artwork"></div>
                        <label class="file-btn">Upload a header image<input type="file" id="headFile" accept="image/png,image/jpeg,image/webp"></label>
                        <button type="button" class="btn" id="headReset" style="margin-left:8px">Back to the built-in art</button>
                        <p class="hint">PNG, JPEG or WebP, up to 3 MB. The header shows the middle of the image, cropped to a wide banner — a wide image works best.</p>
                        <p class="hint" id="headState">The ticket's own built-in art is in the header — no header image is set.</p>
                    </div>
                    <div class="panel">
                        <h2>Footer image</h2>
                        <div id="artworkSlots" class="stack wide"></div>
                        <p class="hint">Footer strip and promo poster artwork.</p>
                    </div>
                </div>

                {{-- Advanced (Brief H-A1): every other option lives in a folder below, hidden by
                     default, one folder open at a time — opening one closes the others (event-theme.js).
                     The controls inside are the current ones, moved as-is; nothing was removed. The
                     layered model is unchanged: layer 1 is one full-page background image; over it
                     sits a low-opacity glass layer; the header artwork is independent; shapes and
                     info containers sit on top; the QR comes from the server. --}}
                <h2 class="adv-title">Advanced — Page customise</h2>
                <p class="hint adv-hint">Advanced options stay folded away — open one folder at a time. Only the folder you open shows its options.</p>

                <details class="adv-section" id="advBackground">
                    <summary>01 — Page Background</summary>
                    <div class="org-preview" id="orgPreviewBox">
                        <img id="orgPreview" src="" alt="Current page background" hidden>
                        <div class="org-preview-empty" id="orgPreviewEmpty">No background image yet</div>
                        <span class="org-badge" id="orgBadge">Current background: none</span>
                    </div>
                    <div class="preset-row" id="bgPresets" role="group" aria-label="Background images"></div>
                    <label class="dropzone" id="bgDropZone">
                        <strong>Upload a new background image</strong>
                        <span>Click to choose an image, or drag &amp; drop it here. The upload changes the page background only — never the ticket design. PNG, JPEG or WebP, up to 3 MB.</span>
                        <input type="file" id="bgFile" accept="image/png,image/jpeg,image/webp">
                    </label>
                    <div style="margin-top:10px">
                        <button type="button" class="btn" id="bgReset">Use Purple Night background</button>
                        <button type="button" class="btn" id="bgClear">Show without a background</button>
                    </div>
                    <p class="hint"><span id="bgState">No page background — only the ticket's own design is shown.</span></p>

                    <h3 class="adv-sub">Image fitting</h3>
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
                </details>

                <details class="adv-section" id="advTheme">
                    <summary>02 — Theme &amp; Glass Effect</summary>
                    <label style="display:block;font-size:13.5px;font-weight:700;margin-top:4px">Glass opacity — <span id="glassValue">10%</span></label>
                    <input type="range" id="glassOpacity" class="range" min="0" max="40" step="1" value="10" aria-label="Glass opacity">
                    <p class="hint">A translucent veil over the page background — 0% shows the background fully, higher washes it out.</p>
                </details>

                <details class="adv-section" id="advColours">
                    <summary>Colours — build your own theme</summary>
                    <h3 class="adv-sub">Custom theme — build your own</h3>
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
                        <button class="btn primary span2" type="submit" @if($isOrganizer) disabled @endif>Apply custom theme</button>
                    </form>
                    <p class="headtone-note" id="ctState" role="status"></p>
                </details>

                <details class="adv-section" id="advHeader">
                    <summary>03 — Header Artwork</summary>
                    <h3 class="adv-sub">Header text tone</h3>
                    <div class="seg" id="headToneSeg">
                        <button type="button" data-htone="auto" aria-pressed="true">Auto</button>
                        <button type="button" data-htone="light" aria-pressed="false">Light text</button>
                        <button type="button" data-htone="dark" aria-pressed="false">Dark text</button>
                    </div>
                    <p class="headtone-note" id="headToneState" role="status">Auto reads the header artwork and picks the text that reads on it.</p>
                    <label class="catbar-field" style="margin-top:12px">Header position
                        <select id="headerPosition" class="input" aria-label="Header position">
                            <option value="center">Centre</option>
                            <option value="top">Top</option>
                        </select>
                    </label>
                </details>

                <details class="adv-section" id="advPage">
                    <summary>04 — Page Size</summary>
                    <div class="seg" id="pageSeg">
                        <button type="button" data-page="A4" aria-pressed="true">A4</button>
                        <button type="button" data-page="A3" aria-pressed="false">A3</button>
                        <button type="button" data-page="Legal" aria-pressed="false">Legal</button>
                    </div>
                    <p class="headtone-note" id="pageState">Page size: A4 (210 × 297 mm)</p>
                </details>

                <details class="adv-section" id="advText">
                    <summary>Text</summary>
                    <h3 class="adv-sub">Text colour</h3>
                    <div class="seg" id="textToneSeg">
                        <button type="button" data-ttone="auto" aria-pressed="true">Auto</button>
                        <button type="button" data-ttone="white" aria-pressed="false">White</button>
                        <button type="button" data-ttone="black" aria-pressed="false">Black</button>
                    </div>
                    <p class="headtone-note" id="guardState" role="status"></p>
                    <p id="resolvedText" class="muted small"></p>
                </details>

                {{-- Panel 3 — Ticket info: what the ticket shows. The fields below edit the PREVIEW only —
                     they change the sample ticket shown here, never a real ticket and never the event. A real
                     ticket's name, phone, ticket number and order number come from the buyer and the order.
                     Brief G item 4 (§D): season, tagline and artists ARE offered here as preview-only sample
                     fields — the demo overlays them on the artwork. A real ticket has no such data on the
                     event, so it omits those lines; the ticket has no separate Ticket No. either — the
                     Ticket ID is its number. --}}
                <details class="adv-section" id="advLines">
                    <summary>Lines — Ticket info — type and the preview changes</summary>
                    <label class="catbar-field">Event
                        <select id="infoEventSelect" class="input" aria-label="Event shown in the preview">
                            <option value="__sample">Sample Fest (practice)</option>
                            @foreach($initialEvents ?? [] as $ev)
                                <option value="{{ $ev['id'] }}" @selected($ev['id'] === $eventId)>{{ $ev['title'] }}{{ ($ev['status'] ?? '') === 'draft' ? ' (draft)' : '' }}</option>
                            @endforeach
                        </select>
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
                        <label class="catbar-field">Season
                            <input id="infoSeason" class="input" type="text" maxlength="60" placeholder="SEASON 01" aria-label="Season shown on the ticket header" autocomplete="off">
                        </label>
                        <label class="catbar-field">Tagline
                            <input id="infoTagline" class="input" type="text" maxlength="120" placeholder="A night under the lights" aria-label="Tagline shown on the ticket header" autocomplete="off">
                        </label>
                        <label class="catbar-field">Artists
                            <input id="infoArtists" class="input" type="text" maxlength="120" placeholder="Artist One • Artist Two" aria-label="Artists shown on the ticket header" autocomplete="off">
                        </label>
                    </div>
                    <p class="hint">Preview only — typing here changes the sample ticket in the preview, not a real ticket and not the event. Gate number, gate opening time and venue come from the event automatically.</p>
                </details>

                {{-- Panel 4 — 05 Print & save. --}}
                <details class="adv-section" id="advPrint">
                    <summary>05 — Print &amp; Save</summary>
                    <div class="builder-actions">
                        <button id="fullPreviewBtn" class="btn" type="button">Open full-page preview</button>
                        <button id="printBtn" class="btn" type="button">Print preview</button>
                    </div>
                    <p class="hint">The whole page at the chosen paper size — nothing cut off at the bottom, at any size.</p>
                    <button id="saveDesignBtn" class="btn primary" type="button" style="margin-top:6px" @if($isOrganizer) hidden disabled @endif>Save template for this category</button>
                    <p id="saveHint" class="muted small">Saves this design for the category picked at the top of the panel and returns to the preview. Tickets sold from now on use this design; tickets already sold keep the design they were sold with.</p>
                    <p class="headtone-note" id="saveState" role="status"></p>
                    <div id="savedList"></div>
                    <button type="button" class="btn" id="copyCfgBtn" style="margin-top:12px">Copy template configuration</button>
                    <p class="headtone-note" id="copyState" role="status"></p>
                </details>

                <details class="adv-section" id="advTerms" @if($isOrganizer) hidden @endif>
                    <summary>Terms &amp; Conditions</summary>
                <section id="termsBox" hidden>
                    <h3>Edit the terms</h3>
                    <p class="muted small">One term per line, printed on every ticket of this event. Empty = the standard terms.</p>
                    <textarea id="termsText" class="input terms-text" rows="10" maxlength="5000" aria-label="Terms and conditions"></textarea>
                    <button id="termsStandardBtn" class="btn" type="button">Fill in the standard terms</button>
                    <button id="termsSaveBtn" class="btn primary" type="button">Save terms</button>
                </section>
                </details>

                {{-- Brief H-A1 v2, A1-4: the organizer never sees a Save button, so the organizer
                     must not see the Save text either — the whole bottom-save panel is admin-only.
                     The organizer gets the preview-only line instead. --}}
                @unless($isOrganizer)
                <div class="panel bottom-save">
                    <button id="saveDesignBottom" class="btn primary bottom-save-btn" type="button">Save template for this category</button>
                    <p class="muted small">Saves this design for the category picked above. Tickets sold from now on use this design; tickets already sold keep the design they were sold with.</p>
                </div>
                @else
                <p class="muted small">Preview only — ask the Tickabo team to save a design.</p>
                @endunless
            </div>

            <div class="stage-col">
                <div class="stage-head">
                    <h2 id="stageTitle">General ticket — preview</h2>
                    <span>Preview — the QR is not a ticket</span>
                </div>
                <div class="stage" id="stageBox">
                    <div id="previewBox" class="preview-box"><p class="muted">Loading preview…</p></div>
                </div>
            </div>
        </div>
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
