<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Organizer history</title>
    
    <meta name="tickabo-api" content="<?php echo e($apiBase); ?>">
    <meta name="tickabo-csv" content="<?php echo e($csvUrl); ?>">
    <link rel="stylesheet" href="/history-assets/history.css">
    <link rel="stylesheet" href="/panel-assets/nav.css">
    <script src="/panel-assets/nav.js" defer></script>
    <script src="/history-assets/history.js" defer></script>
</head>
<body>
<header class="bar">
    <div class="brand">Tickabo · History</div>
    <div id="who" class="muted small"></div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>


<div id="panelNav" class="panel-nav-slot" data-nav-source="server" <?php echo e($navArea === 'organizer' ? '' : 'hidden'); ?>>
    <?php echo $__env->renderWhen($navArea === 'organizer', 'nav.organizer', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1])); ?>
</div>

<div id="banner" class="banner" hidden></div>

<main>
    <section id="view-login">
        <h2>Organizer sign-in</h2>
        <p class="muted">Sign in with your organizer account to see what happened on your events.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>

    <section id="view-history" hidden>
        <form id="filters" class="filters" autocomplete="off">
            <label>Event
                <select id="fEvent"><option value="">All events</option></select>
            </label>
            <label>Type of action
                <select id="fGroup">
                    <option value="">Everything</option>
                    <option value="approvals">Approvals</option>
                    <option value="tickets">Ticket changes</option>
                    <option value="money">Money</option>
                    <option value="staff">Staff &amp; devices</option>
                    <option value="scans">Scans</option>
                </select>
            </label>
            <label>From <input id="fFrom" type="date"></label>
            <label>To <input id="fTo" type="date"></label>
            <div class="actions">
                <button class="btn primary" type="submit">Show</button>
                <button id="csvBtn" class="btn" type="button">Download CSV</button>
            </div>
        </form>

        <h2>Scans per event</h2>
        <p class="muted small">Lifetime totals from the gate scanners (not filtered by date). Scans themselves are not listed below.</p>
        <div class="scroll">
            <table class="table" id="summaryTable">
                <thead><tr><th>Event</th><th>Status</th><th class="num">Tickets sold</th><th class="num">Validated</th><th class="num">Still unused</th><th class="num">Total scans</th></tr></thead>
                <tbody id="summaryBody"></tbody>
            </table>
        </div>

        <h2>History</h2>
        <p id="pageInfo" class="muted small"></p>
        <div class="scroll">
            <table class="table" id="historyTable">
                <thead><tr>
                    <?php $__currentLoopData = $columns; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $key => $label): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                        <th data-col="<?php echo e($key); ?>"><?php echo e($label); ?></th>
                    <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                </tr></thead>
                <tbody id="historyBody"></tbody>
            </table>
        </div>
        <div class="pager">
            <button id="prevBtn" class="btn" type="button">Newer</button>
            <button id="nextBtn" class="btn" type="button">Older</button>
        </div>
        <p class="muted small">History entries come from the append-only audit log. Nobody can edit or delete them.</p>
    </section>
</main>
</body>
</html>
<?php /**PATH /home/hatch/workspace/merge-chain/mm-adminlogin-verify/resources/views/organizer-history.blade.php ENDPATH**/ ?>