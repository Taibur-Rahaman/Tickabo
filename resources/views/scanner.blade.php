<!DOCTYPE html>
<html lang="bn">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#F8FAFC">
    <meta name="robots" content="noindex">
    <title>Tickabo Gate Scanner</title>
    {{-- Non-secret runtime config. The snapshot key is the PUBLIC Ed25519 verification key (pinned). --}}
    <meta name="tickabo-version" content="{{ $version }}">
    <meta name="tickabo-api" content="{{ $apiBase }}">
    <meta name="tickabo-snapshot-key" content="{{ $snapshotPublicKey ?? '' }}">
    <meta name="tickabo-snapshot-max-hours" content="{{ $snapshotMaxHours }}">
    <link rel="manifest" href="/scanner/manifest.webmanifest">
    <link rel="icon" type="image/svg+xml" href="/scanner-assets/icon.svg">
    <link rel="apple-touch-icon" href="/scanner-assets/icon.svg">
    <link rel="stylesheet" href="/scanner-assets/app.css?v={{ $version }}">
    <script src="/scanner-assets/core.js?v={{ $version }}" defer></script>
    <script src="/scanner-assets/app.js?v={{ $version }}" defer></script>
</head>
<body>
{{-- OD-047: one-second opening card. The letters come in one by one, then STAFF. CSS alone removes it after a
     second, so it can never cover the app (even if the script fails to load). --}}
<div id="splash" class="splash" aria-hidden="true">
    <div class="flashcard">
        <div class="flash-word"><span>T</span><span>I</span><span>C</span><span>K</span><span>A</span><span>B</span><span>O</span><span>O</span></div>
        <div class="flash-sub">STAFF</div>
    </div>
</div>

<header class="bar">
    <div class="brand">
        {{-- The same status light as on the Setup tab, visible on every tab. --}}
        <span id="lightDot" class="light" aria-hidden="true"></span>
        <span class="brand-name">Tickabo</span><span class="brand-tag">STAFF</span>
    </div>
    <div class="chips">
        <span id="net" class="chip">…</span>
        <span id="snapChip" class="chip">লিস্ট নেই</span>
        <span id="queueChip" class="chip">বাকি ০</span>
    </div>
</header>

{{-- OD-047: the "you are stuck on this step" popup. Small, like a phone notification, with a close button. --}}
<div id="notice" class="notice" role="status" aria-live="polite" hidden>
    <button id="noticeOpen" class="notice-main" type="button">
        <span class="notice-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 8v5"/><path d="M12 16.5v.5"/><circle cx="12" cy="12" r="9"/></svg>
        </span>
        <span class="notice-text">
            <span id="noticeTitle" class="notice-title"></span>
            <span id="noticeBody" class="notice-body"></span>
        </span>
    </button>
    <button id="noticeClose" class="notice-close" type="button" aria-label="বন্ধ করো">
        <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
    </button>
</div>

<div id="banner" class="banner" hidden></div>

