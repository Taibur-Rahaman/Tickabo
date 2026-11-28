
<?php
    $taka = fn (int $minor) => '৳'.number_format(intdiv($minor, 100)).($minor % 100 ? '.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT) : '');
    $decided = $row->status !== 'processing';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>DEMO checkout · <?php echo e($row->invoice_number); ?></title>
</head>
<body style="margin:0;background:#F3F4F6;font-family:Arial,Helvetica,sans-serif;color:#111827;">
<div data-demo-banner style="background:#B91C1C;color:#FFFFFF;padding:14px 16px;text-align:center;font-weight:bold;font-size:15px;letter-spacing:.3px;">
    DEMO CHECKOUT · This is not PayStation. No real money moves and no payment details are collected.
</div>
<main style="max-width:480px;margin:20px auto;padding:0 12px;">
    <div style="background:#FFFFFF;border:1px solid #E5E7EB;border-radius:12px;padding:20px;">
        <div style="font-size:12px;color:#6B7280;text-transform:uppercase;letter-spacing:1px;">Fake PayStation · demo</div>
        <h1 style="font-size:20px;margin:6px 0 2px;"><?php echo e($event?->title ?? 'Order'); ?></h1>
        <div style="color:#4B5563;font-size:14px;">Invoice <strong style="font-family:'Courier New',monospace;"><?php echo e($row->invoice_number); ?></strong></div>
        <table style="width:100%;margin:16px 0;border-collapse:collapse;font-size:14px;">
            <?php $__currentLoopData = $items; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $item): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
            <tr><td style="padding:4px 0;"><?php echo e($item->quantity); ?> × <?php echo e($item->name); ?></td><td style="padding:4px 0;text-align:right;"><?php echo e($taka((int) $item->unit_price_minor * (int) $item->quantity)); ?></td></tr>
            <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
            <tr><td style="padding:8px 0;border-top:1px solid #E5E7EB;font-weight:bold;">Total (BDT)</td><td style="padding:8px 0;border-top:1px solid #E5E7EB;text-align:right;font-weight:bold;" data-amount>৳<?php echo e(number_format($row->payment_amount)); ?></td></tr>
        </table>

        <?php if($decided): ?>
            <div data-outcome="<?php echo e($row->status); ?>" style="padding:12px;border-radius:8px;background:#F9FAFB;border:1px solid #E5E7EB;">
                This demo payment is already <strong><?php echo e($row->status); ?></strong><?php if($row->trx_id): ?> (<?php echo e($row->trx_id); ?>)<?php endif; ?>.
            </div>
            <form method="post" action="<?php echo e($action); ?>" style="margin-top:12px;">
                <input type="hidden" name="t" value="<?php echo e($token); ?>"><input type="hidden" name="outcome" value="cancel">
                <button type="submit" style="width:100%;padding:12px;border:1px solid #D1D5DB;border-radius:8px;background:#FFFFFF;font-size:15px;">Return to the merchant</button>
            </form>
        <?php else: ?>
            <form method="post" action="<?php echo e($action); ?>">
                <input type="hidden" name="t" value="<?php echo e($token); ?>">
                <fieldset style="border:0;padding:0;margin:0 0 14px;">
                    <legend style="font-size:14px;font-weight:bold;margin-bottom:8px;">Demo payment method</legend>
                    <?php $__currentLoopData = $methods; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $key => $label): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                    <label style="display:inline-block;margin:0 8px 8px 0;padding:10px 14px;border:1px solid #D1D5DB;border-radius:8px;cursor:pointer;">
                        <input type="radio" name="method" value="<?php echo e($key); ?>" <?php if($loop->first): echo 'checked'; endif; ?>> <?php echo e($label); ?> (demo)
                    </label>
                    <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                    <div style="font-size:12px;color:#6B7280;">Demo buttons only. No card, wallet or phone number is asked for, ever.</div>
                </fieldset>
                <button type="submit" name="outcome" value="pay" style="width:100%;padding:13px;border:0;border-radius:8px;background:#047857;color:#FFFFFF;font-size:16px;font-weight:bold;margin-bottom:8px;">Pay ৳<?php echo e(number_format($row->payment_amount)); ?> (demo)</button>
                <button type="submit" name="outcome" value="fail" style="width:100%;padding:12px;border:0;border-radius:8px;background:#B91C1C;color:#FFFFFF;font-size:15px;margin-bottom:8px;">Fail this payment (demo)</button>
                <button type="submit" name="outcome" value="cancel" style="width:100%;padding:12px;border:1px solid #D1D5DB;border-radius:8px;background:#FFFFFF;color:#111827;font-size:15px;">Cancel and go back</button>
            </form>
        <?php endif; ?>
    </div>
    <p style="font-size:12px;color:#6B7280;text-align:center;">Order <?php echo e($order->public_code); ?> · Tickabo demo payment system</p>
</main>
</body>
</html>
<?php /**PATH /home/hatch/workspace/merge-chain/p2-eventpage-r18-verify5/resources/views/payments/fake-checkout.blade.php ENDPATH**/ ?>