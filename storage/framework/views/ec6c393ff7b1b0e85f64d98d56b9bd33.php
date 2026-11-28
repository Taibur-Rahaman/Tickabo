<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Your ticket</title>
    
    <meta name="tickabo-api" content="<?php echo e($apiBase); ?>">
    <meta name="tickabo-code" content="<?php echo e($code); ?>">
    <link rel="stylesheet" href="/account-assets/account-ticket.css">
    <link rel="stylesheet" href="/panel-assets/nav.css">
    <script src="/panel-assets/nav.js" defer></script>
    <script src="/account-assets/account-ticket.js" defer></script>
</head>
<body>
<header class="bar">
    <div class="brand">Tickabo · Your ticket</div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>

<div id="panelNav" class="panel-nav-slot panel-nav-slot--narrow" data-nav-source="page" hidden>
    <?php echo $__env->make('nav.customer', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?>
</div>
<div id="banner" class="banner" hidden></div>
<main>
    <section id="view-login">
        <h2>Sign in to see your ticket</h2>
        <p class="muted">This ticket belongs to its holder's account. Sign in with the account that bought it.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>
    <section id="view-ticket" hidden>
        <iframe id="ticketFrame" sandbox="" title="Your ticket" style="width:100%;min-height:680px;border:0;"></iframe>
    </section>
</main>
</body>
</html>
<?php /**PATH /home/hatch/workspace/merge-chain/mm-adminlogin-verify/resources/views/account-ticket.blade.php ENDPATH**/ ?>