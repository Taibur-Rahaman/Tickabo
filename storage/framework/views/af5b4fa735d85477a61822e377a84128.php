<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Tickabo · My account</title>
    
    <meta name="tickabo-api" content="<?php echo e($apiBase); ?>">
    <link rel="stylesheet" href="/account-assets/account-ticket.css">
    <link rel="stylesheet" href="/account-assets/account.css">
    <script src="/account-assets/account.js" defer></script>
</head>
<body>
<header class="bar">
    <div class="brand">Tickabo · My account</div>
    <button id="logoutBtn" class="btn" type="button" hidden>Sign out</button>
</header>
<div id="banner" class="banner" hidden></div>
<main>
    <section id="view-login" <?php if($orders !== null): ?> hidden <?php endif; ?>>
        <h2>Sign in to see your orders</h2>
        <p class="muted">Your orders and tickets live on the account that bought them. Sign in with that account.</p>
        <form id="loginForm" class="stack" autocomplete="on">
            <input id="loginEmail" class="input" type="email" placeholder="Email" aria-label="Email" required>
            <input id="loginPassword" class="input" type="password" placeholder="Password" aria-label="Password" required>
            <button class="btn primary" type="submit">Sign in</button>
        </form>
    </section>
    <section id="view-account" <?php if($orders === null): ?> hidden <?php endif; ?>>
        <h2>Your orders</h2>
        <div id="orderList">
            <?php if($orders !== null): ?>
                <?php $__empty_1 = true; $__currentLoopData = $orders; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $order): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); $__empty_1 = false; ?>
                    <?php $orderTickets = array_values(array_filter($tickets, fn ($t) => $t['order_code'] === $order['public_code'])); ?>
                    <article class="card" data-order="<?php echo e($order['public_code']); ?>">
                        <div class="order-head">
                            <strong><?php echo e($order['public_code']); ?></strong>
                            <span class="tag"><?php echo e($order['status']); ?></span>
                        </div>
                        <p class="muted"><?php echo e($orderTickets ? $orderTickets[0]['event']['title'] : '—'); ?> · <?php echo e(count($orderTickets)); ?> ticket(s) · <?php echo e(number_format($order['total_minor'] / 100, 2)); ?> <?php echo e($order['currency']); ?></p>
                        <p class="small muted"><?php echo e($order['created_at']); ?></p>
                        <p><a href="<?php echo e($apiBase); ?>/orders/<?php echo e($order['public_code']); ?>/tickets.pdf">Download tickets (PDF)</a></p>
                        <ul>
                            <?php $__currentLoopData = $orderTickets; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $ticket): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                                <li><a href="/account/tickets/<?php echo e($ticket['code']); ?>"><?php echo e($ticket['code']); ?></a> — <?php echo e($ticket['ticket_type']); ?> — <?php echo e($ticket['status']); ?></li>
                            <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                        </ul>
                    </article>
                <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); if ($__empty_1): ?>
                    <p class="muted">No orders yet.</p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </section>
</main>
</body>
</html>
<?php /**PATH /home/hatch/workspace/merge-chain/p2-eventpage-r18-verify5/resources/views/account.blade.php ENDPATH**/ ?>