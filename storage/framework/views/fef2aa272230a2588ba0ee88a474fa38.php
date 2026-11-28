<?php $__env->startSection('title', 'সব ইভেন্ট: Tickabo'); ?>

<?php $__env->startSection('content'); ?>

<main id="events" class="events list" tabindex="-1">
    <div class="wrap">
        <header class="list-head">
            <h1>সব ইভেন্ট</h1>
            <?php if($total > 0): ?>
                <p class="list-count"><?php echo e(\App\Modules\Marketplace\Support\Bangla::count($total)); ?> ইভেন্ট</p>
            <?php endif; ?>
        </header>

        <form class="find" method="get" action="<?php echo e(route('events.page')); ?>" role="search" aria-label="ইভেন্ট খুঁজুন">
            <label class="find-q">ইভেন্ট বা ভেন্যুর নাম
                <input type="search" name="q" value="<?php echo e($q); ?>" maxlength="100" autocomplete="off">
            </label>
            <label>তারিখ
                <input type="date" name="date" value="<?php echo e($date); ?>">
            </label>
            <button class="btn btn--ink" type="submit">খুঁজুন</button>
            <?php if($filtered): ?>
                <a class="find-reset" href="<?php echo e(route('events.page')); ?>">সব ইভেন্ট দেখুন</a>
            <?php endif; ?>
        </form>

        <?php if(count($tickets) > 0): ?>
            <div class="grid">
                <?php $__currentLoopData = $tickets; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $t): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                    <?php echo $__env->make('marketplace.partials.card', ['t' => $t, 'lead' => false], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?>
                <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
            </div>

            <?php if($pager->hasPages()): ?>
                <nav class="pager" aria-label="পাতা">
                    <?php if($pager->onFirstPage()): ?>
                        <span aria-disabled="true">আগের পাতা</span>
                    <?php else: ?>
                        <a href="<?php echo e($pager->previousPageUrl()); ?>" rel="prev">আগের পাতা</a>
                    <?php endif; ?>
                    <p>পাতা <?php echo e(\App\Modules\Marketplace\Support\Bangla::digits($pager->currentPage())); ?> / <?php echo e(\App\Modules\Marketplace\Support\Bangla::digits($pager->lastPage())); ?></p>
                    <?php if($pager->hasMorePages()): ?>
                        <a href="<?php echo e($pager->nextPageUrl()); ?>" rel="next">পরের পাতা</a>
                    <?php else: ?>
                        <span aria-disabled="true">পরের পাতা</span>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php else: ?>
            <p class="list-none"><?php echo e($filtered ? 'কোনো ইভেন্ট পাওয়া যায়নি।' : 'এখনো কোনো ইভেন্ট নেই।'); ?></p>
        <?php endif; ?>
    </div>
</main>
<?php $__env->stopSection(); ?>

<?php echo $__env->make('marketplace.layout', ['noScript' => true, 'homeUrl' => '/'], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH /home/hatch/workspace/merge-chain/p2-eventlist-r18-verify/resources/views/marketplace/events.blade.php ENDPATH**/ ?>