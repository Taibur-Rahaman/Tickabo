<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>Your tickets</title>
</head>
<body style="margin:0;padding:16px;background:#ffffff;color:#111111;font-family:Arial,Helvetica,sans-serif;font-size:15px;line-height:1.5;">
<div style="max-width:560px;margin:0 auto;">
    <p>Your tickets for <strong><?php echo e($eventTitle); ?></strong> are confirmed. Order <?php echo e($orderCode); ?>.</p>
    <p>Show the QR code at the gate. Each QR admits one person, once. Don't share it: whoever scans first gets in.</p>
    <?php if(! empty($hasPdf)): ?><p>The same tickets are attached as a PDF, one page per ticket, for printing or offline use.</p><?php endif; ?>

    <?php $__currentLoopData = $tickets; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $ticket): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
    <div style="border:1px solid #cccccc;border-radius:6px;padding:16px;margin:16px 0;">
        <p style="margin:0 0 4px 0;font-size:17px;"><strong><?php echo e($eventTitle); ?></strong></p>
        <?php if($venue !== ''): ?><p style="margin:0;"><?php echo e($venue); ?></p><?php endif; ?>
        <?php if($startsAt !== ''): ?><p style="margin:0;"><?php echo e($startsAt); ?></p><?php endif; ?>
        <p style="margin:8px 0 0 0;"><?php echo e($ticket['ticket_type']); ?></p>
        <p style="margin:0;">Ticket <?php echo e($ticket['code']); ?></p>
        <p style="margin:12px 0;text-align:center;">
            <img src="<?php echo e($message->embedData($ticket['qr_png'], $ticket['code'].'.png', 'image/png')); ?>" alt="QR code for ticket <?php echo e($ticket['code']); ?>" width="264" height="264" style="display:inline-block;width:264px;height:264px;">
        </p>
        <p style="margin:0;"><a href="<?php echo e($ticket['url']); ?>" rel="noreferrer"><?php echo e(empty($guest) ? 'View this ticket in your account' : 'Find this order again with your order code and this email address'); ?></a></p>
    </div>
    <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>

    <p style="color:#555555;font-size:13px;"><?php if(empty($guest)): ?>If this email doesn't arrive or the QR won't show, sign in to your Tickabo account: your tickets are always there.<?php else: ?> You bought these tickets without an account, so keep this email. To get them again, open the link above and enter order code <?php echo e($orderCode); ?> with this email address.<?php endif; ?></p>
</div>
</body>
</html>
<?php /**PATH /home/hatch/workspace/merge-chain/p2-eventpage-r18-verify5/resources/views/mail/tickets-issued.blade.php ENDPATH**/ ?>