<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Reset password</title>
    
    <meta name="tickabo-api" content="<?php echo e($apiBase); ?>">
    <link rel="stylesheet" href="/reset-password-assets/reset-password.css">
    <script src="/reset-password-assets/reset-password.js" defer></script>
</head>
<body>
<header class="bar"><div class="brand">Tickabo</div></header>
<main>
    <?php if($hasLink): ?>
    <section id="view-form">
        <h2>Reset your password</h2>
        <p class="muted">Choose a new password for <?php echo e($email); ?>.</p>
        <form id="resetForm" class="stack" autocomplete="off">
            <label>Email
                <input id="resetEmail" class="input" type="email" value="<?php echo e($email); ?>" aria-label="Email" required>
            </label>
            <label>New password
                <input id="resetPassword" class="input" type="password" autocomplete="new-password" aria-label="New password" required>
            </label>
            <p class="muted small">At least 12 characters, with upper and lower case letters and a number.</p>
            <label>Confirm new password
                <input id="resetConfirm" class="input" type="password" autocomplete="new-password" aria-label="Confirm new password" required>
            </label>
            <button class="btn primary" type="submit">Reset password</button>
        </form>
        <div id="banner" class="banner" hidden></div>
    </section>
    <section id="view-done" hidden>
        <h2>Password reset</h2>
        <p id="doneText"></p>
    </section>
    <?php else: ?>
    <section id="view-error">
        <h2>This reset link is incomplete</h2>
        <p class="muted">The link is missing its token or email address. Use the full link from your reset email, or ask for a new one.</p>
    </section>
    <?php endif; ?>
</main>
</body>
</html>
<?php /**PATH /home/hatch/workspace/merge-chain/p2-eventpage-r18-verify5/resources/views/reset-password.blade.php ENDPATH**/ ?>