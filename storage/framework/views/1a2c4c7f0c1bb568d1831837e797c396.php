Your tickets for <?php echo $eventTitle; ?> are confirmed. Order <?php echo $orderCode; ?>.

The QR codes are in the HTML version of this email and in your Tickabo account.
Each QR admits one person, once. Don't share it.
<?php if(! empty($hasPdf)): ?>
The same tickets are attached as a PDF, one page per ticket.
<?php endif; ?>

<?php $__currentLoopData = $tickets; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $ticket): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
<?php echo $eventTitle; ?>

<?php if($venue !== ''): ?>
<?php echo $venue; ?>

<?php endif; ?>
<?php if($startsAt !== ''): ?>
<?php echo $startsAt; ?>

<?php endif; ?>
<?php echo $ticket['ticket_type']; ?>

Ticket <?php echo $ticket['code']; ?>

View in your account: <?php echo $ticket['url']; ?>


<?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
<?php /**PATH /home/hatch/workspace/merge-chain/m22v3-fresh/resources/views/mail/tickets-issued-text.blade.php ENDPATH**/ ?>