<main>
    {{-- SCAN --}}
    <section id="view-scan" class="view">
        <div id="verdict" class="verdict idle" aria-live="assertive">
            <div class="verdict-word" id="verdictWord">প্রস্তুত</div>
            <div class="verdict-detail" id="verdictDetail">টিকিটের QR কোডে ক্যামেরা ধরো</div>
            <div class="verdict-mode" id="verdictMode"></div>
        </div>
        <div class="camera">
            <video id="video" playsinline muted></video>
            <canvas id="frame" hidden></canvas>
            <div class="camera-corners" aria-hidden="true"></div>
            <div id="cameraMsg" class="camera-msg">ক্যামেরা বন্ধ</div>
        </div>
        <div class="row">
            <button id="camBtn" class="btn primary big">ক্যামেরা চালু করো</button>
        </div>
        <form id="manualForm" class="row" autocomplete="off">
            <input id="manualInput" class="input" type="password" inputmode="text" placeholder="QR কোড লেখো বা পেস্ট করো" aria-label="QR কোড" spellcheck="false" autocapitalize="off">
            <button class="btn" type="submit">যাচাই</button>
        </form>
    </section>

    {{-- QUEUE --}}
    <section id="view-queue" class="view" hidden>
        <div class="row space">
            <h2>অফলাইন স্ক্যানের সিঙ্ক</h2>
            <button id="syncBtn" class="btn primary small">এখনই সিঙ্ক</button>
        </div>
        <p id="queueSummary" class="muted small"></p>
        <h3>নজর দরকার</h3>
        <ul id="attentionList" class="list"></ul>
        <h3>সিঙ্কের অপেক্ষায়</h3>
        <ul id="pendingList" class="list"></ul>
    </section>

    {{-- RECENT --}}
    <section id="view-recent" class="view" hidden>
        <div class="row space">
            <h2>সাম্প্রতিক স্ক্যান</h2>
            <button id="recentBtn" class="btn small">রিফ্রেশ</button>
        </div>
        <p id="recentSource" class="muted small"></p>
        <ul id="recentList" class="list"></ul>
    </section>

    {{-- SETUP: a five-step guide. Sign-in stays in view; everything optional lives under "More options". --}}
    <section id="view-setup" class="view" hidden>
        <div id="statusCard" class="status" aria-live="polite">
            <span id="light" class="light big" aria-hidden="true"></span>
            <div class="status-text">
                <div id="statusTitle" class="status-title"></div>
                <div id="statusDetail" class="status-detail"></div>
            </div>
        </div>

        <ol id="steps" class="steps">
            <li class="step" data-step="1">
                <div class="step-head">
                    <span class="step-dot">১</span>
                    <div><div class="step-label">স্টেপ ১</div><div class="step-title">স্টাফ সাইন ইন</div></div>
                </div>
                <div class="step-body">
                    <div id="staffBox" class="step-note"></div>
                    <form id="loginForm" class="stack" autocomplete="on">
                        <input id="loginEmail" class="input" type="email" placeholder="ইমেইল" aria-label="ইমেইল" autocomplete="username" required>
                        <input id="loginPassword" class="input" type="password" placeholder="পাসওয়ার্ড" aria-label="পাসওয়ার্ড" autocomplete="current-password" required>
                        <button class="btn primary" type="submit">সাইন ইন</button>
                        <p class="muted small"><a href="/reset-password">পাসওয়ার্ড ভুলে গেছো?</a></p>
                    </form>
                </div>
            </li>
            <li class="step" data-step="2">
                <div class="step-head">
                    <span class="step-dot">২</span>
                    <div><div class="step-label">স্টেপ ২</div><div class="step-title">কানেক্ট রিকোয়েস্ট পাঠাও</div></div>
                </div>
                <div class="step-body">
                    <p id="connectNote" class="step-note"></p>
                    <button id="connectBtn" class="btn primary wide" type="button">আমি স্টাফ হিসেবে কানেক্ট হতে চাই</button>
                </div>
            </li>
            <li class="step" data-step="3">
                <div class="step-head">
                    <span class="step-dot">৩</span>
                    <div><div class="step-label">স্টেপ ৩</div><div class="step-title">আয়োজকের অনুমোদন</div></div>
                </div>
                <div class="step-body">
                    <p id="approvalNote" class="step-note"></p>
                    <div id="codeBox" class="codebox" hidden>
                        <span class="codebox-label">তোমার কোড</span>
                        <span id="connectCode" class="codebox-code"></span>
                    </div>
                    <button id="connectCancelBtn" class="btn quiet" type="button" hidden>রিকোয়েস্ট তুলে নাও</button>
                </div>
            </li>
            <li class="step" data-step="4">
                <div class="step-head">
                    <span class="step-dot">৪</span>
                    <div><div class="step-label">স্টেপ ৪</div><div class="step-title">ডিভাইস সেটআপ</div></div>
                </div>
                <div class="step-body">
                    <p id="deviceNote" class="step-note"></p>
                </div>
            </li>
            <li class="step" data-step="5">
                <div class="step-head">
                    <span class="step-dot">৫</span>
                    <div><div class="step-label">স্টেপ ৫</div><div class="step-title">স্ক্যানের জন্য প্রস্তুত</div></div>
                </div>
                <div class="step-body">
                    <p id="readyNote" class="step-note"></p>
                    <button id="goScanBtn" class="btn primary wide" type="button" hidden>স্ক্যান শুরু করো</button>
                </div>
            </li>
        </ol>

        <details id="moreBox" class="more">
            <summary>আরও অপশন</summary>
            <div class="more-body">
                <button id="reconnectBtn" class="btn wide" type="button" hidden>অন্য ইভেন্ট বা গেটের জন্য নতুন কানেক্ট রিকোয়েস্ট পাঠাও</button>

                <h3>গেট কোড দিয়ে যুক্ত হও</h3>
                <p class="muted small">আয়োজক গেট কোড দিয়ে থাকলে একবার লিখলেই হবে। এই ফোন তখন ওই গেটের জন্য তৈরি হয়ে যাবে।</p>
                <form id="joinForm" class="stack" autocomplete="off">
                    <input id="joinCode" class="input mono" placeholder="গেট কোড, যেমন 7K3QX-M9PTA" aria-label="গেট কোড" spellcheck="false" autocapitalize="characters" autocomplete="off" maxlength="16" inputmode="text">
                    <button class="btn" type="submit">গেটে যুক্ত হও</button>
                </form>

                <h3>অ্যাডমিনের দেওয়া ডিভাইস</h3>
                <p class="muted small">শুধু তখনই লাগবে, যখন অ্যাডমিন তোমাকে ডিভাইস আইডি আর টোকেন দিয়েছেন।</p>
                <div class="card">
                    <p class="muted small">এই ফোনের পাবলিক কি (ডিভাইস রেজিস্টার করার সময় অ্যাডমিনকে দাও):</p>
                    <code id="pubKey" class="mono">…</code>
                    <button id="copyKey" class="btn small" type="button">কপি করো</button>
                </div>
                <form id="deviceForm" class="stack" autocomplete="off">
                    <input id="deviceId" class="input" placeholder="ডিভাইস আইডি (অ্যাডমিনের দেওয়া)" aria-label="ডিভাইস আইডি" spellcheck="false">
                    <input id="deviceToken" class="input" type="password" placeholder="ডিভাইস টোকেন (অ্যাডমিনের দেওয়া)" aria-label="ডিভাইস টোকেন" spellcheck="false" autocomplete="off">
                    <p id="deviceTokenHint" class="muted small"></p>
                    <button class="btn" type="submit">ডিভাইস সেভ করো</button>
                </form>

                <h3>ইভেন্ট ও গেট</h3>
                <div class="stack">
                    <label for="assignmentSelect" class="muted small">তোমার দায়িত্বগুলো</label>
                    <select id="assignmentSelect" class="input">
                        <option value="">দায়িত্ব দেখতে আগে সাইন ইন করো</option>
                    </select>
                    <p id="assignmentHint" class="muted small"></p>
                </div>
                <p class="muted small">অথবা আইডি নিজে লেখো:</p>
                <form id="scopeForm" class="stack" autocomplete="off">
                    <input id="eventId" class="input" placeholder="ইভেন্ট আইডি" aria-label="ইভেন্ট আইডি" spellcheck="false">
                    <input id="gateId" class="input" placeholder="গেট আইডি" aria-label="গেট আইডি" spellcheck="false">
                    <button class="btn" type="submit">সেভ করে টিকিট লিস্ট নামাও</button>
                </form>

                <h3>টিকিট লিস্ট (স্ন্যাপশট)</h3>
                <div id="snapBox" class="card"></div>
                <button id="snapBtn" class="btn" type="button">টিকিট লিস্ট রিফ্রেশ করো</button>

                <h3>অ্যাপ</h3>
                <button id="installBtn" class="btn" type="button" hidden>স্ক্যানার অ্যাপ ইনস্টল করো</button>
                <p class="muted small">ভার্সন {{ $version }}</p>
            </div>
        </details>

        <button id="logoutBtn" class="btn danger wide" type="button">সাইন আউট</button>
    </section>
</main>

<nav class="tabs">
    <button data-view="scan" class="tab active">
        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 8V6a2 2 0 0 1 2-2h2M16 4h2a2 2 0 0 1 2 2v2M20 16v2a2 2 0 0 1-2 2h-2M8 20H6a2 2 0 0 1-2-2v-2M7 12h10"/></svg>
        <span>স্ক্যান</span>
    </button>
    <button data-view="queue" class="tab">
        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 11a8 8 0 0 0-14.5-4.6L4 8M4 4v4h4M4 13a8 8 0 0 0 14.5 4.6L20 16M20 20v-4h-4"/></svg>
        <span>সিঙ্ক <span id="tabBadge" class="badge" hidden></span></span>
    </button>
    <button data-view="recent" class="tab">
        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/></svg>
        <span>সাম্প্রতিক</span>
    </button>
    <button data-view="setup" class="tab">
        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 7h9M18 7h1M5 12h2M11 12h8M5 17h9M18 17h1"/><circle cx="16" cy="7" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="16" cy="17" r="2"/></svg>
        <span>সেটআপ</span>
    </button>
</nav>
<noscript><p class="banner">স্ক্যানারের জন্য JavaScript চালু থাকতে হবে।</p></noscript>
</body>
</html>
