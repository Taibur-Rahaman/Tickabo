<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Admin sign-in</title>
    
    <meta name="tickabo-api" content="<?php echo e($apiBase); ?>">
    <meta name="tickabo-next" content="<?php echo e($next); ?>">
    <link rel="stylesheet" href="/history-assets/history.css">
    <script src="/admin-assets/admin-login.js" defer></script>
</head>
<body>
<header class="bar">
    <div class="brand">Tickabo · Admin</div>
    <div id="who" class="muted small"></div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>

<div id="banner" class="banner" hidden></div>

<main>
    <section id="view-login">
        <h2>Admin sign-in</h2>
        <p class="muted">Only a Super Admin or an Admin can use the admin pages. This is the one shared admin sign-in page.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
        <p class="muted small"><a href="/reset-password">Forgot your password?</a></p>
    </section>

    <section id="view-done" hidden>
        <h2>Signed in</h2>
        <p id="doneText" class="muted">Continuing to the admin page…</p>
        <p><a id="doneLink" class="btn primary" href="<?php echo e($next); ?>">Continue</a></p>
    </section>
</main>
</body>
</html>
<?php /**PATH /home/hatch/workspace/merge-chain/mm-adminlogin-verify/resources/views/admin-login.blade.php ENDPATH**/ ?>