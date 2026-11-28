<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · Email verified</title>
</head>
<body>
<header><div>Tickabo</div></header>
<main>
    <?php if($alreadyVerified): ?>
    <h2>Email already verified</h2>
    <p>This email address was already verified. If you bought tickets as a guest with this address, they are already in your account.</p>
    <?php else: ?>
    <h2>Email verified</h2>
    <p>Your email address is verified. If you bought tickets as a guest with this address, they now appear in your account.</p>
    <?php endif; ?>
    <p>Sign in to see your orders and tickets.</p>
</main>
</body>
</html>
<?php /**PATH /home/hatch/workspace/merge-chain/mm-guestclaim-verify/resources/views/email-verified.blade.php ENDPATH**/ ?>