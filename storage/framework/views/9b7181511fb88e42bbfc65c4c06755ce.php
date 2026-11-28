<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Reset your <?php echo e($appName); ?> password</title>
</head>
<body style="margin:0;padding:24px;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#18181b;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:8px;">
<tr><td style="padding:28px;">
<h1 style="margin:0 0 16px;font-size:20px;">Reset your password</h1>
<p style="margin:0 0 16px;line-height:1.5;">Someone asked to reset the password for the <?php echo e($appName); ?> account that uses this email address. To choose a new password, open the link below.</p>
<p style="margin:0 0 24px;"><a href="<?php echo e($url); ?>" style="display:inline-block;padding:12px 20px;background:#18181b;color:#ffffff;text-decoration:none;border-radius:6px;">Reset password</a></p>
<p style="margin:0 0 16px;line-height:1.5;font-size:14px;">The link works once and expires in <?php echo e($expiresInMinutes); ?> minutes. If the button does not work, copy this address into your browser:</p>
<p style="margin:0 0 24px;font-size:13px;word-break:break-all;"><a href="<?php echo e($url); ?>" style="color:#2563eb;"><?php echo e($url); ?></a></p>
<p style="margin:0;line-height:1.5;font-size:14px;color:#52525b;">If you did not ask for this, you can ignore this email. Your password will not change.</p>
</td></tr>
</table>
</body>
</html>
<?php /**PATH /home/hatch/workspace/merge-chain/p2-eventpage-r18-verify5/resources/views/mail/password-reset.blade.php ENDPATH**/ ?>