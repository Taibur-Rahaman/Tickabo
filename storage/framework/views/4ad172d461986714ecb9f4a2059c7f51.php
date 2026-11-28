<?php $__env->startSection('title', 'Your tickets'); ?>
<?php $__env->startSection('head'); ?>
<meta name="referrer" content="no-referrer">
<?php $__env->stopSection(); ?>
<?php $__env->startSection('content'); ?>
    <p style="margin-top:0;">Your tickets for <strong><?php echo e($eventTitle); ?></strong> are confirmed. Order <?php echo e($orderCode); ?>.</p>
    <p>Show the QR code at the gate. Each QR admits one person, once. Don't share it: whoever scans first gets in.</p>
    <?php if(! empty($hasPdf)): ?><p>The same tickets are attached as a PDF, one page per ticket, for printing or offline use.</p><?php endif; ?>

    <?php $__currentLoopData = $tickets; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $ticket): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
    <div style="border:1px solid #e4e4e7;border-radius:8px;padding:16px;margin:16px 0;">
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

    <p style="margin-bottom:0;color:#555555;font-size:13px;"><?php if(empty($guest)): ?>If this email doesn't arrive or the QR won't show, sign in to your Tickabo account: your tickets are always there.<?php else: ?> You bought these tickets without an account, so keep this email. To get them again, open the link above and enter order code <?php echo e($orderCode); ?> with this email address.<?php endif; ?></p>
<?php $__env->stopSection(); ?>

<?php echo $__env->make('mail.layout', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH /home/hatch/workspace/merge-chain/mm-adminlogin-verify/resources/views/mail/tickets-issued.blade.php ENDPATH**/ ?>