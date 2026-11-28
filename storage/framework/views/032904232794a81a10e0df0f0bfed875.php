
<article class="card<?php echo e($t['state'] === 'sold_out' ? ' card--used' : ''); ?><?php echo e($lead ? ' card--lead' : ''); ?>" id="<?php echo e($t['id']); ?>" aria-labelledby="<?php echo e($t['id']); ?>-title">
    <?php echo $__env->make('marketplace.partials.poster', ['t' => $t], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?>
    <div class="card-body">
        <div class="card-pills">
            <p class="pill pill--<?php echo e($t['state_class']); ?>"><?php echo e($t['state_label']); ?></p>
            <?php if($t['sample']): ?>
                <p class="pill pill--sample"><?php echo e(\App\Modules\Marketplace\Demo\DemoEvents::LABEL); ?></p>
            <?php endif; ?>
        </div>
        <h3 class="card-title" id="<?php echo e($t['id']); ?>-title"><?php echo e($t['title']); ?></h3>
        <p class="card-venue"><?php echo e($t['venue']); ?></p>
        <p class="card-when"><time datetime="<?php echo e($t['datetime']); ?>"><?php echo e($t['date_text']); ?>, <?php echo e($t['time_text']); ?></time></p>
        <?php if($t['price_text']): ?>
            <p class="price"><?php echo e($t['price_text']); ?></p>
        <?php endif; ?>
        <div class="card-actions">
            <?php if($t['buy_url'] && $t['buyable']): ?>
                <a class="btn btn--buy" href="<?php echo e($t['buy_url']); ?>">টিকিট কিনুন</a>
            <?php else: ?>
                <span class="btn btn--buy" aria-disabled="true"><?php echo e($t['sample'] ? 'টিকিট কিনুন (নমুনা)' : $t['state_label']); ?></span>
            <?php endif; ?>
            <details class="addcal">
                <summary class="btn btn--line">ক্যালেন্ডারে রাখুন</summary>
                <div class="addcal-menu">
                    <a href="<?php echo e($t['gcal_url']); ?>" target="_blank" rel="noopener">Google Calendar</a>
                    <?php if($t['ics_url']): ?>
                        <a href="<?php echo e($t['ics_url']); ?>" download>Apple Calendar (.ics)</a>
                    <?php endif; ?>
                    <p>টিকিট কেনার লিংকসহ যোগ হবে।</p>
                </div>
            </details>
        </div>
    </div>
</article>
<?php /**PATH /home/hatch/workspace/merge-chain/p2-eventpage-r18-verify5/resources/views/marketplace/partials/card.blade.php ENDPATH**/ ?>