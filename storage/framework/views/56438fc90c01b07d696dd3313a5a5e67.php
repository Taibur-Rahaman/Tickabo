<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#0b0f14">
    <meta name="robots" content="noindex">
    <title>Tickabo Gate Scanner</title>
    
    <meta name="tickabo-version" content="<?php echo e($version); ?>">
    <meta name="tickabo-api" content="<?php echo e($apiBase); ?>">
    <meta name="tickabo-snapshot-key" content="<?php echo e($snapshotPublicKey ?? ''); ?>">
    <meta name="tickabo-snapshot-max-hours" content="<?php echo e($snapshotMaxHours); ?>">
    <link rel="manifest" href="/scanner/manifest.webmanifest">
    <link rel="icon" type="image/svg+xml" href="/scanner-assets/icon.svg">
    <link rel="apple-touch-icon" href="/scanner-assets/icon.svg">
    <link rel="stylesheet" href="/scanner-assets/app.css?v=<?php echo e($version); ?>">
    <script src="/scanner-assets/core.js?v=<?php echo e($version); ?>" defer></script>
    <script src="/scanner-assets/app.js?v=<?php echo e($version); ?>" defer></script>
</head>
<body>
<header class="bar">
    <div class="brand">Tickabo Scan</div>
    <div class="chips">
        <span id="net" class="chip">…</span>
        <span id="snapChip" class="chip">No snapshot</span>
        <span id="queueChip" class="chip">0 queued</span>
    </div>
</header>

<div id="banner" class="banner" hidden></div>

<main>
    
    <section id="view-scan" class="view">
        <div id="verdict" class="verdict idle" aria-live="assertive">
            <div class="verdict-word" id="verdictWord">READY</div>
            <div class="verdict-detail" id="verdictDetail">Point the camera at a ticket QR</div>
            <div class="verdict-mode" id="verdictMode"></div>
        </div>
        <div class="camera">
            <video id="video" playsinline muted></video>
            <canvas id="frame" hidden></canvas>
            <div id="cameraMsg" class="camera-msg">Camera off</div>
        </div>
        <div class="row">
            <button id="camBtn" class="btn primary big">Start camera</button>
        </div>
        <form id="manualForm" class="row" autocomplete="off">
            <input id="manualInput" class="input big" type="password" inputmode="text" placeholder="Type or paste the QR code" aria-label="QR code" spellcheck="false" autocapitalize="off">
            <button class="btn big" type="submit">Check</button>
        </form>
    </section>

    
    <section id="view-queue" class="view" hidden>
        <div class="row space">
            <h2>Offline queue</h2>
            <button id="syncBtn" class="btn primary">Sync now</button>
        </div>
        <p id="queueSummary" class="muted"></p>
        <h3>Needs attention</h3>
        <ul id="attentionList" class="list"></ul>
        <h3>Waiting to sync</h3>
        <ul id="pendingList" class="list"></ul>
    </section>

    
    <section id="view-recent" class="view" hidden>
        <div class="row space">
            <h2>Recent scans</h2>
            <button id="recentBtn" class="btn">Refresh</button>
        </div>
        <p id="recentSource" class="muted"></p>
        <ul id="recentList" class="list"></ul>
    </section>

    
    <section id="view-setup" class="view" hidden>
        <h2>1 · Staff sign-in</h2>
        <div id="staffBox" class="card"></div>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" autocomplete="username" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" autocomplete="current-password" required>
            <button class="btn primary" type="submit">Sign in</button>
            <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
        </form>

        <h2>2 · Gate code</h2>
        <p class="muted">Got a gate code from your organizer? Enter it once. This phone is then set up for that gate.</p>
        <form id="joinForm" class="stack" autocomplete="off">
            <input id="joinCode" class="input mono" placeholder="Gate code, e.g. 7K3QX-M9PTA" spellcheck="false" autocapitalize="characters" autocomplete="off" maxlength="16" inputmode="text">
            <button class="btn primary" type="submit">Join gate</button>
        </form>

        <h2>Advanced: device from an admin</h2>
        <p class="muted">Only if an admin gave you a device ID and token instead of a gate code.</p>
        <div class="card">
            <p class="muted">Device public key (give this to the admin when registering the device):</p>
            <code id="pubKey" class="mono">…</code>
            <button id="copyKey" class="btn small" type="button">Copy</button>
        </div>
        <form id="deviceForm" class="stack" autocomplete="off">
            <input id="deviceId" class="input" placeholder="Device ID (from admin)" spellcheck="false">
            <input id="deviceToken" class="input" type="password" placeholder="Device token (from admin)" spellcheck="false" autocomplete="off">
            <p id="deviceTokenHint" class="muted"></p>
            <button class="btn primary" type="submit">Save device</button>
        </form>

        <h2>3 · Event and gate</h2>
        <div class="stack">
            <label for="assignmentSelect" class="muted">Your assignments</label>
            <select id="assignmentSelect" class="input">
                <option value="">Sign in to load your assignments</option>
            </select>
            <p id="assignmentHint" class="muted"></p>
        </div>
        <p class="muted">Or enter the IDs manually (your organizer can also send a link that fills them in):</p>
        <form id="scopeForm" class="stack" autocomplete="off">
            <input id="eventId" class="input" placeholder="Event ID" spellcheck="false">
            <input id="gateId" class="input" placeholder="Gate ID" spellcheck="false">
            <button class="btn primary" type="submit">Save and download snapshot</button>
        </form>
        <div id="snapBox" class="card"></div>
        <button id="snapBtn" class="btn" type="button">Refresh snapshot</button>

        <h2>App</h2>
        <button id="installBtn" class="btn" type="button" hidden>Install scanner app</button>
        <button id="logoutBtn" class="btn danger" type="button">Sign out staff</button>
        <p class="muted small">Version <?php echo e($version); ?></p>
    </section>
</main>

<nav class="tabs">
    <button data-view="scan" class="tab active">Scan</button>
    <button data-view="queue" class="tab">Queue <span id="tabBadge" class="badge" hidden></span></button>
    <button data-view="recent" class="tab">Recent</button>
    <button data-view="setup" class="tab">Setup</button>
</nav>
<noscript><p class="banner">The scanner needs JavaScript.</p></noscript>
</body>
</html>
<?php /**PATH /home/hatch/workspace/merge-chain/mm-adminlogin-verify/resources/views/scanner.blade.php ENDPATH**/ ?>