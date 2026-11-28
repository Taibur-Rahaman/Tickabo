<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Refund requests</title>
    
    
    <meta name="tickabo-api" content="<?php echo e($apiBase); ?>">
    <link rel="stylesheet" href="/history-assets/history.css">
    <link rel="stylesheet" href="/refund-assets/refund-queue.css">
    <link rel="stylesheet" href="/panel-assets/nav.css">
    <script src="/panel-assets/nav.js" defer></script>
    <script src="/refund-assets/refund-queue.js" defer></script>
</head>
<body>
<header class="bar">
    <div class="brand">Tickabo · Refund requests</div>
    <div id="who" class="muted small"></div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>


<div id="panelNav" class="panel-nav-slot" data-nav-source="server" <?php echo e(in_array($navArea, ['admin', 'organizer'], true) ? '' : 'hidden'); ?>>
    <?php echo $__env->renderWhen($navArea === 'admin', 'nav.admin', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1])); ?>
    <?php echo $__env->renderWhen($navArea === 'organizer', 'nav.organizer', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1])); ?>
</div>

<div id="banner" class="banner" hidden></div>

<main>
    <section id="view-login">
        <h2>Sign-in</h2>
        <p class="muted">Sign in with your organizer or admin account to see and decide refund requests.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>

    <section id="view-queue" hidden>
        <form id="filters" class="filters" autocomplete="off">
            <label>Status
                <select id="fStatus">
                    <option value="">Everything</option>
                    <option value="pending" selected>Pending</option>
                    <option value="approved">Approved</option>
                    <option value="rejected">Rejected</option>
                </select>
            </label>
            <label>Event
                <select id="fEvent"><option value="">All events</option></select>
            </label>
            <div class="actions">
                <button class="btn primary" type="submit">Show</button>
            </div>
        </form>

        <h2>Refund requests</h2>
        <p id="pageInfo" class="muted small"></p>
        <p class="muted small">Approving refunds the whole order (tickets cancelled, money returned by hand — see the refund runbook). Rejecting leaves the order paid. A request can be decided only once.</p>
        <div class="scroll">
            <table class="table" id="queueTable">
                <thead><tr>
                    <th>Requested</th><th>Order</th><th>Event</th><th>Customer</th><th>Mobile</th>
                    <th class="num">Amount</th><th>bKash TrxID</th><th>Reason</th><th>Status</th><th>Actions</th>
                </tr></thead>
                <tbody id="queueBody"></tbody>
            </table>
        </div>
        <div class="pager">
            <button id="prevBtn" class="btn" type="button">Newer</button>
            <button id="nextBtn" class="btn" type="button">Older</button>
        </div>
    </section>
</main>
</body>
</html>
<?php /**PATH /home/hatch/workspace/merge-chain/mm-adminlogin-verify/resources/views/refund-queue.blade.php ENDPATH**/ ?>