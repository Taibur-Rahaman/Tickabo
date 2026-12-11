<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Home page editor</title>
    {{-- OD-046: the home page editor. Non-secret runtime config only. Every text, image and setting comes from the
         admin API after sign-in (GET /api/admin/homepage); the page itself holds nothing. --}}
    {{-- Brief F point 18: the editor lives inside the admin console now — the same 20-item grouped
         sidebar + top bar as the dashboard — instead of the old plain 9-item sidebar. --}}
    <meta name="tickabo-api" content="{{ $apiBase }}">
    @include('panel.session')
    <link rel="stylesheet" href="/panel-assets/console.css?v={{ $assetVersion }}">
    <link rel="stylesheet" href="/admin-assets/homepage.css?v={{ $assetVersion }}">
    <script src="/admin-assets/homepage.js?v={{ $assetVersion }}" defer></script>
    @include('partials.theme')
</head>
<body>
<header class="bar">
    @include('partials.brand', ['page' => 'Home page editor'])
    <div>
        <a href="/">Home</a>
        <span id="who" class="muted small"></span>
        <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
    </div>
</header>

<div id="banner" class="banner" role="status" aria-live="polite" hidden></div>

<main class="shell-main">
    <section id="view-login">
        <h2>Admin sign-in</h2>
        <p class="muted">Sign in with a Super Admin account, or an admin account that has the home page grant.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>

    <section id="view-editor" data-panel-part hidden>@if($signedIn)
    {{-- The console sidebar is the admin's own nav: it renders only for an admin ($navArea).
         Anyone else signed in gets the editor markup plain, as the old shell did — never the
         admin sidebar. --}}
    @if(($navArea ?? null) === 'admin')
    <div class="console">
        @include('panel.admin-sidebar', ['active' => 'homepage'])

        <div class="console-main">
            @include('panel.admin-topbar')

            <div class="pages">
    @endif
        <div class="editor-head">
            <div>
                <h2>Home page</h2>
                <p class="muted small">Change what the public home page says and shows. Open a part, change the text or the picture, save. A saved change is on the home page straight away.</p>
            </div>
            <button id="previewBtn" class="btn" type="button">Open the home page in a new tab</button>
        </div>

        <div class="tabs" role="tablist" aria-label="Parts of the editor">
            <button class="tab on" type="button" role="tab" data-tab="texts" aria-selected="true">Texts</button>
            <button class="tab" type="button" role="tab" data-tab="images" aria-selected="false">Images</button>
            <button class="tab" type="button" role="tab" data-tab="social" aria-selected="false">Social links</button>
            <button class="tab" type="button" role="tab" data-tab="featured" aria-selected="false">Featured and sections</button>
        </div>

        {{-- ---------- Texts: one field per text on the page ---------- --}}
        <div id="tab-texts" class="tab-panel">
            <div class="toolbar">
                <label class="grow">Find a text
                    <input id="textFilter" class="input" type="search" placeholder="Type a word from the page, e.g. the headline" autocomplete="off">
                </label>
                <span id="textCount" class="muted small"></span>
            </div>
            <p class="muted small">Every text on the home page has its own field. <b>Reset</b> puts the original wording back. A field marked <i>optional</i> may be left empty, which removes that piece from the page. Commission and platform-charge wording is not accepted: it is never shown on public pages. Nothing here saves itself: edit a text, then press <b>Save texts</b> at the bottom of the list.</p>
            <div id="textGroups"></div>
            <div class="savebar" id="textSavebar" hidden>
                <span id="textDirty" class="small"></span>
                <button id="textDiscard" class="btn" type="button">Discard</button>
                <button id="textSave" class="btn primary" type="button">Save texts</button>
            </div>
        </div>

        {{-- ---------- Images ---------- --}}
        <div id="tab-images" class="tab-panel" hidden>
            <h3>Site images</h3>
            <p class="muted small">The hero background sits behind the search area. The other three are the pictures shown when the first featured event has no picture of its own for that place. PNG, JPEG or WebP, up to <span id="maxKb">2048</span> KB. Any size works; the recommended size looks best.</p>
            <div id="siteSlots" class="slot-grid"></div>

            <h3>One event's own images</h3>
            <p class="muted small">Pick an event, then change its header artwork (the hero picture and its slide), its footer strip and its promo poster (its card and the promo card). The home page takes the hero picture, promo picture and footer strip from the first featured event.</p>
            <form id="eventFind" class="toolbar" autocomplete="off">
                <label class="grow">Event code or title
                    <input id="eventQuery" class="input" type="search" placeholder="EV-XXXXXX, or part of the title" maxlength="100">
                </label>
                <button class="btn" type="submit">Find</button>
            </form>
            <ul id="eventResults" class="pick-list"></ul>
            <div id="eventBox" hidden>
                <p id="eventTitle" class="picked"></p>
                <div id="eventSlots" class="slot-grid"></div>
            </div>
        </div>

        {{-- ---------- Social links ---------- --}}
        <div id="tab-social" class="tab-panel" hidden>
            <h3>Footer social links</h3>
            <p class="muted small">Paste the full link of each page. Leave a field empty to remove that link: an empty link shows no button on the home page.</p>
            <form id="socialForm" class="stack wide" autocomplete="off">
                <div id="socialFields" class="stack wide"></div>
                <div class="actions"><button class="btn primary" type="submit">Save social links</button></div>
            </form>
        </div>

        {{-- ---------- Featured events + sections ---------- --}}
        <div id="tab-featured" class="tab-panel" hidden>
            <h3>Sections</h3>
            <p class="muted small">Switch a part of the home page on or off. With Upcoming events off, a search or a category still shows its results.</p>
            <form id="sectionsForm" class="stack wide">
                <div id="sectionFields" class="stack wide"></div>
                <div class="actions"><button class="btn primary" type="submit">Save sections</button></div>
            </form>

            <h3>Featured events</h3>
            <p id="featuredNote" class="muted small"></p>
            <p id="featuredWarning" role="alert" hidden></p>
            <ol id="featuredList" class="pick-list ordered"></ol>
            <form id="featuredFind" class="toolbar" autocomplete="off">
                <label class="grow">Add an event (code or title)
                    <input id="featuredQuery" class="input" type="search" placeholder="EV-XXXXXX, or part of the title" maxlength="100">
                </label>
                <button class="btn" type="submit">Find</button>
            </form>
            <ul id="featuredResults" class="pick-list"></ul>
            <div class="actions"><button id="featuredSave" class="btn primary" type="button">Save featured events</button></div>
        </div>
    @if(($navArea ?? null) === 'admin')
            </div>
        </div>
    </div>
    @endif
    @endif
    </section>
</main>
</body>
</html>
