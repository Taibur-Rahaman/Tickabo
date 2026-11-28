<?php $__env->startSection('title', 'Reset your '.$appName.' password'); ?>
<?php $__env->startSection('content'); ?>
<h1 style="margin:0 0 16px;font-size:20px;">Reset your password</h1>
<p style="margin:0 0 16px;line-height:1.5;">Someone asked to reset the password for the <?php echo e($appName); ?> account that uses this email address. To choose a new password, open the link below.</p>
<p style="margin:0 0 24px;"><a href="<?php echo e($url); ?>" style="display:inline-block;padding:12px 20px;background:#18181b;color:#ffffff;text-decoration:none;border-radius:6px;">Reset password</a></p>
<p style="margin:0 0 16px;line-height:1.5;font-size:14px;">The link works once and expires in <?php echo e($expiresInMinutes); ?> minutes. If the button does not work, copy this address into your browser:</p>
<p style="margin:0 0 24px;font-size:13px;word-break:break-all;"><a href="<?php echo e($url); ?>" style="color:#2563eb;"><?php echo e($url); ?></a></p>
<p style="margin:0;line-height:1.5;font-size:14px;color:#52525b;">If you did not ask for this, you can ignore this email. Your password will not change.</p>
<?php $__env->stopSection(); ?>

<?php echo $__env->make('mail.layout', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH /home/hatch/workspace/merge-chain/mm-guestclaim-verify/resources/views/mail/password-reset.blade.php ENDPATH**/ ?>