
<?php
    $t = $theme;
    $layout = $t['layout'];
    $border = $layout === 'frame' ? '6px solid '.$t['primary'] : '1px solid #E5E7EB';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php echo e($ticket['event_title']); ?> · <?php echo e($ticket['code']); ?></title>
</head>
<body style="margin:0;padding:16px;background:#F3F4F6;font-family:Arial,Helvetica,sans-serif;color:#111827;">
<table role="presentation" data-theme="<?php echo e($t['key']); ?>" data-layout="<?php echo e($layout); ?>" cellpadding="0" cellspacing="0" width="100%" style="max-width:600px;margin:0 auto;background:#FFFFFF;border:<?php echo e($border); ?>;border-radius:12px;border-collapse:separate;overflow:hidden;">
    <?php if($banner): ?>
    <tr><td colspan="2" style="padding:0;"><img src="<?php echo e($banner); ?>" alt="" width="600" style="display:block;width:100%;max-height:180px;object-fit:cover;border:0;"></td></tr>
    <?php endif; ?>
    <?php if($layout === 'minimal'): ?>
    <tr><td colspan="2" style="height:6px;background:<?php echo e($t['accent']); ?>;font-size:0;line-height:0;">&nbsp;</td></tr>
    <?php elseif($layout === 'band'): ?>
    <tr><td colspan="2" style="background:<?php echo e($t['primary']); ?>;color:<?php echo e($t['on_primary']); ?>;padding:18px 20px;">
        <div style="font-size:12px;letter-spacing:1px;text-transform:uppercase;">Ticket</div>
        <div style="font-size:22px;font-weight:bold;line-height:1.25;"><?php echo e($ticket['event_title']); ?></div>
    </td></tr>
    <tr><td colspan="2" style="height:4px;background:<?php echo e($t['accent']); ?>;font-size:0;line-height:0;">&nbsp;</td></tr>
    <?php endif; ?>
    <tr>
        <?php if($layout === 'stub'): ?>
        <td width="88" valign="middle" style="width:88px;background:<?php echo e($t['primary']); ?>;color:<?php echo e($t['on_primary']); ?>;padding:16px 8px;text-align:center;border-right:3px dashed <?php echo e($t['accent']); ?>;">
            <div style="font-size:12px;text-transform:uppercase;letter-spacing:1px;">Admit</div>
            <div style="font-size:28px;font-weight:bold;line-height:1.1;">1</div>
            <div style="font-size:11px;word-break:break-word;"><?php echo e($ticket['ticket_type']); ?></div>
        </td>
        <?php endif; ?>
        <td valign="top" style="padding:20px;background:#FFFFFF;color:#111827;">
            <?php if($layout !== 'band'): ?>
            <div style="font-size:22px;font-weight:bold;line-height:1.25;margin-bottom:8px;color:#111827;"><?php echo e($ticket['event_title']); ?></div>
            <?php endif; ?>
            <?php if($ticket['notice']): ?>
            <div style="margin:8px 0 12px;padding:10px 12px;background:#FEF3C7;color:#78350F;border-radius:6px;font-weight:bold;"><?php echo e($ticket['notice']); ?></div>
            <?php endif; ?>
            <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="font-size:14px;color:#111827;">
                <tr><td style="padding:4px 0;color:#4B5563;width:110px;">When</td><td style="padding:4px 0;font-weight:bold;"><?php echo e($ticket['starts_at']); ?></td></tr>
                <?php if($ticket['venue']): ?><tr><td style="padding:4px 0;color:#4B5563;">Where</td><td style="padding:4px 0;font-weight:bold;"><?php echo e($ticket['venue']); ?></td></tr><?php endif; ?>
                <tr><td style="padding:4px 0;color:#4B5563;">Ticket</td><td style="padding:4px 0;font-weight:bold;"><?php echo e($ticket['ticket_type']); ?></td></tr>
                <tr><td style="padding:4px 0;color:#4B5563;">Price</td><td style="padding:4px 0;font-weight:bold;"><?php echo e($ticket['price']); ?></td></tr>
                <tr><td style="padding:4px 0;color:#4B5563;">Holder</td><td style="padding:4px 0;font-weight:bold;"><?php echo e($ticket['holder']); ?></td></tr>
                <tr><td style="padding:4px 0;color:#4B5563;">Ticket code</td><td style="padding:4px 0;font-weight:bold;font-family:'Courier New',monospace;"><?php echo e($ticket['code']); ?></td></tr>
                <tr><td style="padding:4px 0;color:#4B5563;">Order</td><td style="padding:4px 0;font-family:'Courier New',monospace;"><?php echo e($ticket['order_code']); ?></td></tr>
                <tr><td style="padding:4px 0;color:#4B5563;">Event</td><td style="padding:4px 0;font-family:'Courier New',monospace;"><?php echo e($ticket['event_code']); ?></td></tr>
            </table>
            <?php if($qr): ?>
            <table role="presentation" cellpadding="0" cellspacing="0" style="margin:18px auto 4px;">
                <tr><td style="background:#FFFFFF;padding:0;border:1px solid #E5E7EB;"><?php echo $qr['markup']; ?></td></tr>
            </table>
            <div style="text-align:center;font-size:12px;color:#4B5563;">Show this QR at the gate. Do not share it.</div>
            <?php endif; ?>
        </td>
    </tr>
    <tr><td colspan="2" style="padding:10px 20px;background:#F9FAFB;color:#4B5563;font-size:11px;border-top:1px solid #E5E7EB;">
        <?php echo e($t['name']); ?> theme · Valid once. Screenshots work, but whoever shows it first gets in.
    </td></tr>
</table>
</body>
</html>
<?php /**PATH /home/hatch/workspace/merge-chain/p2-eventpage-r18-verify5/resources/views/tickets/themed.blade.php ENDPATH**/ ?>