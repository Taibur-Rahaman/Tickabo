<?php $__env->startSection('title', $title.' | Tickabo'); ?>
<?php $__env->startSection('body_class', 'page-event'); ?>
<?php $__env->startSection('theme_color', '#FFFFFF'); ?>
<?php $__env->startSection('skip-href', '#event'); ?>
<?php $__env->startSection('skip-label', 'ইভেন্টের তথ্যে যান'); ?>

<?php $__env->startSection('content'); ?>
<main id="event" class="ev" tabindex="-1" data-state="<?php echo e($state); ?>">
    <div class="wrap ev-grid">
        <header class="ev-head">
            <p><span class="badge badge--<?php echo e($state_class); ?>"><?php echo e($state_label); ?></span></p>
            <h1 class="ev-title"><?php echo e($title); ?></h1>
            <dl class="ev-facts">
                <div>
                    <dt>তারিখ ও সময়</dt>
                    <dd>
                        <time datetime="<?php echo e($datetime); ?>"><?php echo e($date_text); ?>, <?php echo e($time_text); ?></time>
                        <?php if($ends_text): ?>
                            <span class="ev-sub"><?php echo e($ends_text); ?></span>
                        <?php endif; ?>
                        <span class="ev-sub"><?php echo e($tz_label); ?></span>
                    </dd>
                </div>
                <?php if($venue): ?>
                    <div>
                        <dt>স্থান</dt>
                        <dd><?php echo e($venue); ?></dd>
                    </div>
                <?php endif; ?>
            </dl>
        </header>

        <section class="ev-panel" aria-labelledby="ev-tickets-title">
            <h2 id="ev-tickets-title">টিকিটের ধরন ও দাম</h2>
            <?php if(count($types) > 0): ?>
                <ul class="ev-types">
                    <?php $__currentLoopData = $types; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $type): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                        <li class="ev-type<?php echo e($type['muted'] ? ' ev-type--off' : ''); ?>">
                            <span class="ev-type-name"><?php echo e($type['name']); ?></span>
                            <?php if($type['badge']): ?>
                                <span class="badge badge--<?php echo e($type['badge_class']); ?>"><?php echo e($type['badge']); ?></span>
                            <?php endif; ?>
                            <span class="ev-type-price"><?php echo e($type['price_text']); ?></span>
                        </li>
                    <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                </ul>
            <?php endif; ?>
            <?php if($buyable): ?>
                <a class="btn btn--buy ev-cta" href="<?php echo e($checkout_url); ?>">টিকিট কিনুন</a>
            <?php else: ?>
                <p class="ev-note"><?php echo e($note); ?></p>
            <?php endif; ?>
        </section>
    </div>
</main>
<?php $__env->stopSection(); ?>

<?php echo $__env->make('marketplace.layout', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH /home/hatch/workspace/merge-chain/p2-eventpage-r18-verify5/resources/views/marketplace/event.blade.php ENDPATH**/ ?>